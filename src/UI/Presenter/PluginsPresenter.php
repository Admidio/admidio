<?php
namespace Admidio\UI\Presenter;

use Admidio\Changelog\Service\ChangelogService;
use Admidio\Components\Entity\Component;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginCrashGuard;
use Admidio\Infrastructure\Plugins\PluginInstaller;
use Admidio\Infrastructure\Plugins\PluginLoader;
use Admidio\Infrastructure\Plugins\PluginPages;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Plugins\PluginStore;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Component\DataTables;

/**
 * @brief The plugin administration.
 *
 * The page lists every plugin the installation knows - the directories below **plugins/** and the
 * plugins that are only left in the database because their files were deleted - grouped by the six
 * states of the PluginRegistry, and offers the operations of the PluginInstaller for each of them.
 *
 * A broken plugin is listed with the reason it is broken. A structural problem the manifest reader
 * found - a missing manifest, a broken one, an invalid folder name - is shown as a translated
 * message, keyed off Plugin::$errorCode; Plugin::$error itself stays an English diagnostic for the
 * CLI and the log. An unmet version, PHP, extension or plugin-dependency requirement from
 * Plugin::checkRequirements() is shown as the English diagnostic it is, because it names a version
 * string or an extension name that is not worth translating around.
 *
 * **Code example**
 * ```
 * $page = new PluginsPresenter();
 * $page->createList();
 * $page->show();
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class PluginsPresenter extends PagePresenter
{
    /**
     * The groups of the list, in the order they are shown, as group ID => language string ID of the
     * heading. A group with no plugin in it is dropped before the list is rendered.
     */
    private const GROUPS = array(
        PluginRegistry::STATE_ENABLED => 'SYS_ENABLED',
        PluginRegistry::STATE_UPDATE => 'SYS_UPDATE_AVAILABLE',
        PluginRegistry::STATE_AVAILABLE => 'SYS_EXTENSIONS_AVAILABLE',
        PluginRegistry::STATE_BROKEN => 'SYS_PLUGIN_BROKEN',
        PluginRegistry::STATE_ORPHANED => 'SYS_PLUGIN_ORPHANED'
    );

    /**
     * Create the list of all plugins with the operations available to the current organization.
     * @return void
     * @throws Exception
     */
    public function createList(): void
    {
        global $gL10n;

        $this->setHtmlID('adm_plugins');
        $this->setHeadline($gL10n->get('SYS_PLUGIN_MANAGER'));
        $this->setContentFullWidth();

        if (PluginInstaller::canManageInstallation()) {
            // Adding a plugin is a different question from managing the ones that are here: from the
            // plugin directory, or from a file the administrator already has. Each has a page of its own.
            $this->addPageFunctionsMenuItem(
                'plugin_add',
                $gL10n->get('SYS_PLUGIN_ADD_FROM_DIRECTORY'),
                SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php', array('mode' => 'add')),
                'bi-box-seam'
            );
            $this->addPageFunctionsMenuItem(
                'plugin_upload',
                $gL10n->get('SYS_PLUGIN_UPLOAD_FILE'),
                SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php', array('mode' => 'upload_form')),
                'bi-upload'
            );
        }

        $this->addJavascript('
            $(document).on("click", ".admidio-open-close-caret", function() {
                showHideBlock($(this));
            });
        ', true);

        $this->addActionJavascript();

        // The settings of a plugin open in a dialog that is loaded later, when there is no page any
        // more to add files to. A panel with a multiselect (roles, languages, ...) needs Select2, so
        // it is loaded here, as the preferences page does for its panels.
        $this->addCssFile(ADMIDIO_URL . FOLDER_LIBS . '/select2/css/select2.css');
        $this->addCssFile(ADMIDIO_URL . FOLDER_LIBS . '/select2-bootstrap-theme/select2-bootstrap-5-theme.css');
        $this->addJavascriptFile(ADMIDIO_URL . FOLDER_LIBS . '/select2/js/select2.js');
        $this->addJavascriptFile(ADMIDIO_URL . FOLDER_LIBS . '/select2/js/i18n/' . $gL10n->getLanguageLibs() . '.js');

        $this->pageContent .= $this->createListContent();
    }

    /**
     * The list content alone, without the surrounding page: the group headings, the table and the
     * card view. This is what the page shows on first load and what the state toggle re-fetches
     * afterwards, so that enabling or disabling a plugin never has to reload the whole page - only
     * the list, which is also the only part a toggle actually changes.
     * @return string The HTML of the list content, wrapped in one container the toggle replaces.
     * @throws Exception
     */
    public function createListContent(): string
    {
        global $gL10n;

        $this->smarty->assign('list', $this->getGroups());
        $this->smarty->assign('failures', PluginLoader::getFailures());
        $this->smarty->assign('crashedPlugins', self::getCrashNotices());
        $rootOrganization = PluginInstaller::canManageInstallation() ? null : PluginInstaller::getRootOrganization();
        $this->smarty->assign('pluginAdministrationNotice', $rootOrganization === null ? ''
            : $gL10n->get('SYS_PLUGINS_MANAGED_BY_ORGANIZATION', array($rootOrganization->getValue('org_longname'))));
        $this->smarty->assign('l10n', $gL10n);

        try {
            return $this->smarty->fetch('modules/plugins.list.tpl');
        } catch (\Smarty\Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * What the administrators are told about the plugins that are kept out after a crash: one notice
     * per crashed plugin, with the plugins that are kept out because they require it, and the
     * address that tries it again. Template: sys-template-parts/plugins.crashed.tpl.
     *
     * The plugin administration and the overview show the notices to administrators. Only
     * administrators of a root organization can retry the failed plugins.
     * @return array<int,array{message: string, dependants: string, location: string, time: string, retryUrl: string, csrfToken: string}>
     * @throws Exception
     */
    public static function getCrashNotices(): array
    {
        global $gCurrentUser, $gCurrentSession, $gL10n, $gSettingsManager;

        if (!isset($gCurrentUser) || !$gCurrentUser->isAdministrator()) {
            return array();
        }

        $canRetry = PluginInstaller::canManageInstallation();
        $crashes = PluginCrashGuard::getActive();
        if ($crashes === array()) {
            return array();
        }

        $excluded = PluginRegistry::getExcluded();
        $notices = array();

        foreach ($crashes as $id => $crash) {
            $dependants = array();
            foreach ($excluded as $excludedId => $cause) {
                if ($cause === $id && $excludedId !== $id) {
                    $dependants[] = self::getPluginName((string)$excludedId);
                }
            }

            $time = \DateTime::createFromFormat(DATE_ATOM, $crash['time']);

            $notices[] = array(
                'message' => $gL10n->get('SYS_PLUGIN_CRASHED', array(
                    self::getPluginName($id),
                    SecurityUtils::encodeHTML($crash['error'])
                )),
                'dependants' => $dependants === array() ? ''
                    : $gL10n->get('SYS_PLUGIN_CRASHED_DEPENDANTS', array(implode(', ', $dependants))),
                'location' => SecurityUtils::encodeHTML($crash['file'] . ($crash['line'] > 0 ? ':' . $crash['line'] : '')),
                'time' => $time === false ? SecurityUtils::encodeHTML($crash['time'])
                    : $time->format($gSettingsManager->getString('system_date') . ' ' . $gSettingsManager->getString('system_time')),
                'retryUrl' => $canRetry ? SecurityUtils::encodeUrl(
                    ADMIDIO_URL . FOLDER_MODULES . '/plugins.php',
                    array('mode' => 'retry', 'plugin' => $id)
                ) : '',
                'csrfToken' => $canRetry ? $gCurrentSession->getCsrfToken() : ''
            );
        }

        return $notices;
    }

    /**
     * Enable a plugin whose files were just added and return the answer for the browser. The
     * installation from the plugin directory and the upload of a ZIP file both answer with it.
     *
     * If enabling fails, e.g. on a requirement this installation does not meet, the files stay in place
     * and the reason is shown; the plugin can be enabled in the plugin manager once that is solved.
     * The reason can quote the manifest of the plugin, and both callers show the message as HTML,
     * so it is encoded. A plugin that waits for its update afterwards - its update scripts failed,
     * or the files of an installed plugin were replaced by a newer version - is not active until it
     * is updated, and the message says so.
     * @param string $id ID of the plugin whose files were added.
     * @return array{status: string, message: string}
     * @throws Exception
     */
    public static function enableAddedPlugin(string $id): array
    {
        global $gL10n;

        try {
            $enabled = PluginInstaller::enableAdded($id);
        } catch (Exception $e) {
            PluginRegistry::reset();

            return array(
                'status' => 'error',
                'message' => $gL10n->get(
                    PluginRegistry::getState($id) === PluginRegistry::STATE_UPDATE
                        ? 'SYS_PLUGIN_INSTALLED_UPDATE_INCOMPLETE' : 'SYS_PLUGIN_INSTALLED_NOT_ENABLED',
                    array($id, SecurityUtils::encodeHTML($e->getMessage()))
                )
            );
        }

        if ($enabled) {
            $messageId = 'SYS_PLUGIN_INSTALLED_AND_ENABLED';
        } else {
            PluginRegistry::reset();
            $messageId = PluginRegistry::getState($id) === PluginRegistry::STATE_UPDATE
                ? 'SYS_PLUGIN_PACKAGE_REPLACED_UPDATE_PENDING' : 'SYS_PLUGIN_PACKAGE_REPLACED';
        }

        return array(
            'status' => 'success',
            'message' => $gL10n->get($messageId, array($id))
        );
    }

    /**
     * The translated name of a plugin, encoded for HTML. A plugin that is kept out is not loaded,
     * so its language file has to be put on the search path first.
     * @param string $id
     * @return string
     */
    private static function getPluginName(string $id): string
    {
        $plugin = PluginRegistry::get($id);
        if ($plugin === null) {
            return SecurityUtils::encodeHTML($id);
        }

        PluginLoader::registerLanguages($plugin);

        return SecurityUtils::encodeHTML(Language::translateIfTranslationStrId($plugin->name));
    }

    /**
     * The page of the plugin directory: the plugins published for Admidio, to add one the
     * installation does not have yet. A plugin file the administrator already has is uploaded on a
     * page of its own, which this page leads to as well.
     * @return void
     * @throws Exception
     */
    public function createAddPage(): void
    {
        global $gL10n;

        $this->setHtmlID('adm_plugins_add');
        $this->setHeadline($gL10n->get('SYS_PLUGIN_DIRECTORY'));

        // The page is reached from the plugin manager and has to lead back to it.
        $this->addPageFunctionsMenuItem(
            'plugin_add_back',
            $gL10n->get('SYS_BACK'),
            SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php'),
            'bi-arrow-left-circle-fill'
        );
        $this->addPageFunctionsMenuItem(
            'plugin_upload',
            $gL10n->get('SYS_PLUGIN_UPLOAD_FILE'),
            SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php', array('mode' => 'upload_form')),
            'bi-upload'
        );

        $this->addActionJavascript();

        /*
         * The catalogue is read from the cache, so this costs nothing on most requests. When it
         * cannot be read the page says so and offers a refresh instead of showing an empty table
         * that looks like a store with nothing in it.
         *
         * Everything the catalogue says comes from a server on the internet, so each text is
         * escaped here and the link and the icon must have the expected form - the template prints
         * them as they are. The name is escaped before it goes into the confirmation message as
         * well, because the message box shows that message as HTML.
         */
        $store = array();
        foreach (PluginStore::getPlugins() as $entry) {
            $name = SecurityUtils::encodeHTML(Language::translateIfTranslationStrId((string)($entry['name'] ?? $entry['id'])));

            $row = array(
                'id' => (string)$entry['id'],
                'uuid' => (string)$entry['id'],
                'name' => $name,
                'description' => SecurityUtils::encodeHTML(Language::translateIfTranslationStrId(PluginStore::getDescription($entry))),
                'author' => SecurityUtils::encodeHTML((string)($entry['author'] ?? '')),
                'url' => $this->getStoreUrl((string)($entry['url'] ?? '')),
                'icon' => preg_match('/^bi-[a-z0-9-]+$/', (string)($entry['icon'] ?? '')) === 1 ? (string)$entry['icon'] : 'bi-puzzle',
                'version' => SecurityUtils::encodeHTML((string)$entry['release']['version']),
                'prereleaseLabel' => $this->getPrereleaseLabel(PluginStore::getReleaseStatus($entry['release'])),
                'installed' => (bool)$entry['installed'],
                'installedVersion' => SecurityUtils::encodeHTML((string)$entry['installedVersion'])
            );

            // A plugin this installation already has is shown, but there is nothing to do to it here
            // - the plugin manager is where it is enabled, configured and removed.
            if (!$row['installed']) {
                $legacy = $entry['legacy'];
                // Installing is the one thing to do on this page, so it is a labelled button rather
                // than the small icon of a list action.
                $install = array(
                    'dataHref' => $this->actionScript((string)$entry['id'], 'store_install', array(), $legacy ? 'update' : 'install'),
                    'dataMessage' => $gL10n->get($legacy ? 'SYS_WANT_UPDATE_LEGACY_PLUGIN' : 'SYS_WANT_INSTALL_AND_ENABLE_FROM_STORE', array($name)),
                    'icon' => $legacy ? 'bi-arrow-clockwise' : 'bi-download',
                    'label' => $gL10n->get($legacy ? 'SYS_PLUGIN_UPDATE' : 'SYS_INSTALL'),
                    'tooltip' => $gL10n->get($legacy ? 'SYS_PLUGIN_LEGACY_UPDATE' : 'SYS_PLUGIN_STORE_INSTALL')
                );
                if ($row['prereleaseLabel'] !== '') {
                    $install = $this->withPrereleaseWarning($install, $legacy ? 'SYS_PLUGIN_UPDATE' : 'SYS_INSTALL');
                }
                $row['install'] = $install;
            }

            $store[] = $row;
        }

        if ($store !== array()) {
            $dataTables = new DataTables($this, 'adm_plugin_store_table');
            $dataTables->disableColumnsSort(array(3));
            $dataTables->createJavascript(count($store), 4);
        }

        $this->smarty->assign('store', $store);
        $this->smarty->assign('storeError', PluginStore::getError());
        $this->smarty->assign('storeUrl', PluginStore::getUrl());
        $this->smarty->assign('storeRefreshHref', $this->actionScript('', 'store_refresh'));
        $this->smarty->assign('l10n', $gL10n);

        try {
            $this->pageContent .= $this->smarty->fetch('modules/plugins.add.tpl');
        } catch (\Smarty\Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * The page that installs a plugin from a ZIP file the administrator already has.
     * @return void
     * @throws Exception
     */
    public function createUploadPage(): void
    {
        global $gL10n, $gCurrentSession;

        $this->setHtmlID('adm_plugins_upload');
        $this->setHeadline($gL10n->get('SYS_PLUGIN_UPLOAD_FILE'));

        $this->addPageFunctionsMenuItem(
            'plugin_upload_back',
            $gL10n->get('SYS_BACK'),
            SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php'),
            'bi-arrow-left-circle-fill'
        );

        $form = new FormPresenter(
            'adm_plugin_upload_form',
            'modules/plugins.upload.tpl',
            SecurityUtils::encodeUrl(
                ADMIDIO_URL . FOLDER_MODULES . '/plugins.php',
                array('mode' => 'upload')
            ),
            $this,
            array('enableFileUpload' => true)
        );

        $form->addFileUpload(
            'userfile',
            $gL10n->get('SYS_CHOOSE_FILE'),
            array(
                'property' => FormPresenter::FIELD_REQUIRED,
                'allowedMimeTypes' => array('application/zip', 'application/x-zip-compressed'),
                'helpTextId' => 'SYS_PLUGIN_INSTALL_AND_ENABLE_FROM_FILE_DESC'
            )
        );

        /*
         * Replacing is off unless it is asked for, because an archive that happens to carry the ID
         * of an installed plugin would otherwise overwrite it without anybody deciding to.
         */
        $form->addCheckbox(
            'plugin_replace',
            $gL10n->get('SYS_PLUGIN_PACKAGE_REPLACE'),
            false,
            array('helpTextId' => 'SYS_PLUGIN_PACKAGE_REPLACE_DESC')
        );

        $form->addSubmitButton(
            'adm_button_upload_plugin',
            $gL10n->get('SYS_PLUGIN_UPLOAD_FILE'),
            array('icon' => 'bi-upload', 'class' => 'offset-sm-3')
        );

        /*
         * addToHtmlPage() renders the template into the page and binds the Admidio form submit,
         * which posts the form as FormData - so the file actually reaches the server - and expects
         * the JSON that mode=upload answers with.
         */
        $this->addActionJavascript();
        $form->addToHtmlPage();
        $gCurrentSession->addFormObject($form);
    }

    /**
     * The settings panel of one plugin, wrapped as the content of a dialog.
     *
     * The panel itself is the very same one the preferences page shows - the plugin builds it, or it
     * is generated from the manifest - so a plugin never has to know that its settings can also be
     * opened from here.
     * @param Plugin $plugin
     * @return string The HTML of the dialog content.
     * @throws Exception
     */
    public function createSettings(Plugin $plugin): string
    {
        global $gL10n;

        $panel = $this->getSettingsPanelId($plugin);
        if ($panel === '') {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $this->smarty->assign('pluginName', Language::translateIfTranslationStrId($plugin->name));
        $this->smarty->assign('pluginPanelBody', PluginPanel::create($panel, new PreferencesPresenter($panel)));
        /*
         * The form of the panel posts to the preferences page, which answers with the address of
         * the preferences page and would take the administrator away from the plugin list. Saving
         * through this module instead keeps them where they were.
         */
        $this->smarty->assign('pluginSaveUrl', SecurityUtils::encodeUrl(
            ADMIDIO_URL . FOLDER_MODULES . '/plugins.php',
            array('mode' => 'settings_save', 'plugin' => $plugin->id)
        ));
        $this->smarty->assign('l10n', $gL10n);

        try {
            return $this->smarty->fetch('modules/plugins.settings.tpl');
        } catch (\Smarty\Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * The plugins of every state that has one, with everything the template shows for them.
     * @return array<string,array{id: string, name: string, entries: array<int,array<string,mixed>>}>
     * @throws Exception
     */
    private function getGroups(): array
    {
        global $gL10n;

        $groups = array();
        foreach (self::GROUPS as $state => $headline) {
            $groups[$state] = array('id' => $state, 'name' => $gL10n->get($headline), 'entries' => array());
        }

        foreach ($this->getPluginIds() as $id) {
            $plugin = PluginRegistry::get($id);
            $state = PluginRegistry::getState($plugin ?? $id);
            $groups[self::groupOf($state)]['entries'][] = $this->getEntry($id, $plugin, $state);
        }

        return array_filter($groups, static fn(array $group): bool => $group['entries'] !== array());
    }

    /**
     * The group of the list a plugin in this state is shown in.
     *
     * A plugin that was never prepared in the database and one that is prepared but switched off are
     * the same thing to an administrator: it is there and it is not running. Whether Admidio already
     * holds rows for it is a detail of how enabling works, not a state anybody chose.
     * @param string $state One of the PluginRegistry STATE_* constants.
     * @return string The key of one of the GROUPS.
     */
    private static function groupOf(string $state): string
    {
        return $state === PluginRegistry::STATE_DISABLED ? PluginRegistry::STATE_AVAILABLE : $state;
    }

    /**
     * The IDs of every plugin the installation knows: the directories below plugins/ and the
     * plugins that are only left in the database because their files were deleted.
     * @return array<int,string>
     * @throws Exception
     */
    private function getPluginIds(): array
    {
        $ids = array_unique(array_merge(
            array_keys(PluginRegistry::all()),
            array_keys(PluginRegistry::getInstallations())
        ));
        sort($ids);

        return $ids;
    }

    /**
     * The JavaScript that performs the operations of the plugin manager.
     *
     * Installing, updating and removing all change what the other rows may offer, so those still
     * reload the whole page rather than one row being patched. Enabling and disabling is different:
     * an administrator switches several plugins in a row, so stable plugins do not ask for
     * confirmation or reload the page: the toggle flips its own icon and dims
     * its row before the request even answers, so the click itself already looks like something
     * happened, and once the answer arrives it re-fetches the list content and replaces it, which
     * still lets a plugin move to another group or change its actions.
     *
     * A plugin whose own pages get it a menu entry (Plugin::wantsMenuEntry()) is different again:
     * enabling or disabling it can add, remove or change that entry, which nothing outside
     * #adm_plugins_list would otherwise learn about, so its toggle is reloadTogglePlugin() instead -
     * still dims the row for the same immediate feedback, but then does a genuine
     * Post/Redirect/Get (redirectPost(), the same mechanism admidio-send-csrf-token elements use)
     * rather than an AJAX call, so the server's response is a normal full-page navigation.
     * @return void
     * @throws Exception
     */
    private function addActionJavascript(): void
    {
        global $gL10n;

        $errorTitle = json_encode($gL10n->get('SYS_ERROR'), JSON_THROW_ON_ERROR);
        $prereleaseWarning = json_encode($gL10n->get('SYS_PRERELEASE_VERSION_WARNING'), JSON_THROW_ON_ERROR);
        $warningTitle = json_encode($gL10n->get('SYS_WARNING'), JSON_THROW_ON_ERROR);
        $enableButtons = json_encode(array($gL10n->get('SYS_ENABLE'), $gL10n->get('SYS_CANCEL')), JSON_THROW_ON_ERROR);
        $installButtons = json_encode(array($gL10n->get('SYS_INSTALL'), $gL10n->get('SYS_CANCEL')), JSON_THROW_ON_ERROR);
        $removeAnywayButtons = json_encode(array($gL10n->get('SYS_PLUGIN_REMOVE_ANYWAY'), $gL10n->get('SYS_CANCEL')), JSON_THROW_ON_ERROR);
        // What the confirmation shows while an operation runs, by the progress kind actionScript() names.
        $progressMessages = json_encode(array(
            'install' => $gL10n->get('SYS_PLUGIN_STORE_INSTALLING'),
            'update' => $gL10n->get('SYS_PLUGIN_STORE_UPDATING'),
            'default' => $gL10n->get('SYS_PLEASE_WAIT')
        ), JSON_THROW_ON_ERROR | JSON_HEX_TAG);

        $this->addJavascript('
            function confirmPrereleasePlugin(link) {
                if (link.dataset.prereleaseConfirmed === "1") {
                    delete link.dataset.prereleaseConfirmed;
                    return false;
                }
                if (link.dataset.prereleaseConfirmation !== "1") {
                    return false;
                }

                messageBox(' . $prereleaseWarning . ', ' . $warningTitle . ', "warning", "yes-no",
                    "", ' . $enableButtons . ');
                document.getElementById("adm_messagebox_button_yes").onclick = function() {
                    $("#adm_modal_messagebox").modal("hide");
                    link.dataset.prereleaseConfirmed = "1";
                    link.click();
                };
                return true;
            }

            function submitPluginUpload() {
                const form = document.getElementById("adm_plugin_upload_form");
                $("#adm_modal_messagebox").modal("hide");
                form.dataset.prereleaseConfirmed = "1";
                form.requestSubmit();
            }

            $(function() {
                const pluginUploadForm = document.getElementById("adm_plugin_upload_form");
                if (!pluginUploadForm) {
                    return;
                }
                pluginUploadForm.addEventListener("submit", function(event) {
                    if (this.dataset.prereleaseConfirmed === "1") {
                        delete this.dataset.prereleaseConfirmed;
                        return;
                    }
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    if (this.dataset.prereleaseChecking === "1") {
                        return;
                    }
                    this.dataset.prereleaseChecking = "1";
                    const form = this;
                    const url = new URL(this.action, window.location.href);
                    url.searchParams.set("mode", "upload_check");
                    $.ajax({
                        url: url.toString(),
                        method: "POST",
                        data: new FormData(this),
                        processData: false,
                        contentType: false
                    }).done(function(data) {
                        const result = parsePluginResponse(data);
                        if (result.status === "prerelease") {
                            messageBox(' . $prereleaseWarning . ', ' . $warningTitle . ', "warning", "yes-no", "submitPluginUpload();", ' . $installButtons . ');
                        } else if (result.status === "success") {
                            submitPluginUpload();
                        } else {
                            showPluginActionError(result.message);
                        }
                    }).fail(function(jqXHR) {
                        showPluginActionError(jqXHR.status === 0 ? "" : "HTTP " + jqXHR.status + " " + jqXHR.statusText);
                    }).always(function() {
                        delete form.dataset.prereleaseChecking;
                    });
                }, true);
            });

            function parsePluginResponse(data) {
                let status = "error";
                let message = "";

                try {
                    const parsed = JSON.parse(data);
                    status = parsed.status;
                    if (typeof parsed.message !== "undefined") {
                        message = parsed.message;
                    }
                } catch (e) {
                    message = data;
                }

                return { status: status, message: message };
            }

            function showPluginActionMessage(status, message) {
                const messageText = $("#adm_status_message");

                if (status === "success") {
                    messageText.html("<div class=\"alert alert-success\"><i class=\"bi bi-check-lg\"></i> "
                        + message + "</div>");
                } else {
                    if (message.length === 0) {
                        message = "Error: Undefined error occurred!";
                    }
                    messageText.html("<div class=\"alert alert-danger\"><i class=\"bi bi-exclamation-circle-fill\"></i> "
                        + message + "</div>");
                }
            }

            /*
             * The failure of an operation that runs without a dialog. #adm_status_message lives in
             * the footer of the message modal, so writing into it only shows something while that
             * modal is open - the state toggle deliberately opens none, and its failure would be
             * silent. So it brings its own modal along.
             */
            function showPluginActionError(message) {
                if (message.length === 0) {
                    message = "Error: Undefined error occurred!";
                }

                messageBox(message, ' . $errorTitle . ', "error");
            }

            /*
             * The uninstall script of a plugin failed, and nothing was removed. The confirmation is
             * still open, so it is reused to ask whether to remove the plugin without the script -
             * the same operation again, with that decision added to it.
             */
            function askToRemoveWithoutUninstallScript(url, csrfToken, progress, message) {
                const buttonLabels = ' . $removeAnywayButtons . ';
                const skipUrl = new URL(url, window.location.href);
                skipUrl.searchParams.set("skip_uninstall_script", "1");

                $("#adm_status_message").html("");
                $("#adm_modal_messagebox .modal-title").text(' . $warningTitle . ');
                $("#adm_modal_messagebox .modal-body").html("<p class=\"alert alert-warning\"><i class=\"bi bi-exclamation-triangle-fill\" style=\"font-size: 2rem;\"></i>"
                    + message + "</p>");
                $("#adm_messagebox_button_yes").text(buttonLabels[0]).show();
                $("#adm_messagebox_button_no").text(buttonLabels[1]).show();
                document.getElementById("adm_messagebox_button_yes").onclick = function() {
                    callPluginAction(skipUrl.toString(), csrfToken, progress);
                };
            }

            function callPluginAction(url, csrfToken, progress) {
                const progressMessages = ' . $progressMessages . ';

                /*
                 * The confirmation stays open to show the result. Its buttons must not start the
                 * same action a second time meanwhile, and the administrator has to see that
                 * something is happening - a download can take a while. messageBox() shows the
                 * buttons again for the next confirmation.
                 */
                $("#adm_messagebox_button_yes, #adm_messagebox_button_no").hide();
                $("#adm_status_message").html("<div class=\"d-flex align-items-center\" role=\"status\">"
                    + "<div class=\"spinner-border spinner-border-sm text-primary me-2 flex-shrink-0\" aria-hidden=\"true\"></div>"
                    + "<span></span></div>")
                    .find("span").text(progressMessages[progress] || progressMessages["default"]);

                /*
                 * An error stays until the administrator closes the dialog: it is the only place the
                 * reason is shown. The operation may have changed something before it failed - an
                 * installation keeps the files it added - so the page is reloaded once the dialog
                 * is closed, and also when the request itself got no answer, which does not mean
                 * that the server did nothing. An operation started without a confirmation, like
                 * refreshing the plugin directory, has no dialog open and gets one of its own.
                 */
                function keepPluginActionError(message) {
                    const $messageBox = $("#adm_modal_messagebox");

                    if ($messageBox.hasClass("show")) {
                        showPluginActionMessage("error", message);
                        $("#adm_messagebox_button_no").show();
                    } else {
                        showPluginActionError(message);
                    }

                    $messageBox.one("hidden.bs.modal", function() {
                        location.reload();
                    });
                }

                $.post(url, { "adm_csrf_token": csrfToken }, function(data) {
                    const result = parsePluginResponse(data);

                    if (result.status === "uninstall_script_failed") {
                        askToRemoveWithoutUninstallScript(url, csrfToken, progress, result.message);
                        return;
                    }

                    if (result.status !== "success") {
                        keepPluginActionError(result.message);
                        return;
                    }

                    showPluginActionMessage(result.status, result.message);

                    setTimeout(function() {
                        $("#adm_modal").modal("hide");
                        $("#adm_modal_messagebox").modal("hide");
                        location.reload();
                    }, 2000);
                }).fail(function(jqXHR) {
                    keepPluginActionError(getRequestFailedMessage(jqXHR));
                });
            }

            function togglePlugin(link, url, csrfToken, refreshUrl) {
                const $link = $(link);
                const $row = $link.closest("tr, .card");

                // A row already mid-flight ignores a second click rather than firing another request.
                if ($row.css("pointer-events") === "none") {
                    return;
                }

                const $icon = $link.find("i");
                if (confirmPrereleasePlugin(link)) {
                    return;
                }

                // Optimistic update: flip the icon and dim the row right away, so the click gives
                // immediate feedback instead of looking unresponsive until the request comes back.
                $icon.toggleClass("bi-toggle-on bi-toggle-off");
                $link.toggleClass("text-success text-secondary");
                $row.css({ "opacity": 0.5, "pointer-events": "none" });

                function revert() {
                    $icon.toggleClass("bi-toggle-on bi-toggle-off");
                    $link.toggleClass("text-success text-secondary");
                    $row.css({ "opacity": "", "pointer-events": "" });
                }

                $.post(url, { "adm_csrf_token": csrfToken }, function(data) {
                    const result = parsePluginResponse(data);

                    if (result.status === "success") {
                        showPluginActionMessage(result.status, result.message);
                        $.get(refreshUrl, function(html) {
                            $("#adm_plugins_list").replaceWith(html);
                        });
                    } else {
                        // The plugin stayed as it was, so the optimistic flip has to be taken back
                        // before the administrator is told why.
                        revert();
                        showPluginActionError(result.message);
                    }
                }).fail(function(jqXHR) {
                    revert();
                    // A request that never produced an answer has no message of its own, so the
                    // HTTP status is all there is to report.
                    showPluginActionError(jqXHR.status === 0 ? "" : "HTTP " + jqXHR.status + " " + jqXHR.statusText);
                });
            }

            function reloadTogglePlugin(link, url, csrfToken) {
                const $row = $(link).closest("tr, .card");

                // A row already mid-flight ignores a second click; the page is about to navigate
                // away anyway once the request lands.
                if ($row.css("pointer-events") === "none") {
                    return;
                }
                if (confirmPrereleasePlugin(link)) {
                    return;
                }

                // No optimistic icon flip - the page is about to reload either way, so dimming the
                // row is the only feedback that is worth giving here.
                $row.css({ "opacity": 0.5, "pointer-events": "none" });

                redirectPost(url, { "adm_csrf_token": csrfToken });
            }
        ');
    }

    /**
     * The homepage link of a catalogue entry, ready to be printed into an href attribute.
     *
     * Only web addresses are accepted: the catalogue comes from a server on the internet, and a
     * javascript: or data: link in it would run in the administrator's session when clicked.
     * @param string $url The link as the catalogue gives it.
     * @return string The escaped link, or an empty string when it is not an http or https address.
     */
    private function getStoreUrl(string $url): string
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, array('http', 'https'), true) ? SecurityUtils::encodeHTML($url) : '';
    }

    /**
     * The translated badge label of a prerelease, or an empty string for a stable release.
     */
    private function getPrereleaseLabel(string $prerelease): string
    {
        global $gL10n;

        return match ($prerelease) {
            'dev' => $gL10n->get('SYS_DEV'),
            'alpha' => $gL10n->get('SYS_ALPHA'),
            'beta' => $gL10n->get('SYS_BETA'),
            'rc' => $gL10n->get('SYS_RC'),
            default => ''
        };
    }

    /**
     * One row of the list.
     * @param string $id ID of the plugin.
     * @param Plugin|null $plugin The plugin, or **null** for an orphan whose files are gone.
     * @param string $state One of the PluginRegistry STATE_* constants.
     * @return array<string,mixed>
     * @throws Exception
     */
    private function getEntry(string $id, ?Plugin $plugin, string $state): array
    {
        $homepage = $plugin?->homepage ?? '';

        /*
         * The name and the description of a plugin are usually keys of the plugin's own language
         * file, and that file is only on the search path once the plugin has been loaded. This list
         * shows plugins that are not loaded - available, disabled, waiting for an update - so it has
         * to put their language file there itself, or it would print the raw keys.
         */
        if ($plugin !== null) {
            PluginLoader::registerLanguages($plugin);
        }

        $versionState = $this->getVersionState($id, $plugin, $state);

        return array(
            'id' => $id,
            'uuid' => $id,
            'name' => $plugin === null ? $id : Language::translateIfTranslationStrId($plugin->name),
            'description' => $plugin === null ? '' : Language::translateIfTranslationStrId($plugin->description),
            'icon' => $plugin?->icon ?? '',
            'author' => $plugin?->author ?? '',
            'url' => $homepage,
            'urlHost' => $homepage === '' ? '' : (string)(parse_url($homepage, PHP_URL_HOST) ?? $homepage),
            'version' => $this->getVersion($id, $plugin),
            'prereleaseLabel' => $this->getPrereleaseLabel($plugin?->prerelease ?? ''),
            'versionState' => $versionState,
            'versionHint' => $this->getVersionHint($id, $versionState),
            'toggle' => $this->getStateToggle($id, $plugin, $state),
            'diagnostics' => $this->getDiagnostics($plugin, $state),
            'notes' => $this->getNotes($plugin),
            'actions' => $this->getActions($id, $plugin, $state)
        );
    }

    /**
     * The switch of the state column, which shows and changes the plugin's activation state.
     * The switch is only available to a root organization while the plugin is awaiting installation.
     *
     * It shows the state the plugin is in, not the operation a click performs, so that the column
     * can be read at a glance like a row of switches.
     *
     * A plugin with its own pages gets a menu entry (Plugin::wantsMenuEntry()) that enabling or
     * disabling it can add, remove or change, which nothing outside this page would otherwise learn
     * about - so its switch does a real Post/Redirect/Get instead of the AJAX call every other
     * switch uses: see toggleScript().
     * @param string $id ID of the plugin.
     * @param Plugin|null $plugin The plugin, or **null** for an orphan whose files are gone.
     * @param string $state One of the PluginRegistry STATE_* constants.
     * @return array<string,string>|null **null** for a plugin that cannot be enabled at all.
     * @throws Exception
     */
    private function getStateToggle(string $id, ?Plugin $plugin, string $state): ?array
    {
        global $gL10n;

        if ($plugin === null || !$plugin->isValid()
            || (!PluginInstaller::canManageInstallation() && !PluginRegistry::isInstalled($id))) {
            return null;
        }

        $enabled = PluginRegistry::isEnabled($id);

        return array(
            'icon' => $enabled ? 'bi bi-toggle-on' : 'bi bi-toggle-off',
            'class' => $enabled ? 'text-success' : 'text-secondary',
            'label' => $gL10n->get($enabled ? 'SYS_ENABLED' : 'SYS_DISABLED'),
            'tooltip' => $gL10n->get($enabled ? 'SYS_PLUGIN_DISABLE' : 'SYS_PLUGIN_ENABLE'),
            'prereleaseConfirmation' => !$enabled && $plugin->prerelease !== '' ? '1' : '0',
            'dataHref' => $this->toggleScript($id, $enabled, $plugin->wantsMenuEntry())
        );
    }

    /**
     * The version the list shows for a plugin: the version its files declare, because that is the
     * code that runs.
     *
     * Only when the files have nothing to say - an orphan whose files are gone, or a plugin whose
     * manifest is broken - does the list fall back to the version recorded in the database.
     * @param string $id ID of the plugin.
     * @param Plugin|null $plugin The plugin, or **null** for an orphan whose files are gone.
     * @return string The version, or an empty string if neither the files nor the database know one.
     * @throws Exception
     */
    private function getVersion(string $id, ?Plugin $plugin): string
    {
        $version = $plugin?->version ?? '';

        return $version !== '' ? $version : PluginRegistry::getInstalledVersion($id);
    }

    /**
     * Whether the version of a plugin is current, or what is newer than it.
     *
     * The registry has already decided whether the database lags behind the files, so the list must
     * not compare those two version strings again: a plugin whose files are gone has no declared
     * version to compare with, and one whose manifest is broken may have none either. What the
     * registry does not know is whether the store offers newer files, so that is asked here.
     * @param string $id ID of the plugin.
     * @param Plugin|null $plugin The plugin, or **null** for an orphan whose files are gone.
     * @param string $state One of the PluginRegistry STATE_* constants.
     * @return string **not_installed**, **update** (the database lags behind the files),
     *                **store_update** (the store offers newer files), **current** or **unknown**.
     * @throws Exception
     */
    private function getVersionState(string $id, ?Plugin $plugin, string $state): string
    {
        if (!PluginRegistry::isInstalled($id)) {
            return 'not_installed';
        }
        if ($state === PluginRegistry::STATE_UPDATE) {
            return 'update';
        }
        // A plugin that cannot run is not up to date, whatever version its files claim.
        if ($plugin === null || !$plugin->isValid() || $plugin->version === '') {
            return 'unknown';
        }
        if (PluginStore::getNewerRelease($id) !== null) {
            return 'store_update';
        }

        return 'current';
    }

    /**
     * The line under the version that says what is newer than it, so that the administrator sees
     * why the list offers an update without having to compare version numbers.
     * @param string $id ID of the plugin.
     * @param string $versionState What getVersionState() returned for the plugin.
     * @return string The translated hint as HTML, or an empty string when the version needs no comment.
     * @throws Exception
     */
    private function getVersionHint(string $id, string $versionState): string
    {
        global $gL10n;

        if ($versionState === 'update') {
            return PluginRegistry::isUpdateCompleted($id)
                ? $gL10n->get('SYS_PLUGIN_DATABASE_VERSION', array(PluginRegistry::getInstalledVersion($id)))
                : $gL10n->get('SYS_PLUGIN_UPDATE_INCOMPLETE');
        }
        if ($versionState === 'store_update') {
            $release = PluginStore::getNewerRelease($id);

            return $release === null ? '' : $gL10n->get('SYS_VERSION_AVAILABLE', array(SecurityUtils::encodeHTML((string)$release['version'])));
        }

        return '';
    }

    /**
     * Why a plugin cannot be used, or why its pages are not published.

    /**
     * What an administrator should know about a plugin that is working as intended.
     *
     * These are not diagnostics: nothing is wrong with the plugin. A plugin whose module is switched
     * off is installed, enabled and correct, it simply has nothing to show - which looks like a
     * broken plugin unless somebody says so.
     * @param Plugin|null $plugin
     * @return array<int,string> Translated messages, empty when there is nothing to say.
     * @throws Exception
     */
    private function getNotes(?Plugin $plugin): array
    {
        global $gL10n, $gDb;

        if ($plugin === null) {
            return array();
        }

        $notes = array();

        foreach ($plugin->getDisabledModules() as $module) {
            /*
             * The component of a module carries its name as a language key, so the note names the
             * module the way the rest of Admidio does rather than by its directory.
             */
            $component = new Component($gDb);
            $found = $component->readDataByColumns(array('com_name_intern' => strtoupper($module)));
            $name = $found ? Language::translateIfTranslationStrId((string)$component->getValue('com_name')) : $module;

            $notes[] = $gL10n->get('SYS_PLUGIN_MODULE_DISABLED', array($name));
        }

        return $notes;
    }

    /**
     * Why a plugin cannot be used, or why its pages are not published.
     *
     * A structural manifest problem (Plugin::$error set) is shown translated, via
     * translatePluginError(). An unmet version, PHP, extension or plugin-dependency requirement -
     * which is all Plugin::checkRequirements() can still find once the manifest itself is sound -
     * is shown as the English diagnostic it is; it names a version string or an extension name that
     * is not worth translating around.
     * @param Plugin|null $plugin
     * @param string $state One of the PluginRegistry STATE_* constants.
     * @return array<int,string>
     * @throws Exception
     */
    private function getDiagnostics(?Plugin $plugin, string $state): array
    {
        if ($plugin === null) {
            return array();
        }

        /*
         * checkRequirements() leads with $plugin->error when the manifest itself is the problem,
         * and in that case it never finds anything else: read() leaves requires empty for every
         * manifest error. So a structural problem is translated once here instead of calling
         * checkRequirements() at all, which would otherwise report the same problem twice.
         */
        $diagnostics = $plugin->error !== null
            ? array($this->translatePluginError($plugin))
            : $plugin->checkRequirements(PluginRegistry::getEnabledVersions());

        /*
         * The pages of an installed plugin may be blocked although the administrator allowed them.
         * A broken plugin is not asked: it already reported why it cannot be used at all.
         */
        if ($state !== PluginRegistry::STATE_BROKEN && PluginPages::isAllowed() && $plugin->hasPages()
            && PluginRegistry::isInstalled($plugin->id) && !PluginPages::isPublished($plugin)) {
            $obstacle = PluginPages::getObstacle($plugin);
            if ($obstacle !== null) {
                $diagnostics[] = $obstacle;
            }
        }

        return $diagnostics;
    }

    /**
     * The translated message for a structural manifest problem (Plugin::$error set).
     *
     * Plugin::$errorCode names which of a small, stable set of structural problems it is; anything
     * else - an invalid JSON manifest, a missing version, an unsafe autoload mapping - shares one
     * generic translated wrapper around the English detail, the same pattern
     * SYS_PLUGIN_PACKAGE_BROKEN_MANIFEST already uses for the equivalent problem in an uploaded
     * archive.
     * @param Plugin $plugin A plugin with $plugin->error !== null.
     * @return string
     */
    private function translatePluginError(Plugin $plugin): string
    {
        global $gL10n;

        return match ($plugin->errorCode) {
            Plugin::ERROR_INVALID_ID => $gL10n->get('SYS_PLUGIN_INVALID_ID', array($plugin->id)),
            Plugin::ERROR_ID_CONFLICT => $gL10n->get('SYS_PLUGIN_ID_CONFLICT', array($plugin->id)),
            Plugin::ERROR_NO_MANIFEST => $this->isLegacyWithUpdate($plugin)
                ? $gL10n->get('SYS_PLUGIN_LEGACY')
                : $gL10n->get('SYS_PLUGIN_NO_MANIFEST', array(Plugin::MANIFEST_FILE)),
            Plugin::ERROR_INVALID_MANIFEST => $gL10n->get('SYS_PLUGIN_INVALID_MANIFEST', array(Plugin::MANIFEST_FILE)),
            default => $gL10n->get('SYS_PLUGIN_INCOMPATIBLE', array((string)$plugin->error)),
        };
    }

    /**
     * Whether a plugin is a folder from before the plugin system that the plugin directory has a
     * version for. Such a plugin is not broken, it is waiting for that version.
     * @param Plugin|null $plugin
     * @return bool
     * @throws Exception
     */
    private function isLegacyWithUpdate(?Plugin $plugin): bool
    {
        return $plugin !== null && $plugin->errorCode === Plugin::ERROR_NO_MANIFEST
            && PluginStore::getEntry($plugin->id) !== null;
    }

    /**
     * The operations available for a plugin in its current state and organization.
     * @param string $id ID of the plugin.
     * @param Plugin|null $plugin The plugin, or **null** for an orphan whose files are gone.
     * @param string $state One of the PluginRegistry STATE_* constants.
     * @return array<int,array<string,string>>
     * @throws Exception
     */
    private function getActions(string $id, ?Plugin $plugin, string $state): array
    {
        global $gL10n;

        $actions = array();

        if ($state === PluginRegistry::STATE_ENABLED && $plugin !== null
            && $this->getSettingsPanelId($plugin) !== '') {
            // The settings open in a dialog, so that the administrator keeps their place in the list.
            $actions[] = array(
                'id' => 'settings',
                'popup' => true,
                'dataHref' => SecurityUtils::encodeUrl(
                    ADMIDIO_URL . FOLDER_MODULES . '/plugins.php',
                    array('mode' => 'settings', 'plugin' => $id)
                ),
                'icon' => 'bi bi-gear',
                'tooltip' => $gL10n->get('SYS_PLUGIN_PREFERENCES')
            );
        }

        $canManageInstallation = PluginInstaller::canManageInstallation();
        if ($canManageInstallation) {
            /*
             * There are two reasons a plugin can need updating - its files are newer than its
             * database, or the store offers newer files - and an administrator should not have to
             * know which. One action covers both, and the route does whatever is actually needed.
             * The update is pinned, so that the list shows it next to the settings instead of hiding
             * it in the menu.
             */
            $release = PluginRegistry::isInstalled($id) ? PluginStore::getNewerRelease($id) : null;
            if ($state === PluginRegistry::STATE_UPDATE || $release !== null) {
                $action = $this->action($id, 'update', 'bi bi-arrow-clockwise', 'SYS_PLUGIN_UPDATE', 'SYS_WANT_UPDATE_PLUGIN');
                if ($release !== null ? PluginStore::getReleaseStatus($release) !== 'stable' : ($plugin?->prerelease ?? '') !== '') {
                    $action = $this->withPrereleaseWarning($action, 'SYS_PLUGIN_UPDATE');
                }
                $action['pinned'] = true;
                $actions[] = $action;
            } elseif ($plugin?->errorCode === Plugin::ERROR_NO_MANIFEST && ($entry = PluginStore::getEntry($id)) !== null) {
                // The version for the plugin system replaces the old folder and is installed at once.
                $action = $this->action($id, 'store_install', 'bi bi-arrow-clockwise', 'SYS_PLUGIN_LEGACY_UPDATE', 'SYS_WANT_UPDATE_LEGACY_PLUGIN');
                if (PluginStore::getReleaseStatus($entry['release']) !== 'stable') {
                    $action = $this->withPrereleaseWarning($action, 'SYS_PLUGIN_UPDATE');
                }
                $action['pinned'] = true;
                $actions[] = $action;
            }
        }

        /*
         * The history of this one plugin. Its component record, its settings and its menu entries
         * all name that record as their related object, so the changelog can be filtered down to it -
         * installing, enabling, configuring and removing the plugin in one list.
         */
        $componentUuid = PluginRegistry::getComponentUuid($id);
        if ($componentUuid !== '') {
            $history = ChangelogService::displayHistoryButtonTable(
                array('components', 'preferences', 'menu'),
                true,
                array('related_id' => $componentUuid)
            );
            if ($history !== array()) {
                $actions[] = $history;
            }
        }
        /*
         * A plugin of the Admidio distribution has no remove action at all: its files come back with
         * the next core update, so offering to delete them would promise something Admidio cannot
         * keep. Disabling is what takes such a plugin out of use.
         */
        if (PluginRegistry::isBuiltIn($id)) {
            /*
             * An icon that is simply absent tells nobody why. This one does nothing when it is
             * clicked; it is there so that the tooltip can say what is going on.
             */
            $actions[] = array(
                'id' => 'built_in',
                'url' => 'javascript:void(0);',
                'icon' => 'bi bi-shield-lock',
                'tooltip' => $gL10n->get('SYS_PLUGIN_BUILT_IN')
            );
        } elseif ($canManageInstallation) {
            /*
             * Removing reaches every organization, so the question names the ones that are still
             * using the plugin - including those this administrator does not administrate.
             */
            $organizations = PluginRegistry::getEnabledOrganizations($id);

            $action = $this->action(
                $id,
                'remove',
                'bi bi-trash',
                'SYS_PLUGIN_REMOVE',
                $organizations === array() ? 'SYS_WANT_REMOVE_PLUGIN' : 'SYS_WANT_REMOVE_PLUGIN_ENABLED_IN',
                array(),
                $organizations === array() ? array($id) : array($id, implode(', ', $organizations))
            );

            // what the plugin itself says removal leaves behind, for example data in other systems
            $warnings = PluginInstaller::getRemovalWarnings($plugin ?? $id);
            if ($warnings !== array()) {
                $action['dataMessage'] .= '<br /><br />' . $gL10n->get('SYS_PLUGIN_REMOVAL_WARNINGS') . '<br />'
                    . implode('<br />', array_map(static fn (string $warning): string => '&bull; ' . SecurityUtils::encodeHTML($warning), $warnings));
            }
            $actions[] = $action;
        }

        return $actions;
    }


    /**
     * The preferences panel that holds the settings of a plugin, or an empty string if it has none.
     *
     * A plugin that registered a panel of its own is asked for it by the ID the panel convention
     * derives from the plugin ID.
     * @param Plugin $plugin
     * @return string
     */
    private function getSettingsPanelId(Plugin $plugin): string
    {
        $id = PluginPanel::normalizeId($plugin->id);

        return PluginPanel::get($id) === null ? '' : $id;
    }

    /**
     * One operation of the list, as a confirmed POST to this module.
     * @param string $id ID of the plugin.
     * @param string $mode Mode of modules/plugins.php that performs the operation.
     * @param string $icon
     * @param string $tooltip Language string ID of the tooltip.
     * @param string $message Language string ID of the confirmation question.
     * @param array<string,string> $parameters Further URL parameters of the operation.
     * @param array<int,string>|null $messageVariables What the confirmation question interpolates,
     *                                                 defaulting to the plugin ID alone.
     * @return array<string,string>
     * @throws Exception
     */
    private function action(
        string $id,
        string $mode,
        string $icon,
        string $tooltip,
        string $message,
        array $parameters = array(),
        ?array $messageVariables = null
    ): array {
        global $gL10n;

        return array(
            'id' => $mode,
            'dataHref' => $this->actionScript($id, $mode, $parameters),
            'dataMessage' => $gL10n->get($message, $messageVariables ?? array($id)),
            'icon' => $icon,
            'tooltip' => $gL10n->get($tooltip)
        );
    }

    private function withPrereleaseWarning(array $action, string $confirmLabel): array
    {
        global $gL10n;

        $action['dataMessage'] = $gL10n->get('SYS_PRERELEASE_VERSION_WARNING');
        $action['messageType'] = 'warning';
        $action['messageTitle'] = $gL10n->get('SYS_WARNING');
        $action['confirmLabel'] = $gL10n->get($confirmLabel);
        $action['cancelLabel'] = $gL10n->get('SYS_CANCEL');

        return $action;
    }

    /**
     * The JavaScript call that performs one operation, for the data-href of a confirmed link.
     * @param string $id ID of the plugin.
     * @param string $mode Mode of modules/plugins.php that performs the operation.
     * @param array<string,string> $parameters Further URL parameters of the operation.
     * @param string $progress What the confirmation shows while the operation runs: 'install',
     *                         'update' or 'default', see addActionJavascript().
     * @return string
     * @throws Exception
     */
    private function actionScript(string $id, string $mode, array $parameters = array(), string $progress = 'default'): string
    {
        global $gCurrentSession;

        $url = SecurityUtils::encodeUrl(
            ADMIDIO_URL . FOLDER_MODULES . '/plugins.php',
            array_merge(array('mode' => $mode, 'plugin' => $id), $parameters)
        );

        return 'callPluginAction(\'' . $url . '\', \'' . $gCurrentSession->getCsrfToken() . '\', \'' . $progress . '\')';
    }

    /**
     * The JavaScript call that flips a plugin's state, for the onclick of the unconfirmed toggle.
     *
     * A plugin with a menu entry of its own (Plugin::wantsMenuEntry()) needs a real page reload to
     * show a change to it - reloadTogglePlugin() dims the row for feedback and then does a genuine
     * Post/Redirect/Get (redirectPost(), the same mechanism admidio-send-csrf-token elements use),
     * so the server's redirect is a normal full-page navigation, not an AJAX response. Every other
     * plugin keeps the AJAX call that only ever re-fetches the list fragment.
     * @param string $id ID of the plugin.
     * @param bool $enabled Whether the plugin is enabled, so the call switches it the other way.
     * @param bool $reloadsPage Whether the plugin has a menu entry and therefore needs a real reload.
     * @return string
     * @throws Exception
     */
    private function toggleScript(string $id, bool $enabled, bool $reloadsPage): string
    {
        global $gCurrentSession;

        $url = SecurityUtils::encodeUrl(
            ADMIDIO_URL . FOLDER_MODULES . '/plugins.php',
            array('mode' => $enabled ? 'disable' : 'enable', 'plugin' => $id)
        );
        $csrfToken = $gCurrentSession->getCsrfToken();

        if ($reloadsPage) {
            return 'reloadTogglePlugin(this, \'' . $url . '\', \'' . $csrfToken . '\')';
        }

        $refreshUrl = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php', array('mode' => 'list_refresh'));

        return 'togglePlugin(this, \'' . $url . '\', \'' . $csrfToken . '\', \'' . $refreshUrl . '\')';
    }
}
