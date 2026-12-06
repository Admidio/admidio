<?php

namespace Admidio\Infrastructure\Plugins;

use Admidio\UI\Presenter\PagePresenter;

/**
 * One plugin as it exists on disk.
 *
 * A plugin is a directory below **plugins/** that contains a manifest **plugin.json**. Everything
 * else is optional and follows the directory conventions below. The directory name is the plugin ID
 * and the only identity a plugin ever has; the display name may change, be translated or be
 * duplicated by another plugin without any consequence.
 *
 * ```text
 * plugins/hello/
 * ├── plugin.json     manifest, the only required file
 * ├── plugin.php      optional entry file, included once when the plugin is loaded
 * ├── modules/        optional pages, ordinary Admidio module files
 * ├── src/            optional classes, reached through the "autoload" mapping
 * ├── languages/      optional language files, added to the language search path
 * ├── templates/      optional Smarty templates, added to the template search path
 * ├── assets/         optional css/js/images, reachable through assetUrl()
 * └── db_scripts/     optional install.sql/.php, uninstall.sql/.php and update_x_y.xml
 * ```
 *
 * Reading a plugin never executes plugin code and never throws. An unreadable, malformed or
 * incompatible manifest produces an object whose **error** describes the problem, so the plugin
 * administration can list and remove a broken plugin instead of breaking with it.
 *
 * **Code example**
 * ```
 * $plugin = Plugin::read(ADMIDIO_PATH . FOLDER_PLUGINS . '/hello');
 * if ($plugin->isValid()) {
 *     echo $plugin->id . ' ' . $plugin->version;
 * }
 * ```
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
final class Plugin
{
    /**
     * Name of the manifest file inside the plugin directory.
     */
    public const MANIFEST_FILE = 'plugin.json';

    /**
     * Name of the optional entry file that is included once when the plugin is loaded.
     */
    public const ENTRY_FILE = 'plugin.php';

    /**
     * Conventional subdirectories. None of them has to exist and none has to be declared.
     */
    public const DIR_PAGES = 'modules';
    public const DIR_LANGUAGES = 'languages';
    public const DIR_TEMPLATES = 'templates';
    public const DIR_ASSETS = 'assets';
    public const DIR_DB_SCRIPTS = 'db_scripts';

    /**
     * Stable codes for $error, so the administration can show a translated message to an
     * administrator instead of the raw (English) diagnostic. $error itself stays English: it is
     * also read by the CLI and logged, where a developer, not a member, is the reader.
     */
    public const ERROR_INVALID_ID = 'invalid_id';
    public const ERROR_ID_CONFLICT = 'id_conflict';
    /**
     * The length of the column that stores the installed version (com_version).
     */
    public const VERSION_MAX_LENGTH = 32;

    /**
     * The kinds of prerelease a version may carry, e.g. 1.2.0-dev.20261106. version_compare() orders
     * them dev < alpha < beta < rc < release. Do not add a kind that starts with "p": version_compare()
     * reads it as "patch level" and ranks it above the release.
     */
    public const PRERELEASE_KINDS = array('dev', 'alpha', 'beta', 'rc');

    /**
     * The internal names of the menu nodes a plugin may name as **menuParent** in its manifest.
     */
    public const MENU_PARENTS = array('modules', 'administration', 'extensions');

    public const ERROR_NO_MANIFEST = 'no_manifest';
    public const ERROR_INVALID_MANIFEST = 'invalid_manifest';
    public const ERROR_BROKEN_MANIFEST = 'broken_manifest';

    /**
     * The namespace prefix of the Admidio core. A plugin must not map it, otherwise it could
     * shadow a core class.
     */
    public const RESERVED_NAMESPACE = 'Admidio\\';

    /**
     * Plugin ID, which is the directory name. Lowercase letters, digits and single hyphens or
     * underscores as separators.
     */
    public readonly string $id;

    /**
     * Absolute path of the plugin directory, without a trailing separator.
     */
    public readonly string $path;

    /**
     * The decoded manifest, so that a plugin may carry metadata this class does not interpret.
     * @var array<string,mixed>
     */
    public readonly array $manifest;

    /**
     * Display name. May be a language string ID such as **PLG_BIRTHDAY_NAME**.
     */
    public readonly string $name;

    /**
     * Description. May be a language string ID.
     */
    public readonly string $description;

    /**
     * Version of the files, as declared in the manifest: **X.Y.Z** for a stable release or
     * **X.Y.Z-(dev|alpha|beta|rc).N** for a prerelease, e.g. **2.0.0-beta.1**.
     * Short numeric versions such as **1** or **1.2** are also accepted.
     */
    public readonly string $version;

    /**
     * Maturity of the version: **dev**, **alpha**, **beta** or **rc** for a prerelease, an empty string for
     * a stable release.
     */
    public readonly string $prerelease;

    /**
     * Bootstrap icon name, e.g. **bi-cake2**.
     */
    public readonly string $icon;

    public readonly string $author;

    public readonly string $homepage;

    /**
     * PSR-4 mappings of the plugin, as namespace prefix => absolute directory. Every directory is
     * verified to be inside the plugin directory.
     * @var array<string,string>
     */
    public readonly array $autoload;

    /**
     * The preferences this plugin owns, as name => definition. A definition holds at least
     * **type** and **default**.
     * @var array<string,array<string,mixed>>
     */
    public readonly array $settings;

    /**
     * Requirements of the plugin: **admidio** and **php** version constraints, **extensions** as a
     * list of PHP extension names, **plugins** as pluginId => version constraint and **modules** as
     * a list of module names that must be switched on.
     * @var array{admidio: string, php: string, extensions: array<int,string>, plugins: array<string,string>, modules: array<int,string>}
     */
    public readonly array $requires;

    /**
     * Where the settings of this plugin appear in the Admidio preferences: **section** names one of
     * the preference tabs and **sequence** places the panel inside it. A section the manifest does
     * not declare is an empty string and a sequence it does not declare is **null**, because what a
     * missing one falls back to is decided by PluginPanel, which knows the tabs.
     * @var array{section: string, sequence: int|null}
     */
    public readonly array $preferences;

    /**
     * Why the plugin cannot be used, or **null** if the manifest is sound. This is an English
     * diagnostic for a developer or the CLI, not a translated user message; the administration
     * translates $errorCode into one instead of showing this text.
     */
    public readonly ?string $error;

    /**
     * Stable code for $error - one of the ERROR_* constants, or **null** to match $error. Lets the
     * administration show a translated message without having to parse the English diagnostic.
     */
    public readonly ?string $errorCode;

    /**
     * @param array<string,mixed> $manifest
     * @param array<string,string> $autoload
     * @param array<string,array<string,mixed>> $settings
     * @param array{admidio: string, php: string, extensions: array<int,string>, plugins: array<string,string>, modules: array<int,string>} $requires
     */
    private function __construct(
        string $id,
        string $path,
        array $manifest,
        array $autoload,
        array $settings,
        array $requires,
        ?string $error,
        ?string $errorCode = null
    ) {
        $this->id = $id;
        $this->path = $path;
        $this->manifest = $manifest;
        $this->name = (string)($manifest['name'] ?? $id);
        $this->description = (string)($manifest['description'] ?? '');
        $this->version = (string)($manifest['version'] ?? '0.0.0');
        $this->prerelease = preg_match('/-(' . implode('|', self::PRERELEASE_KINDS) . ')\.\d+$/D', $this->version, $matches) === 1 ? $matches[1] : '';
        $this->icon = (string)($manifest['icon'] ?? 'bi-puzzle-fill');
        $this->author = (string)($manifest['author'] ?? '');
        $this->homepage = (string)($manifest['url'] ?? '');
        $this->autoload = $autoload;
        $this->settings = $settings;
        $this->requires = $requires;
        $this->preferences = self::readPreferences($manifest);
        $this->error = $error;
        $this->errorCode = $errorCode;
    }

    /**
     * Read the plugin in the given directory. The method only touches the filesystem, it never
     * includes plugin code, and it never throws: a plugin that cannot be used is returned with a
     * populated **error**.
     * @param string $directory Absolute path of the plugin directory.
     * @return self
     */
    public static function read(string $directory): self
    {
        $path = rtrim(str_replace('\\', '/', $directory), '/');
        $id = basename($path);
        $empty = array('admidio' => '', 'php' => '', 'extensions' => array(), 'plugins' => array(), 'modules' => array());

        if (!self::isValidId($id)) {
            return new self($id, $path, array(), array(), array(), $empty,
                'The plugin directory name "' . $id . '" must consist of letters, digits and single '
                . 'hyphens or underscores as separators.', self::ERROR_INVALID_ID);
        }

        $manifestFile = $path . '/' . self::MANIFEST_FILE;
        if (!is_file($manifestFile)) {
            return new self($id, $path, array(), array(), array(), $empty,
                'The manifest ' . self::MANIFEST_FILE . ' is missing.', self::ERROR_NO_MANIFEST);
        }

        $raw = (string)file_get_contents($manifestFile);
        $manifest = json_decode($raw, true);
        if (!is_array($manifest)) {
            return new self($id, $path, array(), array(), array(), $empty,
                'The manifest ' . self::MANIFEST_FILE . ' is not a valid JSON object.', self::ERROR_INVALID_MANIFEST);
        }

        /*
         * The ID is the directory name. A manifest may state it as well - the installer then accepts
         * an archive whose folder is named differently, such as the source archive of a release
         * tag - but a plugin directory that is not named like it would be a second identity.
         */
        if (array_key_exists('id', $manifest) && $manifest['id'] !== $id) {
            return new self($id, $path, array(), array(), array(), $empty,
                'The manifest declares the ID "' . (is_scalar($manifest['id']) ? (string)$manifest['id'] : '')
                . '", but the plugin directory is named "' . $id . '". Rename the directory or correct the ID.',
                self::ERROR_INVALID_ID);
        }

        /*
         * The permitted values of an enum may be a plain list or an object that names each value,
         * and after json_decode() with associative arrays the two are indistinguishable as soon as
         * the names are "0", "1", "2" - which is the most common enum there is. Decoding a second
         * time keeps objects as objects, and it only happens for a manifest that declares values
         * at all, so ordinary discovery still decodes each manifest once.
         */
        $typed = str_contains($raw, '"values"') ? json_decode($raw, false) : null;

        if (!isset($manifest['version']) || !is_string($manifest['version']) || $manifest['version'] === '') {
            return new self($id, $path, $manifest, array(), array(), $empty,
                'The manifest does not declare a version.', self::ERROR_BROKEN_MANIFEST);
        }

        if (strlen($manifest['version']) > self::VERSION_MAX_LENGTH
            || preg_match('/^\d+(?:\.\d+){0,2}(?:-(?:' . implode('|', self::PRERELEASE_KINDS) . ')\.[1-9]\d*)?$/D', $manifest['version']) !== 1) {
            return new self($id, $path, $manifest, array(), array(), $empty,
                'The manifest version must be written X, X.Y or X.Y.Z, optionally followed by -(dev|alpha|beta|rc).N (at most '
                . self::VERSION_MAX_LENGTH . ' characters).',
                self::ERROR_BROKEN_MANIFEST);
        }

        if (isset($manifest['menuParent']) && !in_array($manifest['menuParent'], self::MENU_PARENTS, true)) {
            return new self($id, $path, $manifest, array(), array(), $empty,
                'The manifest declares an unknown menuParent. Use one of: ' . implode(', ', self::MENU_PARENTS) . '.',
                self::ERROR_BROKEN_MANIFEST);
        }

        $error = null;
        $autoload = self::readAutoload($path, $manifest, $error);

        return new self(
            $id, $path, $manifest, $autoload, self::readSettings($manifest, $typed), self::readRequires($manifest),
            $error, $error !== null ? self::ERROR_BROKEN_MANIFEST : null
        );
    }

    /**
     * A plugin ID is the directory name and is used in preference names, URLs and the components
     * table, so it is restricted to a form that is safe everywhere.
     *
     * Upper case letters are allowed, because a plugin of Admidio 5 such as BirthdayList used
     * them. The ID keeps its case in the directory, the URL and the components table; the names
     * derived from it are not case sensitive, see getSettingKey().
     * @param string $id
     * @return bool
     */
    public static function isValidId(string $id): bool
    {
        return (bool)preg_match('/^[a-zA-Z0-9]+(?:[-_][a-zA-Z0-9]+)*$/', $id);
    }

    /**
     * The form of a plugin ID that preference names are built from: lower case, with underscores
     * instead of hyphens. Two IDs with the same key would share their preferences, which is why
     * PluginRegistry refuses to load either of them.
     * @param string $id
     * @return string
     */
    public static function getSettingKey(string $id): string
    {
        return strtolower(str_replace('-', '_', $id));
    }

    /**
     * The same plugin with an error. The properties are read-only, so a problem that is only found
     * by comparing several plugins has to produce a new object.
     * @param string $error English diagnostic.
     * @param string $errorCode One of the ERROR_* constants.
     * @return self
     */
    public function withError(string $error, string $errorCode): self
    {
        return new self(
            $this->id, $this->path, $this->manifest, $this->autoload, $this->settings, $this->requires,
            $error, $errorCode
        );
    }

    /**
     * Whether the plugin can be used at all. An invalid plugin is still listed by the
     * administration, but it is never loaded and cannot be installed.
     * @return bool
     */
    public function isValid(): bool
    {
        return $this->error === null;
    }

    /**
     * Absolute path of the entry file. The file is optional, so use hasEntryFile() before relying
     * on it.
     * @return string
     */
    public function getEntryFile(): string
    {
        return $this->path . '/' . self::ENTRY_FILE;
    }

    /**
     * Whether the plugin has an entry file. A plugin without one only consists of what its manifest
     * and its directories declare, e.g. pages, language files or settings.
     * @return bool
     */
    public function hasEntryFile(): bool
    {
        return is_file($this->getEntryFile());
    }

    /**
     * Absolute path of a conventional subdirectory, or **null** if the plugin does not have it.
     * @param string $directory One of the DIR_* constants.
     * @return string|null
     */
    public function getDirectory(string $directory): ?string
    {
        $path = $this->path . '/' . $directory;

        return is_dir($path) ? $path : null;
    }

    /**
     * The pages of this plugin: the plain PHP file names directly below **modules/**. The directory
     * is not searched recursively, so what a page includes stays private to the plugin.
     * @return array<int,string>
     */
    public function getPages(): array
    {
        $directory = $this->getDirectory(self::DIR_PAGES);
        if ($directory === null) {
            return array();
        }

        $pages = array();
        foreach (scandir($directory) ?: array() as $entry) {
            if (str_ends_with($entry, '.php') && is_file($directory . '/' . $entry)) {
                $pages[] = $entry;
            }
        }
        sort($pages);

        return $pages;
    }

    /**
     * Whether the plugin brings pages of its own.
     * @return bool
     */
    public function hasPages(): bool
    {
        return $this->getPages() !== array();
    }

    /**
     * Whether the plugin has the page **modules/index.php**, the start page its menu entry leads to.
     * @return bool
     */
    public function hasIndexPage(): bool
    {
        return in_array('index.php', $this->getPages(), true);
    }

    /**
     * Whether the plugin should get a menu entry below "Extensions" when it is installed.
     *
     * A plugin with the start page **modules/index.php** gets one, because that is where the entry
     * leads. A plugin whose pages are not destinations - the calendar answers one month of itself
     * for its own buttons - says **"menu": false** in its manifest and is left out of the menu.
     * @return bool
     */
    public function wantsMenuEntry(): bool
    {
        return $this->hasIndexPage() && ($this->manifest['menu'] ?? true) !== false;
    }

    /**
     * Internal name of the menu node below which the menu entry of the plugin is created. A plugin
     * that is a tool for administrators says **"menuParent": "administration"** in its manifest, a
     * plugin that is a module of its own says **"modules"**; the default is **extensions**. Any other
     * value makes the manifest broken (see read()), so it never gets here.
     * @return string
     */
    public function getMenuParent(): string
    {
        $parent = $this->manifest['menuParent'] ?? 'extensions';

        return in_array($parent, self::MENU_PARENTS, true) ? $parent : 'extensions';
    }

    /**
     * URL of a page of this plugin, in whichever form is currently live - see PluginPages.
     *
     * Without a page the URL a menu entry should use is returned: the **index.php** of the plugin,
     * or an empty string if the plugin has no index.php.
     * @param string $page File name of the page, e.g. **list.php**.
     * @return string
     */
    public function getUrl(string $page = ''): string
    {
        if ($page === '') {
            if (!$this->hasIndexPage()) {
                return '';
            }
            $page = 'index.php';
        }

        return PluginPages::getUrl($this, $page);
    }

    /**
     * The current value of every preference the manifest declares, as name => value.
     *
     * A value is cast to the type the manifest gives it, so a plugin reads its settings in the shape
     * it declared them instead of casting at every call site. A preference this organization has no
     * row for answers the declared default, so a plugin can be read before its preferences are
     * seeded - during its own installation, for instance.
     *
     * This asks the database and is therefore not part of reading a plugin; discovery stays a
     * directory scan and a json_decode.
     * @return array<string,mixed>
     * @throws \Admidio\Infrastructure\Exception
     */
    public function getSettingValues(): array
    {
        global $gSettingsManager;

        $values = array();

        foreach ($this->settings as $name => $definition) {
            if (!isset($gSettingsManager) || !$gSettingsManager->has($name)) {
                $values[$name] = $definition['type'] === 'roles'
                    ? self::toRoleIds($definition['default'])
                    : $definition['default'];
                continue;
            }

            $values[$name] = match ($definition['type']) {
                'int', 'integer' => $gSettingsManager->getInt($name),
                'bool', 'boolean' => $gSettingsManager->getBool($name),
                'array' => self::readArraySetting($name),
                'roles' => self::toRoleIds($gSettingsManager->getString($name)),
                default => $gSettingsManager->getString($name)
            };
        }

        return $values;
    }

    /**
     * The role IDs of a setting of the type **roles**.
     *
     * Such a setting is a selection of roles of the organization, stored as their IDs in one
     * comma-separated string and edited as a multi-select in the generated settings form:
     * ```
     * "example_roles": { "type": "roles", "default": [], "label": "PLG_EXAMPLE_ROLES" }
     * ```
     * An empty list means that no role was chosen, which a plugin usually reads as "no restriction".
     * Anything that is not an ID is dropped, so the word **All** that older plugins stored for
     * exactly that reads as the empty list.
     * @param mixed $value The stored string, or a list as the manifest declares the default.
     * @return array<int,int>
     */
    public static function toRoleIds(mixed $value): array
    {
        $roleIds = array();

        foreach (is_array($value) ? $value : explode(',', (string)$value) as $entry) {
            $entry = is_scalar($entry) ? trim((string)$entry) : '';
            if (ctype_digit($entry) && (int)$entry > 0) {
                $roleIds[] = (int)$entry;
            }
        }

        return array_values(array_unique($roleIds));
    }

    /**
     * Read a preference that holds a list.
     *
     * A list is stored as one comma-separated string. A list whose entries need keys of their own -
     * the ranks of the login form - stores them in a second preference **&lt;name&gt;_keys**, and the
     * two are zipped back together here.
     * @param string $name
     * @return array<int|string,string>
     * @throws \Admidio\Infrastructure\Exception
     */
    private static function readArraySetting(string $name): array
    {
        global $gSettingsManager;

        $value = $gSettingsManager->getString($name);
        if ($value === '') {
            return array();
        }

        if ($gSettingsManager->has($name . '_keys')) {
            return array_combine(explode(',', $gSettingsManager->getString($name . '_keys')), explode(',', $value));
        }

        return explode(',', $value);
    }

    /**
     * Render a template of this plugin through the Smarty object of a page.
     *
     * The template is fetched through the page, so the template directories of the theme and its
     * fallback are already in place and a theme can override the template of a plugin by putting a
     * file of the same name into **themes/&lt;theme&gt;/templates/plugins/&lt;plugin ID&gt;/**.
     * @param PagePresenter $page The page the output belongs to. The preferences page is one, so a
     *                            preference panel renders its template exactly like a widget does.
     * @param string $template File name of the template, e.g. **plugin.birthday.tpl**.
     * @param array<string,mixed> $variables Variables the template should receive.
     * @return string
     * @throws \Smarty\Exception
     */
    public function renderTemplate(PagePresenter $page, string $template, array $variables = array()): string
    {
        $smarty = $page->getSmartyTemplate();

        $templates = $this->getDirectory(self::DIR_TEMPLATES);
        if ($templates !== null) {
            $smarty->addTemplateDir($templates);
        }

        foreach ($variables as $name => $value) {
            $smarty->assign($name, $value);
        }

        return $smarty->fetch($template);
    }

    /**
     * URL of a static file below **assets/**. If the file exists, the URL carries its modification
     * time as version, like the stylesheets of the theme, so that browsers load it again after an
     * update of the plugin instead of using their cached copy.
     * @param string $file Relative path below the assets directory, e.g. **css/hello.css**.
     * @return string
     */
    public function getAssetUrl(string $file): string
    {
        $file = ltrim($file, '/');
        $url = ADMIDIO_URL . FOLDER_PLUGINS . '/' . $this->id . '/' . self::DIR_ASSETS . '/' . $file;
        $path = $this->path . '/' . self::DIR_ASSETS . '/' . $file;

        return is_file($path) ? $url . '?v=' . filemtime($path) : $url;
    }

    /**
     * The name of the preference that enables this plugin for an organization.
     * @return string
     */
    public function getEnabledSettingName(): string
    {
        return 'plugin_' . self::getSettingKey($this->id) . '_enabled';
    }

    /**
     * The name of the preference that decides who may see this plugin, with the ACCESS_* values of
     * PluginWidget. It is a convention a plugin follows by declaring the preference; a plugin that
     * declares none is visible to everybody the moment it is enabled.
     * @return string
     */
    public function getAccessSettingName(): string
    {
        return self::getSettingKey($this->id) . '_plugin_enabled';
    }

    /**
     * Check the requirements of the manifest against the running system.
     * @param array<string,string> $installedPlugins Version of every installed and enabled plugin,
     *                                               as pluginId => version, to resolve plugin
     *                                               dependencies.
     * @return array<int,string> One English diagnostic per unsatisfied requirement, empty if the
     *                           plugin can run here.
     */
    public function checkRequirements(array $installedPlugins = array()): array
    {
        $problems = array();

        if ($this->error !== null) {
            $problems[] = $this->error;
        }

        if ($this->requires['admidio'] !== '' && !self::versionMatches(ADMIDIO_VERSION, $this->requires['admidio'])) {
            $problems[] = 'Admidio ' . $this->requires['admidio'] . ' is required, but this is Admidio ' . ADMIDIO_VERSION . '.';
        }

        if ($this->requires['php'] !== '' && !self::versionMatches(PHP_VERSION, $this->requires['php'])) {
            $problems[] = 'PHP ' . $this->requires['php'] . ' is required, but this is PHP ' . PHP_VERSION . '.';
        }

        foreach ($this->requires['extensions'] as $extension) {
            if (!extension_loaded($extension)) {
                $problems[] = 'The PHP extension "' . $extension . '" is not available.';
            }
        }

        foreach ($this->requires['plugins'] as $pluginId => $constraint) {
            if (!isset($installedPlugins[$pluginId])) {
                $problems[] = 'The plugin "' . $pluginId . '" is required, but it is not installed and enabled.';
            } elseif ($constraint !== '' && !self::versionMatches($installedPlugins[$pluginId], $constraint)) {
                $problems[] = 'The plugin "' . $pluginId . '" ' . $constraint . ' is required, but version '
                    . $installedPlugins[$pluginId] . ' is installed.';
            }
        }

        return $problems;
    }

    /**
     * The Admidio modules this plugin needs, that are switched off.
     *
     * Deliberately not part of checkRequirements(): an unmet requirement there makes a plugin broken
     * and uninstallable, and a switched-off module is neither the plugin's fault nor permanent. The
     * plugin is fine, it simply has nothing to show until the module is switched on again - so this
     * is something to tell the administrator, not something to refuse.
     * @return array<int,string> The module names, empty when everything the plugin needs is on.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function getDisabledModules(): array
    {
        global $gSettingsManager;

        if (!isset($gSettingsManager)) {
            return array();
        }

        $disabled = array();

        foreach ($this->requires['modules'] as $module) {
            $preference = self::getModulePreference($module);

            if ($gSettingsManager->has($preference) && $gSettingsManager->getInt($preference) === 0) {
                $disabled[] = $module;
            }
        }

        return $disabled;
    }

    /**
     * The preference that switches a module on and off.
     *
     * A module is named in a manifest the way Admidio names it - the way its component is called, so
     * "documents-files" and not the preference behind it. The preference is usually that name with
     * the hyphens replaced, but two of them were never renamed when their module was, and a manifest
     * author has no way of knowing that. Keeping the exceptions here means the manifest stays
     * readable and nothing has to be guessed at the call site.
     * @param string $module
     * @return string
     */
    private static function getModulePreference(string $module): string
    {
        $exceptions = array(
            'photos' => 'photo_module_enabled',
            'messages' => 'mail_module_enabled'
        );

        return $exceptions[$module] ?? str_replace('-', '_', $module) . '_module_enabled';
    }

    /**
     * Check a version against a constraint. A constraint is a space separated list of terms that
     * all have to match, e.g. **>=5.1 <6.0**. A term is an operator (**>=**, **>**, **<=**, **<**,
     * **=**, **!=**) followed by a version; a term without an operator means **>=**.
     * @param string $version
     * @param string $constraint
     * @return bool
     */
    public static function versionMatches(string $version, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }

        foreach (preg_split('/[\s,]+/', $constraint) as $term) {
            if ($term === '') {
                continue;
            }
            if (preg_match('/^(>=|<=|!=|>|<|=)?\s*(\d[\w.\-]*)$/', $term, $matches) !== 1) {
                // An unreadable constraint must not silently pass.
                return false;
            }
            if (!version_compare($version, $matches[2], $matches[1] === '' || $matches[1] === null ? '>=' : $matches[1])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Read and validate the PSR-4 mappings. A mapping has to stay inside the plugin directory and
     * must not claim the core namespace. The whole plugin is rejected if one mapping is unsafe,
     * because a plugin whose classes cannot be trusted must not be loaded at all.
     * @param string $path
     * @param array<string,mixed> $manifest
     * @param string|null $error Set to the first problem that was found.
     * @return array<string,string>
     */
    private static function readAutoload(string $path, array $manifest, ?string &$error): array
    {
        $declared = $manifest['autoload'] ?? array();
        if (!is_array($declared)) {
            $error = 'The "autoload" entry of the manifest must be an object of namespace prefix to directory.';
            return array();
        }

        $autoload = array();
        foreach ($declared as $prefix => $relativePath) {
            if (!is_string($prefix) || !is_string($relativePath)) {
                $error = 'Every "autoload" entry must map a namespace prefix to a directory.';
                return array();
            }

            $prefix = rtrim($prefix, '\\') . '\\';
            if (preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+$/', $prefix) !== 1) {
                $error = 'The namespace prefix "' . $prefix . '" is not a valid PHP namespace.';
                return array();
            }
            if (str_starts_with($prefix, self::RESERVED_NAMESPACE)) {
                $error = 'The namespace "' . self::RESERVED_NAMESPACE . '" belongs to the Admidio core. Use an own '
                    . 'namespace such as "AdmidioPlugin\\' . str_replace('-', '', ucwords(basename($path), '-')) . '\\".';
                return array();
            }

            $directory = self::resolveInside($path, $relativePath);
            if ($directory === null) {
                $error = 'The "autoload" directory "' . $relativePath . '" is not a directory inside the plugin.';
                return array();
            }

            $autoload[$prefix] = $directory;
        }

        return $autoload;
    }

    /**
     * Resolve a relative path against the plugin directory and verify that it stays inside it.
     * @param string $path
     * @param string $relativePath
     * @return string|null The absolute directory, or **null** if it does not exist or escapes.
     */
    private static function resolveInside(string $path, string $relativePath): ?string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }

        $resolved = realpath($path . '/' . trim(str_replace('\\', '/', $relativePath), '/'));
        if ($resolved === false || !is_dir($resolved)) {
            return null;
        }

        $resolved = rtrim(str_replace('\\', '/', $resolved), '/');
        $root = rtrim(str_replace('\\', '/', (string)realpath($path)), '/');

        return ($resolved === $root || str_starts_with($resolved, $root . '/')) ? $resolved : null;
    }

    /**
     * Read the preference definitions of the manifest.
     * @param array<string,mixed> $manifest
     * @param object|null $typed The same manifest decoded into objects, so that an enum whose
     *                           values are named can be told from one that only lists them. May be
     *                           **null** when the manifest declares no values at all.
     * @return array<string,array<string,mixed>>
     */
    private static function readSettings(array $manifest, ?object $typed = null): array
    {
        $declared = $manifest['settings'] ?? array();
        if (!is_array($declared)) {
            return array();
        }

        $settings = array();
        foreach ($declared as $name => $definition) {
            if (!is_string($name) || !is_array($definition) || !array_key_exists('default', $definition)) {
                continue;
            }

            [$values, $labels] = self::readSettingValues(
                $definition['values'] ?? null,
                $typed?->settings?->{$name}?->values ?? null
            );

            $settings[$name] = array(
                'type' => (string)($definition['type'] ?? 'string'),
                'default' => $definition['default'],
                'values' => $values,
                'valueLabels' => $labels,
                'label' => (string)($definition['label'] ?? ''),
                'description' => (string)($definition['description'] ?? ''),
                'min' => self::readSettingBound($definition['min'] ?? null),
                'max' => self::readSettingBound($definition['max'] ?? null),
                'step' => self::readSettingBound($definition['step'] ?? null)
            );
        }

        return $settings;
    }

    /**
     * The permitted values of one setting, and the name each of them is shown under.
     *
     * The manifest may list the values, which is enough to validate them:
     * **"values": ["ASC", "DESC"]**. It may instead name them, which additionally lets a generated
     * settings form label them: **"values": {"ASC": "PLG_X_ASCENDING", "DESC": "PLG_X_DESCENDING"}**.
     * A name is a language string ID or plain text, exactly like **label**.
     * @param mixed $declared The values as the associative decoding produced them.
     * @param mixed $typed The same values from the object decoding, an object for the named form.
     * @return array{0: array<int,string>, 1: array<string,string>} The permitted values, and the
     *                                                              names, which are empty for the
     *                                                              plain list.
     */
    private static function readSettingValues(mixed $declared, mixed $typed): array
    {
        if (is_object($typed)) {
            $labels = array();
            foreach (get_object_vars($typed) as $value => $label) {
                $labels[(string)$value] = (string)$label;
            }

            // A numeric key comes back from array_keys() as an int, but a permitted value is text.
            return array(array_map(strval(...), array_keys($labels)), $labels);
        }

        if (!is_array($declared)) {
            return array(array(), array());
        }

        return array(array_map(static fn(mixed $value): string => (string)$value, array_values($declared)), array());
    }

    /**
     * One numeric bound of a setting - **min**, **max** or **step**.
     *
     * A bound only restricts what a generated form offers; the value itself is validated as its
     * declared type either way. A bound the manifest states as text is accepted, because JSON
     * written by hand quotes numbers more often than not.
     * @param mixed $declared The bound as the manifest declares it.
     * @return int|float|null **null** when the manifest declares none or declares something that is
     *                        not a number.
     */
    private static function readSettingBound(mixed $declared): int|float|null
    {
        if (is_int($declared) || is_float($declared)) {
            return $declared;
        }

        if (is_string($declared) && is_numeric($declared)) {
            return str_contains($declared, '.') ? (float)$declared : (int)$declared;
        }

        return null;
    }

    /**
     * Read where the plugin wants its settings shown.
     *
     * Only the shape is checked here. Whether the named section exists is PluginPanel's decision,
     * because the sections are the tabs of the preferences page and a manifest that names one that
     * is gone must land in the general tab rather than make the plugin unreadable.
     * @param array<string,mixed> $manifest
     * @return array{section: string, sequence: int|null}
     */
    private static function readPreferences(array $manifest): array
    {
        $declared = is_array($manifest['preferences'] ?? null) ? $manifest['preferences'] : array();

        return array(
            'section' => is_string($declared['section'] ?? null) ? $declared['section'] : '',
            'sequence' => is_numeric($declared['sequence'] ?? null) ? (int)$declared['sequence'] : null
        );
    }

    /**
     * Read the requirements of the manifest and normalize them.
     * @param array<string,mixed> $manifest
     * @return array{admidio: string, php: string, extensions: array<int,string>, plugins: array<string,string>, modules: array<int,string>}
     */
    private static function readRequires(array $manifest): array
    {
        $declared = is_array($manifest['requires'] ?? null) ? $manifest['requires'] : array();

        $extensions = array();
        foreach ((array)($declared['extensions'] ?? array()) as $extension) {
            if (is_string($extension) && $extension !== '') {
                $extensions[] = $extension;
            }
        }

        $modules = array();
        foreach ((array)($declared['modules'] ?? array()) as $module) {
            if (is_string($module) && $module !== '') {
                $modules[] = $module;
            }
        }

        $plugins = array();
        foreach ((array)($declared['plugins'] ?? array()) as $pluginId => $constraint) {
            if (is_string($pluginId) && self::isValidId($pluginId)) {
                $plugins[$pluginId] = is_string($constraint) ? $constraint : '';
            }
        }

        return array(
            'admidio' => is_string($declared['admidio'] ?? null) ? $declared['admidio'] : '',
            'php' => is_string($declared['php'] ?? null) ? $declared['php'] : '',
            'extensions' => $extensions,
            'plugins' => $plugins,
            'modules' => $modules
        );
    }
}
