<?php

use Admidio\Application\Navigation;
use Admidio\Changelog\Service\ChangelogService;
use Admidio\Components\Entity\Component;
use Admidio\Events\Service\EventChangelog;
use Admidio\Events\Service\EventReminderService;
use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\ChangeNotification;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\InstallationStatistics;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Plugins\PluginLoader;
use Admidio\Infrastructure\Plugins\PluginPages;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Menu\ValueObject\Menu;
use Admidio\Organizations\Entity\Organization;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\ProfileFields\ValueObjects\ProfileFields;
use Admidio\Roles\Service\MembershipPeriodService;
use Admidio\Session\Entity\Session;
use Admidio\SSO\Service\SSOHooks;
use Admidio\UI\Component\Message;
use Admidio\Users\Entity\User;

/**
 ***********************************************************************************************
 * Basic script for all other Admidio scripts with all the necessary data und
 * variables to run a script in the Admidio environment
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */
if (basename($_SERVER['SCRIPT_FILENAME']) === 'common.php') {
    exit('This page may not be called directly!');
}

$rootPath = dirname(__DIR__);

/**
 * Handle an initialization failure for an active calendar feed request.
 * @param Throwable|null $exception Failure that interrupted initialization.
 * @return bool True if the request was handled as a calendar feed.
 */
$handleCalendarFeedFailure = static function (?Throwable $exception = null): bool {
    if (empty($GLOBALS['gCalendarFeedRequest'])
        || !isset($GLOBALS['gCalendarFeedErrorHandler'])
        || !is_callable($GLOBALS['gCalendarFeedErrorHandler'])
    ) {
        return false;
    }

    $GLOBALS['gCalendarFeedErrorHandler']($exception);
    return true;
};

// if a config file doesn't exist, then show installation dialog
if (!is_file($rootPath . '/adm_my_files/config.php')) {
    if ($handleCalendarFeedFailure()) {
        exit();
    }
    header('Location: install/index.php');
    exit();
}

// load config and init bootstrapping
require_once($rootPath . '/adm_my_files/config.php');
require_once($rootPath . '/system/bootstrap/bootstrap.php');

// global parameters
$gValidLogin = false;
if(!isset($g_organization)) {
    $g_organization = '';
}

try {
    $gDb = Database::createDatabaseInstance();
} catch (Exception $e) {
    if ($handleCalendarFeedFailure($e)) {
        exit();
    }
    echo $e->getMessage();
    exit();
}

// check for empty db and redirect to installation wizard
try {
    if (empty($gDb->getTableColumns(TBL_SESSIONS))) {
        // Postgres does not throw an error, but returns an empty array if the session table does not yet exist.
        if ($handleCalendarFeedFailure()) {
            exit();
        }
        header('Location: ' . ADMIDIO_URL . FOLDER_INSTALLATION . '/index.php');
        exit();
    }
} catch (Throwable $t) {
    if ($handleCalendarFeedFailure($t)) {
        exit();
    }
    header('Location: ' . ADMIDIO_URL . FOLDER_INSTALLATION . '/index.php');
    exit();
}

// check HTML string for invalid tags and scripts
$gHtmlPurifierConfig = HTMLPurifier_Config::createDefault();
$gHtmlPurifierConfig->set('HTML.Doctype', 'HTML 4.01 Transitional');
$gHtmlPurifierConfig->set('Attr.AllowedFrameTargets', array('_blank', '_top', '_self', '_parent'));
$gHtmlPurifierConfig->set('Cache.SerializerPath', ADMIDIO_PATH . FOLDER_DATA . '/templates');

$gHtmlPurifierFilter = new HTMLPurifier($gHtmlPurifierConfig);

/*********************************************************************************
 Create and validate sessions, check auto login, read session variables
/********************************************************************************/

// The single sign-on module takes part in the session, login, logout and membership events
// through hooks, which have to be in place before the session starts
SSOHooks::register();

// The events module hides the participation comments of private events in the change history
EventChangelog::register();

// start PHP session
try {
    Session::start(COOKIE_PREFIX);
} catch (RuntimeException $exception) {
    // TODO
}

if (array_key_exists('gCurrentSession', $_SESSION)) {
    // read a session object from PHP session, after update of Admidio it could be an incomplete class
    /**
     * @var Session $gCurrentSession The global session object that will store the other global objects and
     *                               validates the session against the stored session in the database
     */
    $gCurrentSession = $_SESSION['gCurrentSession'];
    if ($gCurrentSession instanceof __PHP_Incomplete_Class) {
        unset($_SESSION['gCurrentSession']);
    } else {
        $gCurrentSession->refresh();
        if ($gCurrentSession->wasRestoredByAutoLogin()) {
            // The token supplies the user and organization for the restored session.
            $gCurrentSession->initializeObjects();
        }
    }
}

// Session handling
if (array_key_exists('gCurrentSession', $_SESSION)
    && $_SESSION['gCurrentSession']->hasObject('gCurrentOrganization')
    && $_SESSION['gCurrentSession']->getValue('ses_reload') === false) {
    // read a system component
    /**
     * @var Component $gSystemComponent
     */
    $gSystemComponent =& $gCurrentSession->getObject('gSystemComponent');
    // read language data from session and assign them to the language object
    /**
     * @var Language $gL10n
     */
    $gL10n =& $gCurrentSession->getObject('gL10n');
    // read organization data from a session object
    /**
     * @var Organization $gCurrentOrganization
     */
    $gCurrentOrganization =& $gCurrentSession->getObject('gCurrentOrganization');
    $gSettingsManager =& $gCurrentOrganization->getSettingsManager();
    /**
     * @var int $gCurrentOrgId The ID of the current organization.
     */
    $gCurrentOrgId = $gCurrentOrganization->getValue('org_id');
} else {
    if (array_key_exists('gCurrentSession', $_SESSION)) {
        $gCurrentSession->initializeObjects();
    } else {
        // create a new session object and store it in PHP session
        $gCurrentSession = new Session($gDb, COOKIE_PREFIX);
        $_SESSION['gCurrentSession'] = $gCurrentSession;
    }

    // create a system component
    $gSystemComponent = new Component($gDb);
    $gSystemComponent->readDataByColumns(array('com_type' => 'SYSTEM', 'com_name_intern' => 'CORE'));
    $gCurrentSession->addObject('gSystemComponent', $gSystemComponent);

    // create an object of the organization of config file with their preferences
    if ($gCurrentSession->getOrganizationId() > 0) {
        $gCurrentOrganization = new Organization($gDb, $gCurrentSession->getOrganizationId());
    } else {
        $gCurrentOrganization = Organization::createDefaultOrganizationObject($gDb, $g_organization);
    }

    /**
     * @var int $gCurrentOrgId The ID of the current organization.
     */
    $gCurrentOrgId = $gCurrentOrganization->getValue('org_id');

    if ($gCurrentOrgId === 0) {
        $gLogger->error('Organization could not be found!', array('$g_organization' => $g_organization));

        if ($handleCalendarFeedFailure()) {
            exit();
        }
        // organization not found
        exit('<div style="color: #cc0000;">Error: The organization of the config.php could not be found in the database!</div>');
    }
    // add the organization to the session
    $gSettingsManager =& $gCurrentOrganization->getSettingsManager();
    $gCurrentSession->addObject('gCurrentOrganization', $gCurrentOrganization);
    $gCurrentSession->setValue('ses_org_id', $gCurrentOrgId);

    // create a language data object and assign it to the language object
    $gL10n = new Language($gSettingsManager->getString('system_language'), true);
    $gCurrentSession->addObject('gL10n', $gL10n);

    // delete old entries in session table
    $gCurrentSession->tableCleanup($gSettingsManager->getInt('logout_minutes'));

    // delete the entries of the change history that are older than the configured retention period
    ChangelogService::purgeOldEntriesIfDue();
}

// Check if reduced layout should be shown
if (array_key_exists('iframe', $_GET)) {
    $gLayoutReduced = (bool) $_GET['iframe'];
    $_SESSION['gLayoutReduced'] = $_GET['iframe'];
} elseif (array_key_exists('gLayoutReduced', $_SESSION)) {
    $gLayoutReduced = $_SESSION['gLayoutReduced'];
} else {
    $gLayoutReduced = false;
}

$sesUsrId = (int) $gCurrentSession->getValue('ses_usr_id');

// Create a notification object to store and send change notifications to profile fields
$gChangeNotification = new ChangeNotification();

// now if auto login is done, read global user data
if ($gCurrentSession->hasObject('gCurrentUser')) {
    /**
     * @var ProfileFields $gProfileFields
     */
    $gProfileFields =& $gCurrentSession->getObject('gProfileFields');
    /**
     * @var User $gCurrentUser The current user object of the registered user. For visitors, there will be no data loaded.
     */
    $gCurrentUser  =& $gCurrentSession->getObject('gCurrentUser');
    if ($gCurrentUser->getValue('usr_id') === $sesUsrId && $sesUsrId > 0
        && ($_SESSION['gCurrentUserDate'] ?? '') !== DATE_NOW) {
        // Reload the user and all derived permissions at the membership date boundary.
        $gCurrentUser->readDataById($sesUsrId);
    }
} else {
    // create an object with current user field structure und user object
    $gProfileFields = new ProfileFields($gDb, $gCurrentOrgId);
    $gCurrentUser   = new User($gDb, $gProfileFields, $sesUsrId);
    // save all data in session
    $gCurrentSession->addObject('gProfileFields', $gProfileFields);
    $gCurrentSession->addObject('gCurrentUser', $gCurrentUser);
}
$_SESSION['gCurrentUserDate'] = DATE_NOW;

// create a global menu object that reads the menu structure only once
if ($gCurrentSession->hasObject('gMenu')) {
    /**
     * @var Menu $gMenu
     */
    $gMenu =& $gCurrentSession->getObject('gMenu');
} else {
    // read a menu from database
    $gMenu = new Menu();
    $gCurrentSession->addObject('gMenu', $gMenu);
}

// Validate the login before modules can use the user or cached permissions.
if ($sesUsrId > 0) {
    if ($gCurrentSession->isValidLogin($gCurrentUser->getValue('usr_id'))
        && $gCurrentUser->isMemberOfOrganization(requireActiveAccount: true)) {
        $gValidLogin = true;
    } else {
        $gCurrentSession->revokeLogin();
    }
} elseif ($gCurrentUser->getValue('usr_id') > 0) {
    $gCurrentUser->clear();
}

$gCurrentUserId = $gCurrentUser->getValue('usr_id');
$gCurrentUserUUID = $gCurrentUser->getValue('usr_uuid');

if ($gValidLogin) {
    $gCurrentSession->completeAutoLogin();
    if ($gCurrentSession->wasRestoredByAutoLogin()) {
        $gCurrentUser->updateLoginData();
    }
}

// update session recordset (i.a. refresh timestamp)
$gCurrentSession->setValue('ses_reload', 0);
if ($gCurrentSession->isNewRecord() && !$gDb->tableExists(TBL_LOG_CHANGES)) {
    //temporary disable logging cause log table doesn't exist yet
    $gCurrentSession->setLoggingEnabled(false);
    $gCurrentSession->save();
    $gCurrentSession->setLoggingEnabled(true);
} else {
    $gCurrentSession->save();
}

// create the necessary objects and parameters

// set default theme if no theme or old theme was set
if (!$gSettingsManager->has('theme') || $gSettingsManager->get('theme') == 'modern') {
    $gSettingsManager->set('theme', 'simple');
}

define('THEME_PATH', ADMIDIO_PATH . FOLDER_THEMES . '/' . $gSettingsManager->getString('theme'));
define('THEME_URL', ADMIDIO_URL  . FOLDER_THEMES . '/' . $gSettingsManager->getString('theme'));


if ($gSettingsManager->has('theme_fallback') && !empty($gSettingsManager->getString('theme_fallback'))) {
    define('THEME_FALLBACK_PATH', ADMIDIO_PATH . FOLDER_THEMES . '/' . $gSettingsManager->getString('theme_fallback'));
    define('THEME_FALLBACK_URL', ADMIDIO_URL  . FOLDER_THEMES . '/' . $gSettingsManager->getString('theme_fallback'));
}

// Create a message object which can be called if a message should be shown
$gMessage = new Message();

// Create an object for navigation between the scripts and modules
// Every URL will be stored in a stack and can be called if user want's to navigate back
if ($gCurrentSession->hasObject('gNavigation')) {
    /**
     * @var Navigation $gNavigation
     */
    $gNavigation =& $gCurrentSession->getObject('gNavigation');
} else {
    $gNavigation = new Navigation();
    $gCurrentSession->addObject('gNavigation', $gNavigation);
}

try {
    // check a version of database against a version of file system and show notice if not equal
    $gSystemComponent->checkDatabaseVersion();
} catch (Throwable $e) {
    if ($handleCalendarFeedFailure($e)) {
        exit();
    }
    $gSettingsManager->disableExceptions();
    $gMessage->hideThemeBody();
    $gMessage->setForwardUrl(ADMIDIO_URL . FOLDER_INSTALLATION . '/update.php');
    $gMessage->show($e->getMessage(), 'Admidio - '.$gL10n->get('INS_UPDATE'));
}

// set default homepage
if ($gValidLogin) {
    $gHomepage = ADMIDIO_URL . '/' . $gSettingsManager->getString('homepage_login');
} else {
    $gHomepage = ADMIDIO_URL . '/' . $gSettingsManager->getString('homepage_logout');
}

// look for a new release of Admidio, at most twice a day and only in requests of administrators
(new PreferencesService())->checkForUpdateIfDue();

// the plugins of this organization extend the fully initialized request, and only then
try {
    PluginLoader::loadEnabled();
} catch (Exception $exception) {
    // The only refusal loadEnabled() passes on is that of a script of a plugin that was requested
    // directly and may not run. It is answered like the same page requested through its stub.
    PluginPages::refuse((string)PluginRegistry::getScriptPluginId(), $exception);
}

// once per day: report the memberships whose start or end date was reached. It runs after the
// response was sent, and after the plugins are loaded so that their listeners are called. The CLI
// has the maintenance job "memberships" for it.
if (PHP_SAPI !== 'cli' && MembershipPeriodService::mayBeDue()) {
    Hooks::addAction('request_finished', static function () use ($gDb): void {
        MembershipPeriodService::runIfDueSilently($gDb);
    }, Hooks::DEFAULT_PRIORITY, 0, 'membership-period');
}

// Monthly installation statistics also run through maintenance:run. Without cron, check after
// the response; the installation-wide lock and due date prevent duplicate sends.
if (PHP_SAPI !== 'cli') {
    Hooks::addAction('request_finished', static function () use ($gDb): void {
        InstallationStatistics::sendIfDue($gDb);
    }, Hooks::DEFAULT_PRIORITY, 0, 'installation-statistics');
}

// Send due event reminders after the response has been sent. On the command line the maintenance
// job "event-reminders" handles this, so the listener is only registered for web requests and only
// when today has not been processed yet.
if (PHP_SAPI !== 'cli' && EventReminderService::mayBeDue()) {
    Hooks::addAction('request_finished', static function () use ($gDb): void {
        EventReminderService::runIfDueSilently($gDb);
    }, Hooks::DEFAULT_PRIORITY, 0, 'event-reminders');
}
