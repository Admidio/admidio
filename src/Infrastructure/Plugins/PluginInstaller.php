<?php

namespace Admidio\Infrastructure\Plugins;

use Admidio\Components\Entity\Component;
use Admidio\Components\Entity\ComponentUpdate;
use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Menu\Entity\MenuEntry;
use Admidio\Organizations\Entity\Organization;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\UI\Theme\CompiledTemplates;
use RuntimeException;
use Throwable;

/**
 * The lifecycle of a plugin: install, update, uninstall, enable and disable.
 *
 * The four operations are deliberately separate and mean different things:
 *
 * | operation  | scope        | touches data                                        |
 * |------------|--------------|-----------------------------------------------------|
 * | install    | installation | creates the schema and the preferences of the plugin |
 * | update     | installation | runs db_scripts/update_x_y.xml up to the new version |
 * | enable     | organization | nothing, only the preference that loads the plugin   |
 * | disable    | organization | nothing                                              |
 * | uninstall  | installation | removes the preferences, optionally the schema too   |
 *
 * Disabling is therefore always safe and reversible, and uninstalling only destroys data when the
 * administrator explicitly asks for it.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
final class PluginInstaller
{
    /**
     * The class only offers static methods and must not be instantiated.
     */
    private function __construct()
    {
    }

    /**
     * Check whether the current organization may manage plugins for the entire installation.
     * Callers must also check the actor's administration rights.
     * @return bool Whether the current organization has no parent.
     */
    public static function canManageInstallation(): bool
    {
        global $gCurrentOrganization;

        return isset($gCurrentOrganization) && !$gCurrentOrganization->isChildOrganization();
    }

    /**
     * Find the root of the current organization hierarchy for plugin administration notices.
     * @return Organization|null The root, if the organization hierarchy can be resolved.
     */
    public static function getRootOrganization(): ?Organization
    {
        global $gCurrentOrganization, $gDb;

        $organization = $gCurrentOrganization ?? null;
        $visited = array();
        while ($organization instanceof Organization && $organization->getValue('org_id') > 0) {
            $parentId = (int)$organization->getValue('org_org_id_parent');
            if ($parentId === 0) {
                return $organization;
            }
            if (isset($visited[$parentId]) || !isset($gDb)) {
                break;
            }
            $visited[$parentId] = true;
            $organization = new Organization($gDb, $parentId);
        }

        return null;
    }

    /**
     * Require a root organization for an installation-wide plugin operation.
     * @throws Exception If the current organization may only manage its own plugin settings.
     */
    public static function requireInstallationAccess(): void
    {
        if (!self::canManageInstallation()) {
            throw new Exception('SYS_NO_RIGHTS');
        }
    }

    /**
     * Install a plugin: run its installation SQL, create its component record, give its preferences
     * a row in every organization and add its menu entry.
     *
     * A new installation is like the installation of Admidio itself: install.sql creates the newest
     * shape, and the update scripts do not run. The component record starts at the version of the
     * plugin and at the last step of its update file, so that an update only runs the steps a later
     * version adds.
     *
     * Taking over what an earlier version left behind is different: tables in an old shape, a
     * config.php from before the plugin system (see LegacyConfig), menu entries it once inserted
     * itself. Then the update scripts run from the first one on, after install.sql, and a step has
     * to cope with a database that is already in the newest shape. Whether a plugin is taken over
     * is decided before install.sql runs, see isTakeOver().
     *
     * db_scripts/install.php runs directly after install.sql, for what SQL cannot do, such as
     * copying files into adm_my_files. See runPhpFile() for what it can use. Until both succeeded
     * the plugin has no component record, so a failed installation is started over from
     * install.sql: what an earlier attempt left behind has to be expected by both of them.
     *
     * Admidio only creates the menu entry that leads to modules/index.php. A plugin that wants
     * entries for other pages creates them in install.php, with an internal name that starts with
     * its ID and a hyphen, e.g. **my-plugin-list**. The script runs before the component record
     * exists, so the installation links those entries to the plugin afterwards - see
     * linkOwnMenuEntries(). From then on they are shown only where the plugin is enabled and are
     * removed together with it.
     *
     * An installation whose update scripts fail keeps its component record at the last step that
     * ran: the plugin then waits for its update, and update() resumes from that step and completes
     * the installation. Starting over would run install.sql on the tables it already created.
     * @param Plugin $plugin
     * @param bool $addMenuEntry Whether the plugin should get a menu entry below "Extensions". A
     *                           plugin without modules/index.php, and one whose manifest says
     *                           "menu": false, never gets one - see Plugin::wantsMenuEntry(). Neither
     *                           does a plugin whose update scripts took over an entry of an earlier
     *                           version by giving it the component of the plugin.
     * @param bool $takeOver Whether the plugin takes over the data of a version from before the
     *                       plugin system, which only its update scripts know how to convert.
     * @return void
     * @throws Exception
     */
    public static function install(Plugin $plugin, bool $addMenuEntry = true, bool $takeOver = false): void
    {
        global $gDb;

        if (PluginRegistry::isInstalled($plugin->id)) {
            throw new Exception('SYS_PLUGIN_ALREADY_INSTALLED', array($plugin->id));
        }

        $problems = $plugin->checkRequirements(PluginRegistry::getEnabledVersions());
        if ($problems !== array()) {
            throw new Exception(implode(' ', $problems));
        }

        // Reading the update files fails on a malformed one. That has to happen before install.sql
        // created any table, or the failed attempt leaves them behind and every retry fails on them.
        $firstUpdateVersion = self::getFirstUpdateVersion($plugin);
        $runUpdateScripts = $firstUpdateVersion !== null && ($takeOver || self::isTakeOver($plugin));

        self::executeSqlFile($plugin, 'install.sql');
        self::runPhpFile($plugin, 'install.php');

        $component = new ComponentUpdate($gDb);
        $component->setValue('com_type', PluginRegistry::COMPONENT_TYPE);
        $component->setValue('com_name', $plugin->name);
        // The update mechanism resolves db_scripts/update_x_y.xml through com_name_intern, so it
        // has to be the directory name and nothing else.
        $component->setValue('com_name_intern', $plugin->id);
        if ($runUpdateScripts) {
            $component->setValue('com_version', $firstUpdateVersion);
        } else {
            $component->setValue('com_version', $plugin->version);
            $component->setValue('com_update_step', $component->getMaxUpdateStep());
        }
        $component->save();
        $componentId = (int)$component->getValue('com_id');

        // The component record holds the decision about the takeover now.
        if (is_file($plugin->path . '/' . LegacyConfig::REPLACED_MARKER)) {
            @unlink($plugin->path . '/' . LegacyConfig::REPLACED_MARKER);
        }

        PluginRegistry::reset();

        /*
         * The preferences have to be registered before they can be seeded, and a plugin that is not
         * loaded yet has not registered them - nor the classes its update steps are written in.
         */
        PluginLoader::load($plugin);
        PreferencesService::seedDefaults(self::getPreferenceNames($plugin));

        if ($runUpdateScripts) {
            try {
                self::runUpdateScripts($plugin);
            } finally {
                // after a failure the record states the checkpoint and that the run did not end
                PluginRegistry::reset();
            }
        }

        PluginPages::publish($plugin);

        // A plugin that only brings a widget or a hook has nothing a menu entry could point at.
        if ($addMenuEntry && $plugin->wantsMenuEntry()) {
            if (self::hasMenuEntry($componentId)) {
                self::updateMenuEntries($plugin, $componentId);
            } else {
                self::addMenuEntry($plugin, $componentId);
            }
        }

        /*
         * Only now: hasMenuEntry() above has to see the plugin without the entries of install.php,
         * or a plugin that brings an entry of its own would never get the one to modules/index.php.
         */
        self::linkOwnMenuEntries($plugin, $componentId);

        LegacyConfig::discardImportedCarriedFile($plugin->id);
    }

    /**
     * Run the update scripts of a plugin up to the version its files declare.
     *
     * A run that failed before resumes from the step it reached. If that run was the one of an
     * installation, the plugin has no menu entry yet, and gets it now - unless its update scripts
     * took one over. Only a failed earlier update of a plugin whose entry an administrator deleted
     * gets the entry back as well. Entries of its own that the plugin created in install.php or in
     * an update step are linked to it, as in install().
     * Clears compiled Smarty templates after completing the update.
     * @param Plugin $plugin The installed plugin with the files to update to.
     * @return void
     * @throws Exception
     */
    public static function update(Plugin $plugin): void
    {
        if (!PluginRegistry::isInstalled($plugin->id)) {
            throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($plugin->id));
        }

        $resumesFailedRun = !PluginRegistry::isUpdateCompleted($plugin->id);

        self::runUpdateScripts($plugin);

        PluginRegistry::reset();

        // A new version may bring new preferences; the ones an organization already decided stay.
        PluginLoader::load($plugin);
        PreferencesService::seedDefaults(self::getPreferenceNames($plugin));

        // The new version may bring or drop pages, so the stubs are written from the current list.
        PluginPages::publish($plugin);

        $componentId = PluginRegistry::getComponentId($plugin->id);
        if ($resumesFailedRun && $plugin->wantsMenuEntry() && !self::hasMenuEntry($componentId)) {
            self::addMenuEntry($plugin, $componentId);
        } else {
            self::updateMenuEntries($plugin, $componentId);
        }

        // after the entry above, for the same reason as in install()
        self::linkOwnMenuEntries($plugin, $componentId);

        LegacyConfig::discardImportedCarriedFile($plugin->id);
        CompiledTemplates::clear($plugin->id);
    }

    /**
     * Update a plugin, replacing its files first where the store publishes something newer.
     *
     * Updating is one action whatever the plugin needs. Where newer files are published they are
     * fetched, and then the update scripts run - which is all that is needed for a plugin whose
     * files somebody replaced by hand. The administrator is told what happened, not which of the
     * two it was, so the web interface and the command line must not differ about it.
     * @param Plugin $plugin
     * @return Plugin The plugin as it is afterwards. That is a different instance than the one
     *                passed in when the files were replaced, and it carries the new version.
     * @throws Exception
     */
    public static function updateWithNewerFiles(Plugin $plugin): Plugin
    {
        if (PluginStore::getNewerRelease($plugin->id) !== null) {
            PluginStore::updateFiles($plugin->id);
            PluginRegistry::reset();

            $updated = PluginRegistry::get($plugin->id);
            if ($updated === null) {
                throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($plugin->id));
            }

            $plugin = $updated;
        }

        self::update($plugin);

        return $plugin;
    }

    /**
     * What removing the plugin would leave behind, in the words of the plugin, for the confirmation
     * of the removal. A plugin answers through the filter **plugin_removal_warnings**, which
     * receives the list of messages so far and the plugin and returns the list with its own
     * messages added:
     * ```
     * Hooks::addFilter('plugin_removal_warnings', function (array $warnings, Plugin $plugin): array {
     *     if ($plugin->id === 'example' && ExampleService::hasRemoteData()) {
     *         $warnings[] = 'The accounts on the remote system are no longer managed.';
     *     }
     *     return $warnings;
     * }, 10, 2);
     * ```
     * A warning never prevents the removal - otherwise a broken plugin could not be removed at
     * all. For the same reason a callback that fails or returns something other than a list is
     * logged, and there are no warnings then: the plugin manager and the CLI must still work when a
     * plugin cannot answer. Only plugins that are loaded can answer, which is the case for a plugin
     * that is enabled in the current organization.
     * @param Plugin|string $plugin The plugin, or the ID of a plugin whose files are already gone.
     * @return array<int,string> The messages, plain text.
     */
    public static function getRemovalWarnings(Plugin|string $plugin): array
    {
        global $gLogger;

        if (!$plugin instanceof Plugin) {
            return array();
        }

        try {
            $warnings = Hooks::applyTypedFilters('plugin_removal_warnings', array(), $plugin);
        } catch (\Throwable $exception) {
            if ($gLogger instanceof \Psr\Log\LoggerInterface) {
                $gLogger->error('The removal warnings of a plugin could not be collected.', array('plugin' => $plugin->id, 'error' => $exception->getMessage()));
            }

            return array();
        }

        return array_values(array_filter(
            array_map(static fn (mixed $warning): string => is_string($warning) ? trim($warning) : '', $warnings),
            static fn (string $warning): bool => $warning !== ''
        ));
    }

    /**
     * Remove a plugin completely: its menu entries, its pages, its preferences in every
     * organization, its data, its component record and its files.
     *
     * This is the destructive operation of the plugin lifecycle and the only one there is. Disabling
     * a plugin preserves everything; removing it keeps nothing, so db_scripts/uninstall.sql always
     * runs - the files are gone afterwards, and data no code can ever read again is worse than no
     * data at all. A plugin whose files are already gone has no uninstall.sql left: its tables stay.
     *
     * db_scripts/uninstall.php runs first, while everything of the plugin is still there, for what
     * SQL cannot clean up, such as files in adm_my_files or accounts on another system. If it fails,
     * the removal stops before anything was taken away, and removing the plugin again runs the
     * script again; it therefore has to cope with what an earlier attempt already cleaned up. A
     * plugin whose files are gone has no script to run: its removal only takes the records away.
     *
     * A script that keeps failing must not keep the plugin for good, so the administrator is asked
     * whether to remove it without the script. That is a decision of its own: what the script
     * should have cleaned up stays behind, and once the data of the plugin is gone, nothing can
     * clean it up any more.
     *
     * Removing is an operation on the installation, not on one organization: the schema and the
     * files are shared, so it takes the plugin away from every organization at once. The caller has
     * to have made that clear before it gets here.
     *
     * A plugin of the Admidio distribution is refused, because the next core update would put its
     * files back and quietly undo the decision.
     * @param Plugin|string $plugin The plugin, or the ID of a plugin whose files are already gone.
     * @param bool $skipUninstallScript Remove the plugin without running db_scripts/uninstall.php,
     *                                  after the administrator was told that it failed.
     * @return bool Whether the directory of the plugin could be deleted. A deployment that keeps
     *              plugins/ read-only still gets everything else removed, so the plugin comes back
     *              as available rather than staying half-removed.
     * @throws Exception
     * @throws PluginUninstallScriptException If db_scripts/uninstall.php failed. Nothing was removed.
     */
    public static function remove(Plugin|string $plugin, bool $skipUninstallScript = false): bool
    {
        global $gDb, $gLogger;

        $id = $plugin instanceof Plugin ? $plugin->id : $plugin;

        if (PluginRegistry::isBuiltIn($id)) {
            throw new Exception('SYS_PLUGIN_REMOVE_BUILT_IN', array($id));
        }

        $componentId = PluginRegistry::getComponentId($id);

        // A plugin that was never installed has nothing its uninstall script could clean up.
        if ($plugin instanceof Plugin && $componentId > 0) {
            if (!$skipUninstallScript) {
                try {
                    self::runPhpFile($plugin, 'uninstall.php');
                } catch (\Throwable $exception) {
                    throw new PluginUninstallScriptException($id, $exception);
                }
            } elseif (self::hasScript($plugin, 'uninstall.php')) {
                $gLogger->warning(
                    'The plugin "' . $id . '" is removed without its uninstall script, as the administrator decided.',
                    array('plugin' => $id)
                );
            }
        }

        PluginPages::unpublish($plugin);

        if ($componentId > 0) {
            self::removeMenuEntries($componentId);
        }

        if ($plugin instanceof Plugin) {
            if ($componentId > 0) {
                self::executeSqlFile($plugin, 'uninstall.sql');
            }
            PreferencesService::removePreferences(self::getPreferenceNames($plugin));
        } else {
            // The files are gone, so the only preference whose name is still known is the one that
            // Admidio owns itself.
            PreferencesService::removePreferences(array('plugin_' . Plugin::getSettingKey($id) . '_enabled'));
        }

        if ($componentId > 0) {
            $component = new Component($gDb, $componentId);
            $component->delete();
        }

        $deleted = $plugin instanceof Plugin ? self::deleteDirectory($plugin) : true;

        // A plugin that is installed again later, even in the same version, starts without a crash.
        PluginCrashGuard::remove($id);
        PluginRegistry::reset();

        return $deleted;
    }

    /**
     * Delete the directory of a plugin.
     * @param Plugin $plugin
     * @return bool **false** if the directory is still there, which is what a read-only deployment
     *              of plugins/ produces. That is not an error: everything the database held is gone
     *              either way, and the administrator is told that the files remain.
     */
    private static function deleteDirectory(Plugin $plugin): bool
    {
        global $gLogger;

        try {
            FileSystemUtils::deleteDirectoryIfExists($plugin->path, true);
        } catch (\Throwable $exception) {
            $gLogger->warning(
                'The directory of the plugin "' . $plugin->id . '" could not be deleted.',
                array('path' => $plugin->path, 'error' => $exception->getMessage())
            );

            return false;
        }

        return !is_dir($plugin->path);
    }

    /**
     * Enable a plugin whose files were just added, for the current organization.
     *
     * A plugin is added to be used, wherever its files came from, so it is ready once it is there.
     * A plugin that was installed before and only had its files replaced keeps the state it was
     * given - replacing files is not a decision to switch it on.
     * @param string $id ID of the plugin whose files were added.
     * @return bool **true** if the plugin was enabled, **false** if it was installed before and is
     *              left as it was. Such a plugin may wait for its update now, see
     *              PluginRegistry::getState().
     * @throws Exception
     */
    public static function enableAdded(string $id): bool
    {
        if (PluginRegistry::isInstalled($id)) {
            return false;
        }

        $plugin = PluginRegistry::get($id);
        if ($plugin === null) {
            throw new Exception('SYS_PLUGIN_NOT_FOUND', array($id));
        }

        self::enable($plugin);
        return true;
    }

    /**
     * Enable a plugin for the current organization, preparing it first if that has not happened yet.
     *
     * The first activation creates the component record and preferences for the entire installation
     * and requires a root organization. Once installed, activation only changes the current
     * organization's preference.
     *
     * A plugin that was not enabled in the current organization before gets the action
     * **plugin_enabled**, see announceStateChange(), for what it has to prepare per organization.
     * @param Plugin $plugin The plugin to enable in the current organization.
     * @return void
     * @throws Exception
     */
    public static function enable(Plugin $plugin): void
    {
        global $gSettingsManager, $gCurrentSession;

        $wasEnabled = PluginRegistry::isEnabled($plugin->id);

        if (!PluginRegistry::isInstalled($plugin->id)) {
            self::requireInstallationAccess();
            self::install($plugin);

            /*
             * install() loads the plugin, and PluginLoader::load() does not throw when the entry
             * file fails: it records the failure and leaves the plugin out. Switching such a plugin
             * on would report it as enabled while none of it runs. It stays installed and disabled
             * instead, so that it can be enabled once its files are fixed.
             */
            if (!PluginLoader::isLoaded($plugin->id)) {
                throw new Exception('SYS_PLUGIN_NOT_LOADED', array(PluginLoader::getFailures()[$plugin->id] ?? ''));
            }
        }

        $gSettingsManager->set($plugin->getEnabledSettingName(), '1');

        if (!$wasEnabled) {
            self::announceStateChange($plugin, 'plugin_enabled', '0');
        }

        if (isset($gCurrentSession)) {
            /*
             * Component::isVisible() decides the menu entry of a plugin (and whether its pages may
             * be opened) from this same preference, but $gSettingsManager is cached in the session
             * of every active user - including this one, on its very next request - exactly like
             * every other organization-wide preference change (PreferencesService::save() does the
             * same). Without this, a freshly enabled plugin's menu entry only appears once something
             * else happens to invalidate that cache, e.g. logging out and back in.
             */
            $gCurrentSession->reloadAllSessions();
        }
    }

    /**
     * Disable a plugin for the current organization. It keeps its files, its data and every setting
     * it has; only the decision whether it is loaded changes.
     *
     * A plugin that was enabled in the current organization before gets the action
     * **plugin_disabled**, see announceStateChange(), for what it set up per organization and wants
     * to undo, such as a scheduled task. Its data has to stay: the plugin may be enabled again.
     * @param Plugin $plugin The plugin to disable in the current organization.
     * @return void
     * @throws Exception
     */
    public static function disable(Plugin $plugin): void
    {
        global $gSettingsManager, $gCurrentSession;

        if (!PluginRegistry::isInstalled($plugin->id)) {
            throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($plugin->id));
        }

        $wasEnabled = PluginRegistry::isEnabled($plugin->id);

        $gSettingsManager->set($plugin->getEnabledSettingName(), '0');

        if ($wasEnabled) {
            self::announceStateChange($plugin, 'plugin_disabled', '1');
        }

        if (isset($gCurrentSession)) {
            // See enable(): the menu entry (and the block on opening the plugin's pages) is decided
            // from this preference, and every active session's cached copy of it needs to catch up.
            $gCurrentSession->reloadAllSessions();
        }
    }

    /**
     * Tell the plugins that a plugin was enabled or disabled in the current organization.
     *
     * The action is passed the plugin, and the current organization is the one whose state changed;
     * a callback therefore checks the ID of the plugin:
     * ```
     * Hooks::addAction('plugin_enabled', function (Plugin $plugin): void {
     *     if ($plugin->id === 'my-plugin') {
     *         // prepare what the plugin needs in the current organization
     *     }
     * });
     * ```
     * A plugin that is enabled has to receive the action about itself, so it is loaded first if
     * this request did not load it - unless it is kept out after a crash or waits for its update:
     * its code may not run then, and it does not receive the action.
     *
     * The action is dispatched with doAction(), so a callback that throws refuses the change: the
     * preference gets its earlier value back and the exception reaches the caller.
     * @param Plugin $plugin The plugin whose state changed.
     * @param string $action **plugin_enabled** or **plugin_disabled**.
     * @param string $previousValue The value the enabling preference had before, restored when a
     *                              callback refuses the change.
     * @return void
     * @throws Exception
     */
    private static function announceStateChange(Plugin $plugin, string $action, string $previousValue): void
    {
        global $gSettingsManager;

        try {
            if (!PluginLoader::isLoaded($plugin->id) && !isset(PluginRegistry::getExcluded()[$plugin->id])
                && !PluginRegistry::isUpdatePending($plugin)) {
                PluginLoader::load($plugin);
            }

            Hooks::doAction($action, $plugin);
        } catch (Throwable $exception) {
            $gSettingsManager->set($plugin->getEnabledSettingName(), $previousValue);
            throw $exception;
        }
    }

    /**
     * The preferences an installed plugin owns: the ones it declares plus the one that enables it.
     * @param Plugin $plugin
     * @return array<int,string>
     */
    public static function getPreferenceNames(Plugin $plugin): array
    {
        return array_merge(array($plugin->getEnabledSettingName()), array_keys($plugin->settings));
    }

    /**
     * The namespace in which the update steps of a plugin look for their **UpdateStepsCode** class.
     * It is the first namespace of the autoload mapping plus **Service\**, so a plugin that maps
     * **AdmidioPlugin\Hello\** to **src/** writes its update code in
     * **src/Service/UpdateStepsCode.php**.
     * @param Plugin $plugin
     * @return string
     */
    private static function getUpdateNamespace(Plugin $plugin): string
    {
        $prefixes = array_keys($plugin->autoload);

        return $prefixes === array() ? '' : $prefixes[0] . 'Service\\';
    }

    /**
     * Run the update scripts of a plugin, from the version and step its component record stands at
     * up to the version its files declare.
     * @param Plugin $plugin
     * @return void
     * @throws Exception
     */
    private static function runUpdateScripts(Plugin $plugin): void
    {
        global $gDb;

        // in a request of its own, a plugin that waits for its update is not loaded
        PluginLoader::prepareForUpdate($plugin);

        $componentUpdate = new ComponentUpdate($gDb);
        $componentUpdate->readDataByColumns(array(
            'com_type' => PluginRegistry::COMPONENT_TYPE,
            'com_name_intern' => $plugin->id
        ));
        $componentUpdate->updatePlugin($plugin->version, self::getUpdateNamespace($plugin));
    }

    /**
     * Whether the installation of a plugin takes over an earlier version from before the plugin
     * system. That is the case when
     * - the plugin manager replaced a folder without a manifest (LegacyConfig::REPLACED_MARKER),
     * - LegacyConfig finds the config.php of an earlier version,
     * - the folder of an earlier version is still in adm_plugins/, because the update to Admidio 6.0
     *   could not move it, or
     * - the plugin's **UpdateStepsCode::isTakeOver()** returns true. That is for what the earlier
     *   version leaves behind when its folder is gone or was named differently, such as its tables.
     * It has to be asked before install.sql runs, which creates the tables of the plugin.
     * @param Plugin $plugin The plugin that is being installed; its folder and ID are checked for
     *                       what an earlier version left behind.
     * @return bool
     * @throws Exception
     */
    private static function isTakeOver(Plugin $plugin): bool
    {
        global $gDb;

        if (is_file($plugin->path . '/' . LegacyConfig::REPLACED_MARKER)
            || LegacyConfig::find($plugin->id) !== null
            || is_dir(ADMIDIO_PATH . '/adm_plugins/' . $plugin->id)) {
            return true;
        }

        $class = self::getUpdateNamespace($plugin) . 'UpdateStepsCode';
        if ($class === 'UpdateStepsCode') {
            return false;
        }

        PluginLoader::prepareForUpdate($plugin);
        if (!class_exists($class) || !method_exists($class, 'isTakeOver')) {
            return false;
        }
        if (method_exists($class, 'setDatabase')) {
            $class::setDatabase($gDb);
        }

        return (bool)$class::isTakeOver();
    }

    /**
     * The lowest version a plugin has an update script for, which is where an installation starts.
     * Every update script is read on the way, so that a malformed one fails the installation before
     * anything was changed.
     * @param Plugin $plugin
     * @return string|null The version as **x.y.0**, or **null** for a plugin without update scripts.
     * @throws Exception
     */
    private static function getFirstUpdateVersion(Plugin $plugin): ?string
    {
        $directory = $plugin->getDirectory(Plugin::DIR_DB_SCRIPTS);
        $first = null;

        foreach ($directory === null ? array() : (scandir($directory) ?: array()) as $file) {
            if (preg_match('/^update_(\d+)_(\d+)\.xml$/', $file, $matches) === 1) {
                $previous = libxml_use_internal_errors(true);
                $readable = simplexml_load_file($directory . '/' . $file) !== false;
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                if (!$readable) {
                    throw new Exception('INS_ERROR_OPEN_FILE', array($directory . '/' . $file));
                }

                $version = (int)$matches[1] . '.' . (int)$matches[2] . '.0';
                if ($first === null || version_compare($version, $first, '<')) {
                    $first = $version;
                }
            }
        }

        return $first;
    }

    /**
     * Whether the component of a plugin has a menu entry.
     * @param int $componentId
     * @return bool
     * @throws Exception
     */
    private static function hasMenuEntry(int $componentId): bool
    {
        global $gDb;

        $sql = 'SELECT COUNT(*) FROM ' . TBL_MENU . ' WHERE men_com_id = ?';

        return (int)$gDb->queryPrepared($sql, array($componentId))->fetchColumn() > 0;
    }

    /**
     * Run one SQL file of the plugin, if it has one.
     * @param Plugin $plugin
     * @param string $fileName **install.sql** or **uninstall.sql**.
     * @return void
     * @throws Exception
     */
    private static function executeSqlFile(Plugin $plugin, string $fileName): void
    {
        global $gDb;

        $directory = $plugin->getDirectory(Plugin::DIR_DB_SCRIPTS);
        if ($directory === null || !is_file($directory . '/' . $fileName)) {
            return;
        }

        try {
            $statements = Database::getSqlStatementsFromSqlFile($directory . '/' . $fileName);
        } catch (RuntimeException) {
            throw new Exception('INS_ERROR_OPEN_FILE', array($directory . '/' . $fileName));
        }

        foreach ($statements as $statement) {
            $gDb->queryPrepared($statement);
        }
    }

    /**
     * Run one PHP script of the plugin, if it has one.
     *
     * The script runs whether the plugin is enabled in any organization or not, so it cannot rely
     * on anything plugin.php registers: the entry file is not included for it. The classes of the
     * plugin (through its autoload mapping) and its language files are available, as for its update
     * steps. The script sees the plugin as **$plugin**; the global objects of Admidio such as
     * **$gDb** are reached with **global**, as in any function. It reports a failure by throwing,
     * which stops the operation; its return value is ignored.
     *
     * Like plugin.php, the script lies in a directory the web server may deliver, so it has to
     * refuse to run when it is requested directly:
     * ```
     * if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
     *     exit('This page may not be called directly!');
     * }
     * ```
     * @param Plugin $plugin
     * @param string $fileName **install.php** or **uninstall.php**.
     * @return void
     * @throws Exception
     */
    private static function runPhpFile(Plugin $plugin, string $fileName): void
    {
        if (!self::hasScript($plugin, $fileName)) {
            return;
        }

        PluginLoader::prepareForUpdate($plugin);

        // A scope of its own, so that the script sees $plugin and nothing of the installer.
        (static function (Plugin $plugin): void {
            require func_get_arg(1);
        })($plugin, $plugin->getDirectory(Plugin::DIR_DB_SCRIPTS) . '/' . $fileName);
    }

    /**
     * Whether the plugin has the given file in db_scripts/.
     * @param Plugin $plugin
     * @param string $fileName
     * @return bool
     */
    private static function hasScript(Plugin $plugin, string $fileName): bool
    {
        $directory = $plugin->getDirectory(Plugin::DIR_DB_SCRIPTS);

        return $directory !== null && is_file($directory . '/' . $fileName);
    }

    /**
     * Add the menu entry of the plugin below the "Extensions" node, or below "Administration" or
     * "Modules" if the manifest says so (see Plugin::getMenuParent()). The entry belongs to the
     * component of the plugin, so it disappears with it, and an administrator may rename, move or
     * delete it afterwards like any other menu entry.
     * @param Plugin $plugin
     * @param int $componentId
     * @return void
     * @throws Exception
     */
    private static function addMenuEntry(Plugin $plugin, int $componentId): void
    {
        global $gDb;

        $parentId = (int)$gDb->queryPrepared(
            'SELECT men_id FROM ' . TBL_MENU . ' WHERE men_name_intern = ?',
            array($plugin->getMenuParent())
        )->fetchColumn();

        $menuEntry = new MenuEntry($gDb);
        $menuEntry->setValue('men_men_id_parent', $parentId > 0 ? $parentId : 3); // 3 is the "Extensions" node
        $menuEntry->setValue('men_com_id', $componentId);
        $menuEntry->setValue('men_name', $plugin->name);
        $menuEntry->setValue('men_description', $plugin->description);
        $menuEntry->setValue('men_url', self::getMenuUrl($plugin));
        $menuEntry->setValue('men_icon', $plugin->icon);
        $menuEntry->save();

        $menuEntry->readDataById((int)$menuEntry->getValue('men_id'));
        $menuEntry->setValue('men_name_intern', $plugin->id);
        $menuEntry->save();
    }

    /**
     * The menu URL of a plugin, relative to the Admidio root, because that is how a menu entry
     * stores it.
     * @param Plugin $plugin
     * @return string
     */
    private static function getMenuUrl(Plugin $plugin): string
    {
        return (string)substr($plugin->getUrl(), strlen(ADMIDIO_URL));
    }

    /**
     * Point the menu entries of a plugin at the URL that is live now.
     *
     * Whether the pages of a plugin are published below modules/ is an installation decision that
     * can change, so the stored URL is refreshed whenever the pages are written again. An entry an
     * administrator pointed somewhere else on purpose is left alone.
     *
     * A plugin without modules/index.php has no page a menu entry could lead to. Its entries that
     * still point at one of its own URLs - the entry file older versions stored, or an index.php a
     * later version dropped - are removed instead, because they would only lead to an error.
     * @param Plugin $plugin The plugin whose menu entries are brought in line with its current pages.
     * @param int $componentId ID of the component of the plugin, which identifies its menu entries.
     *                         Nothing is done for 0, i.e. a plugin that is not installed.
     * @return void
     * @throws Exception
     */
    public static function updateMenuEntries(Plugin $plugin, int $componentId): void
    {
        global $gDb;

        if ($componentId === 0 || !isset($gDb)) {
            return;
        }

        $hasIndexPage = $plugin->hasIndexPage();
        $url = $hasIndexPage ? self::getMenuUrl($plugin) : '';
        $ownUrls = array(
            // The menu URL older versions stored for a plugin without modules/index.php.
            FOLDER_PLUGINS . '/' . $plugin->id . '/' . Plugin::ENTRY_FILE,
            FOLDER_PLUGINS . '/' . $plugin->id . '/' . Plugin::DIR_PAGES . '/index.php',
            FOLDER_MODULES . '/' . $plugin->id . '/index.php'
        );

        $statement = $gDb->queryPrepared('SELECT men_id FROM ' . TBL_MENU . ' WHERE men_com_id = ?', array($componentId));

        while ($menuId = $statement->fetchColumn()) {
            $menuEntry = new MenuEntry($gDb, (int)$menuId);
            if (!in_array((string)$menuEntry->getValue('men_url'), $ownUrls, true)) {
                continue;
            }

            if ($hasIndexPage) {
                $menuEntry->setValue('men_url', $url);
                $menuEntry->save();
            } else {
                // deleted through the entity, so that the deletion reaches the changelog
                $menuEntry->delete();
            }
        }
    }

    /**
     * Give the menu entries a plugin created itself the component of the plugin.
     *
     * db_scripts/install.php runs before the component record exists, so an entry it creates cannot
     * name the component yet. Such an entry is recognized by its internal name, which starts with
     * the ID of the plugin and a hyphen, e.g. **my-plugin-list**, and only an entry that belongs to
     * no component yet is taken. Once linked, the entry is shown only in organizations that enabled
     * the plugin and is removed together with the plugin, see removeMenuEntries().
     *
     * The name is compared in PHP and not with LIKE, because the underscore a plugin ID may contain
     * is a wildcard there, and case-insensitively, as MenuEntry treats internal names. An ID may
     * contain hyphens itself, so an entry that is named after another plugin whose ID continues
     * the one of this plugin - **my-plugin-extra-list** of the plugin **my-plugin-extra** - is
     * left to that plugin.
     * @param Plugin $plugin The plugin whose own menu entries are linked; its ID is the prefix of
     *                       their internal names.
     * @param int $componentId ID of the component of the plugin that the entries are linked to.
     * @return void
     * @throws Exception
     */
    private static function linkOwnMenuEntries(Plugin $plugin, int $componentId): void
    {
        global $gDb;

        $prefix = strtoupper($plugin->id . '-');
        $otherPrefixes = array();
        foreach (array_keys(PluginRegistry::all()) as $id) {
            $otherPrefix = strtoupper($id . '-');
            if ($otherPrefix !== $prefix && str_starts_with($otherPrefix, $prefix)) {
                $otherPrefixes[] = $otherPrefix;
            }
        }

        $statement = $gDb->queryPrepared(
            'SELECT men_id, men_name_intern FROM ' . TBL_MENU . ' WHERE men_com_id IS NULL OR men_com_id = 0'
        );

        foreach ($statement->fetchAll() as $row) {
            $name = strtoupper((string)$row['men_name_intern']);
            if (!str_starts_with($name, $prefix)) {
                continue;
            }
            foreach ($otherPrefixes as $otherPrefix) {
                if (str_starts_with($name, $otherPrefix)) {
                    continue 2;
                }
            }

            // saved through the entity, so that the change reaches the changelog
            $menuEntry = new MenuEntry($gDb, (int)$row['men_id']);
            $menuEntry->setValue('men_com_id', $componentId);
            $menuEntry->save();
        }
    }

    /**
     * Remove the menu entries that belong to the component of the plugin.
     *
     * They are read and deleted through the entity, so that the deletion reaches the changelog like
     * every other deletion of a menu entry.
     * @param int $componentId
     * @return void
     * @throws Exception
     */
    public static function removeMenuEntries(int $componentId): void
    {
        global $gDb;

        $statement = $gDb->queryPrepared('SELECT men_id FROM ' . TBL_MENU . ' WHERE men_com_id = ?', array($componentId));

        while ($menuId = $statement->fetchColumn()) {
            $menuEntry = new MenuEntry($gDb, (int)$menuId);
            $menuEntry->delete();
        }
    }
}
