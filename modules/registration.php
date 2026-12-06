<?php
/**
 ***********************************************************************************************
 * Show registration dialog or the list with new registrations
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 *
 * Parameters:
 *
 * id        : Validation id to confirm the registration by the user.
 * user_uuid : UUID of the user who wants to confirm his registration.
 * user_uuid_assigned : UUID of the user to whom the new login should be assigned
 * mode      : show_list     - Show a list with all open registrations that should be approved.
 *             show_similar  - Show users with similar names with the option to assign the registration to them.
 *             assign_member - Assign registration to a user who is already a member of the organization
 *             assign_user   - Assign registration to a user who is NOT yet a member of the organization
 *             delete_user   - Delete user account
 *             create_user   - Create new user and assign roles automatically without dialog
 *             send_login    - Send new login data to an existing account
 *             resolve_registration - Close the pending registration after assigning roles to an existing account
 ***********************************************************************************************
 */
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Service\RegistrationService;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\ContactsPresenter;
use Admidio\UI\Presenter\RegistrationPresenter;
use Admidio\Users\Entity\UserRegistration;

$deleteRequest = ($_GET['mode'] ?? null) === 'delete_user';

try {
    require_once(__DIR__ . '/../system/common.php');

    // check if module is active
    if (!$gSettingsManager->getBool('registration_module_enabled')) {
        throw new Exception('SYS_MODULE_DISABLED');
    }

    // Initialize and check the parameters
    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string', array('validValues' => array('show_list', 'show_similar', 'assign_member', 'assign_user', 'delete_user', 'create_user', 'send_login', 'resolve_registration')));
    $deleteRequest = $getMode === 'delete_user';
    $getUserUUID = admFuncVariableIsValid($_GET, 'user_uuid', 'uuid');
    $getUserUUIDAssigned = admFuncVariableIsValid($_GET, 'user_uuid_assigned', 'uuid');
    $getRegistrationId = admFuncVariableIsValid($_GET, 'id', 'string');

    if ($getRegistrationId === '' || $deleteRequest) {
        if (!$gValidLogin) {
            if ($deleteRequest) {
                throw new Exception('SYS_NO_RIGHTS');
            }
            // if there is no login then show a profile form where the user can register himself
            admRedirect(ADMIDIO_URL . FOLDER_MODULES . '/profile/profile_new.php');
            // => EXIT
        } elseif (!$gCurrentUser->isAdministratorRegistration()) {
            // Only Users with the right "approve users" can work with registrations, otherwise exit.
            throw new Exception('SYS_NO_RIGHTS');
        }
    } else {
        // user has clicked the link in his registration email, and now we must check if it's a valid request
        // and then confirm his registration
        $registrationService = new RegistrationService($gDb, $getUserUUID);
        $message = $registrationService->confirmRegistration($getRegistrationId);

        $gMessage->setForwardUrl($message['forwardUrl']);
        $gMessage->show($message['message']);
        // => EXIT
    }

    if ($getUserUUID === '' && ($getMode === '' || $getMode === 'show_list')) {
        // show list with all registrations that should be approved
        $page = new RegistrationPresenter();
        $page->setContentFullWidth();
        $page->createRegistrationList();
        $gNavigation->addStartUrl(CURRENT_URL, $page->getHeadline(), 'bi-card-checklist');
        $page->show();
        exit();
    }

    if (in_array($getMode, array('assign_member', 'assign_user', 'delete_user', 'create_user', 'send_login', 'resolve_registration'), true)) {
        SecurityUtils::validateCsrfToken($_POST['adm_csrf_token'] ?? '');
    }

    if ($getUserUUID === '') {
        throw new Exception('SYS_INVALID_PAGE_VIEW');
    }

    $registrationService = new RegistrationService($gDb, $getUserUUID);
    if ($deleteRequest) {
        $registrationService->closeRegistration();
        echo json_encode(array('status' => 'success'));
        exit();
    }

    if ($getMode === 'send_login' || $getMode === 'resolve_registration') {
        if ($getUserUUIDAssigned === '') {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
        $registrationService->closeRegistration($getUserUUIDAssigned, $getMode === 'send_login');

        if ($getMode === 'resolve_registration') {
            $gMessage->setForwardUrl(ADMIDIO_URL . FOLDER_MODULES . '/registration.php');
            $gMessage->show($gL10n->get('SYS_ASSIGN_REGISTRATION_SUCCESSFUL'));
        }
        admRedirect(ADMIDIO_URL . FOLDER_MODULES . '/registration.php');
    }

    if ($getMode === 'show_similar' || $getMode === 'create_user') {
        $registrationUser = new UserRegistration($gDb, $gProfileFields);
        if (!$registrationUser->readDataByUuid($getUserUUID) || !$registrationUser->isPendingRegistration()) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
    }

    if ($getMode === 'show_similar') {
        // set headline of the script
        $headline = $gL10n->get('SYS_ASSIGN_REGISTRATION');

        $gNavigation->addUrl(CURRENT_URL, $headline);

        // create html page object
        $page = new ContactsPresenter('adm_registration_assign', $headline);
        $page->createContentAssignUser($registrationUser, true);
        $page->show();
    } elseif (in_array($getMode, array('assign_member', 'assign_user'))) {
        $message = $registrationService->assignRegistration($getUserUUIDAssigned, $getMode === 'assign_member');

        $gMessage->setForwardUrl($message['forwardUrl']);
        $gMessage->show($message['message']);
        // => EXIT
    } elseif ($getMode === 'create_user') {
        // accept a registration, assign necessary roles and send a notification email

        $registrationUser->acceptRegistration();

        // if current user has the right to assign roles then show roles dialog
        // otherwise go to previous url (default roles are assigned automatically)
        if ($gCurrentUser->isAdministratorRoles()) {
            admRedirect(SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES.'/profile/roles.php', array('accept_registration' => true, 'user_uuid' => $getUserUUID)));
            // => EXIT
        } else {
            $gMessage->setForwardUrl($gNavigation->getPreviousUrl());
            $gMessage->show($gL10n->get('SYS_ASSIGN_REGISTRATION_SUCCESSFUL'));
            // => EXIT
        }
    }
} catch (Throwable $e) {
    handleException($e, $deleteRequest);
}
