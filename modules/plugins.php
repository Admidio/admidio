<?php
/**
 ***********************************************************************************************
 * Administration of the plugins of this Admidio installation
 *
 * @copyright The Admidio Team
 * @see http://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 *
 *  Parameters:
 *
 *  mode     : list          - (default) Show the list of all plugins with their state
 *             list_refresh  - The list content alone, for the state toggle of a plugin without a
 *                             menu entry to re-fetch after it enabled or disabled it via AJAX
 *             add           - Show the plugin directory: the plugins published for Admidio
 *             upload_form   - Show the form that installs a plugin from a ZIP file
 *             upload        - Install the plugin of that ZIP file
 *             settings      - Show the settings of a plugin as the content of a dialog
 *             settings_save - Save the settings a plugin was given in that dialog
 *             store_install - Download and install a plugin from the plugin directory
 *             store_refresh - Refresh the plugin directory
 *             upload_check  - Inspect an uploaded archive for prerelease confirmation without installing it
 *             enable        - Enable a plugin for the current organization. A plugin with a menu
 *                             entry of its own (Plugin::wantsMenuEntry()) answers with a redirect
 *                             back to the list instead of JSON, because PluginsPresenter renders
 *                             its toggle as a real form submit, not the AJAX call every other
 *                             plugin's toggle uses - the menu can only change on a real navigation.
 *             disable       - Disable a plugin for the current organization. See 'enable'.
 *             update        - Run the update scripts of a plugin
 *             remove        - Remove a plugin from the installation, with its data and its files
 *             retry         - Load a plugin again that is kept out after a crash, and return to
 *                             the page the administrator came from
 *  plugin   : ID of the plugin, which is the name of its directory below plugins/
 *  skip_uninstall_script : remove - remove the plugin without its db_scripts/uninstall.php, after
 *                          the administrator was told that the script failed
 ***********************************************************************************************
 */

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\PluginCrashGuard;
use Admidio\Infrastructure\Plugins\PluginInstaller;
use Admidio\Infrastructure\Plugins\PluginLoader;
use Admidio\Infrastructure\Plugins\PluginPackage;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Plugins\PluginStore;
use Admidio\Infrastructure\Plugins\PluginUninstallScriptException;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\UI\Presenter\PluginsPresenter;

try {
    require_once(__DIR__ . '/../system/common.php');

    // Initialize and check the parameters
    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string', array('defaultValue' => 'list',
        'validValues' => array('list', 'list_refresh', 'add', 'upload_form', 'settings', 'settings_save', 'upload', 'upload_check', 'store_install', 'store_refresh', 'enable', 'disable', 'update', 'remove', 'retry')));
    // Page loads and HTML fragments use the regular error page, as does the retry form.
    $isAjax = !in_array($getMode, array('list', 'list_refresh', 'add', 'upload_form', 'settings', 'retry'), true);

    // check rights to use this module
    if (!$gCurrentUser->isAdministrator()) {
        throw new Exception('SYS_NO_RIGHTS');
    }

    /*
     * Most modes work on one plugin, addressed by its ID. The list does not, and neither do the
     * modes that add a plugin: the directory offers every plugin there is, and the upload learns
     * which plugin it holds by reading the archive.
     */
    $getPluginId = '';
    $plugin = null;
    if (!in_array($getMode, array('list', 'list_refresh', 'add', 'upload_form', 'upload', 'upload_check', 'store_refresh'), true)) {
        $getPluginId = admFuncVariableIsValid($_GET, 'plugin', 'string', array('requireValue' => true));
        $plugin = PluginRegistry::get($getPluginId);
    }

    /*
     * The toggle of a plugin with its own menu entry is a real form submit, not an AJAX call (see
     * 'enable'), so a failure has to be the normal HTML error page - JSON would reach the browser
     * as the whole document and be shown as text.
     */
    if ($isAjax && in_array($getMode, array('enable', 'disable'), true) && $plugin !== null && $plugin->wantsMenuEntry()) {
        $isAjax = false;
    }

    if (!in_array($getMode, array('list', 'list_refresh', 'settings', 'settings_save'), true)) {
        PluginInstaller::requireInstallationManagement();
    }

    switch ($getMode) {
        case 'list':
            // create an HTML page object
            $page = new PluginsPresenter();
            $page->createList();
            $gNavigation->addStartUrl(CURRENT_URL, $page->getHeadline(), 'bi-puzzle-fill');
            $page->show();
            break;

        case 'list_refresh':
            // The state toggle re-fetches just this after enabling or disabling a plugin.
            echo (new PluginsPresenter())->createListContent();
            break;

        case 'add':
            // the plugin directory
            $page = new PluginsPresenter();
            $page->createAddPage();
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'upload_form':
            $page = new PluginsPresenter();
            $page->createUploadPage();
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'upload':
        case 'upload_check':
            // PHP discards both input arrays, including the form token, when the POST is too large.
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === array() && $_FILES === array()) {
                $postMaxSize = ini_parse_quantity((string) ini_get('post_max_size'));
                if ($postMaxSize > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $postMaxSize) {
                    $postMaxSizeMb = $postMaxSize / (1024 * 1024);
                    throw new Exception('SYS_REQUEST_TOO_LARGE', array((string) $postMaxSizeMb));
                }
            }

            $csrfToken = $_POST['adm_csrf_token'] ?? null;
            if (!is_string($csrfToken) || $csrfToken === '') {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            $uploadForm = $gCurrentSession->getFormObject($csrfToken);

            // Report size errors before the required file field is checked for a temporary file.
            $uploadError = $_FILES['userfile']['error'][0] ?? UPLOAD_ERR_NO_FILE;
            if (in_array($uploadError, array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) {
                $maxUploadSizeMb = ini_parse_quantity((string) ini_get('upload_max_filesize')) / (1024 * 1024);
                throw new Exception('SYS_FILE_TO_LARGE_SERVER', array((string) $maxUploadSizeMb));
            }

            $formValues = $uploadForm->validate($_POST);

            $uploadedFile = $_FILES['userfile']['tmp_name'][0] ?? '';
            if ($uploadedFile === '') {
                throw new Exception('SYS_FIELD_EMPTY', array('SYS_FILE'));
            }
            if (!is_uploaded_file($uploadedFile)) {
                throw new Exception('SYS_FILE_NOT_EXIST');
            }

            if ($getMode === 'upload_check') {
                $package = PluginPackage::describe($uploadedFile);
                echo json_encode(array('status' => $package->prerelease !== '' ? 'prerelease' : 'success'));
                break;
            }

            $installedId = PluginPackage::install($uploadedFile, !empty($formValues['plugin_replace']));

            // An error is shown in the form, and the administrator stays on its page.
            $response = PluginsPresenter::enableAddedPlugin($installedId);
            if ($response['status'] === 'success') {
                $gNavigation->deleteLastUrl();
            }

            echo json_encode(array_merge(
                $response,
                array('url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php'))
            ));
            break;

        case 'store_install':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $legacy = (bool)(PluginStore::getEntry($getPluginId)['legacy'] ?? false);
            $installedId = PluginStore::install($getPluginId);

            // A plugin from before the plugin system was in use, so its new version is installed at
            // once: that carries its data and settings over and leaves it enabled where it was.
            $legacyPlugin = $legacy ? PluginRegistry::get($installedId) : null;
            if ($legacyPlugin !== null) {
                if (!PluginRegistry::isInstalled($installedId)) {
                    PluginInstaller::install($legacyPlugin, takeOver: true);

                    // install() records a failing entry file instead of throwing it, see PluginInstaller::enable()
                    if (!PluginLoader::isLoaded($installedId)) {
                        echo json_encode(array(
                            'status' => 'error',
                            'message' => $gL10n->get('SYS_PLUGIN_NOT_LOADED', array(
                                SecurityUtils::encodeHTML(PluginLoader::getFailures()[$installedId] ?? '')
                            ))
                        ));
                        break;
                    }
                }

                echo json_encode(array(
                    'status' => 'success',
                    'message' => $gL10n->get('SYS_PLUGIN_UPDATED_TO', array($legacyPlugin->version))
                ));
                break;
            }

            echo json_encode(PluginsPresenter::enableAddedPlugin($installedId));
            break;

        case 'store_refresh':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            PluginStore::refresh();
            $storeError = PluginStore::getError();
            if ($storeError !== null) {
                // The diagnostic is English, like the one a broken plugin produces.
                throw new Exception($storeError);
            }

            echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_PLUGIN_STORE_REFRESHED')));
            break;

        case 'settings':
            if ($plugin === null) {
                throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($getPluginId));
            }
            PluginRegistry::requireEnabled($getPluginId);

            echo (new PluginsPresenter())->createSettings($plugin);
            break;

        case 'settings_save':
            if ($plugin === null) {
                throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($getPluginId));
            }
            PluginRegistry::requireEnabled($getPluginId);

            // The form was built by the preferences page, so the preferences service validates and
            // stores it; only the answer differs, because the administrator stays in the plugin list.
            (new PreferencesService())->save(PluginPanel::normalizeId($getPluginId), $_POST);

            echo json_encode(array(
                'status' => 'success',
                'message' => $gL10n->get('SYS_SAVE_DATA'),
                'url' => ADMIDIO_URL . FOLDER_MODULES . '/plugins.php'
            ));
            break;

        case 'enable':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            if ($plugin === null) {
                throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($getPluginId));
            }
            PluginInstaller::enable($plugin);

            if ($plugin->wantsMenuEntry()) {
                // A plugin with its own pages may add, remove or change its menu entry, which
                // nothing outside this page would otherwise learn about. PluginsPresenter renders
                // this plugin's toggle as a real form submit rather than the AJAX call every other
                // plugin's toggle uses, so this is a genuine Post/Redirect/Get: the browser
                // navigates here natively, with no JavaScript reload logic involved at all.
                admRedirect(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php');
            }

            echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_PLUGIN_ENABLED')));
            break;

        case 'disable':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            if ($plugin === null) {
                throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($getPluginId));
            }
            PluginInstaller::disable($plugin);

            if ($plugin->wantsMenuEntry()) {
                // See 'enable': a real Post/Redirect/Get, not an AJAX response.
                admRedirect(ADMIDIO_URL . FOLDER_MODULES . '/plugins.php');
            }

            echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_PLUGIN_DISABLED')));
            break;

        case 'update':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            if ($plugin === null) {
                throw new Exception('SYS_PLUGIN_NOT_INSTALLED', array($getPluginId));
            }

            $plugin = PluginInstaller::updateWithNewerFiles($plugin);
            echo json_encode(array(
                'status' => 'success',
                'message' => $gL10n->get('SYS_PLUGIN_UPDATED_TO', array($plugin->version))
            ));
            break;

        case 'remove':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            if ($plugin === null && !PluginRegistry::isInstalled($getPluginId)) {
                throw new Exception('SYS_PLUGIN_NOT_FOUND', array($getPluginId));
            }

            $getSkipUninstallScript = admFuncVariableIsValid($_GET, 'skip_uninstall_script', 'bool', array('defaultValue' => false));

            /*
             * The ID keeps the cleanup of an orphan working: its files are gone, so there is no
             * plugin left to pass, but its component row and its enabled flag are still there.
             */
            try {
                $filesDeleted = PluginInstaller::remove($plugin ?? $getPluginId, $getSkipUninstallScript);
            } catch (PluginUninstallScriptException $exception) {
                // Nothing was removed. The browser asks whether to remove the plugin without the script.
                echo json_encode(array(
                    'status' => 'uninstall_script_failed',
                    'message' => $gL10n->get('SYS_PLUGIN_UNINSTALL_SCRIPT_FAILED', array(
                        SecurityUtils::encodeHTML($plugin?->name ?? $getPluginId),
                        SecurityUtils::encodeHTML($exception->getReason())
                    ))
                ));
                break;
            }
            echo json_encode(array(
                'status' => 'success',
                'message' => $gL10n->get($filesDeleted ? 'SYS_PLUGIN_REMOVED' : 'SYS_PLUGIN_REMOVED_FILES_KEPT')
            ));
            break;

        case 'retry':
            // The notice that offers this is a plain form post, so the answer is a page, not JSON.
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            // The plugins of this request were loaded before the entry is removed, so this request
            // cannot crash on it; the page it returns to is the one that tries the plugin again.
            PluginCrashGuard::remove($getPluginId);

            try {
                $returnUrl = $gNavigation->getUrl();
            } catch (Exception) {
                $returnUrl = ADMIDIO_URL . FOLDER_MODULES . '/plugins.php';
            }
            admRedirect($returnUrl);
            break;
    }
} catch (Throwable $e) {
    handleException($e, $isAjax ?? false);
}
