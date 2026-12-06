<?php
namespace Admidio\UI\Presenter;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Service\RegistrationService;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Users\Entity\User;

/**
 * @brief Class with methods to display the module pages and helpful functions.
 *
 * This class adds some functions that are used in the contacts module to keep the
 * code easy to read and short
 *
 * **Code example**
 * ```
 * // generate html output with available registrations
 * $page = new ContactsPresenter('adm_contacts', $headline);
 * $page->createContentAssignUser($user);
 * $page->show();
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class ContactsPresenter extends PagePresenter
{
    /**
     * Constructor that initialize the class member parameters
     * @throws Exception
     */
    public function __construct(string $id, string $headline = '')
    {
        $this->setHeadline($headline);
        parent::__construct($id);
    }

    /**
     * Search for similar users of the new user and show all found users with the option to assign
     * the current user or registration to the existing user or to create a new contact. If the new user or
     * registration is assigned to an existing user than there will be a different handling if the user is member
     * of the current organization and if the user has already a login.
     * @param User $user User object of the user who should be assigned.
     * @param bool $assignRegistration Flag if the user will be assigned through the registration process.
     * @throws \Smarty\Exception
     * @throws Exception
     */
    public function createContentAssignUser(User $user, bool $assignRegistration = false)
    {
        global $gL10n, $gSettingsManager, $gCurrentUser, $gDb, $gProfileFields, $gCurrentOrganization, $gCurrentSession;

        $templateData = array();
        $userUuid = $user->getValue('usr_uuid');

        $similarUserIDs = $user->searchSimilarUsers();

        if (count($similarUserIDs) === 0) {
            throw new Exception('No similar users found.');
        }


        if($assignRegistration) {
            $this->smarty->assign('description', $gL10n->get('SYS_SIMILAR_CONTACTS_FOUND_REGISTRATION', array($user->getValue('FIRST_NAME') . ' ' . $user->getValue('LAST_NAME'), $user->getValue('EMAIL'))));

            // if current user can edit profiles than create link to profile otherwise create link to auto assign new registration
            if ($gCurrentUser->isAdministratorUsers()) {
                $this->smarty->assign('createNewUserUrl',
                    SecurityUtils::encodeUrl(
                        ADMIDIO_URL . FOLDER_MODULES . '/profile/profile_new.php',
                        array(
                            'accept_registration' => true,
                            'user_uuid' => $userUuid
                        )
                    )
                );
            } else {
                $this->smarty->assign('createNewUserUrl',
                    SecurityUtils::encodeUrl(
                        ADMIDIO_URL . FOLDER_MODULES . '/registration.php',
                        array(
                            'mode' => 'create_user',
                            'user_uuid' => $userUuid
                        )
                    )
                );
            }
        } else {
            $this->smarty->assign('description', $gL10n->get('SYS_SIMILAR_CONTACTS_FOUND_ASSIGN', array($user->getValue('FIRST_NAME') . ' ' . $user->getValue('LAST_NAME'))));
            $this->smarty->assign('createNewUserUrl',
                SecurityUtils::encodeUrl(
                    ADMIDIO_URL . FOLDER_MODULES . '/profile/profile_new.php',
                    array(
                        'lastname' => $user->getValue('LAST_NAME'),
                        'firstname' => $user->getValue('FIRST_NAME')
                    )
                )
            );
        }

        $registrationService = $assignRegistration ? new RegistrationService($gDb, $userUuid) : null;

        foreach ($similarUserIDs as $similarUserID) {
            $similarUser = new User($gDb, $gProfileFields, $similarUserID);

            $templateRow = array('buttons' => array());
            $templateRow['data'] = $similarUser->getProfileFieldsData();
            $templateRow['profileUrl'] = SecurityUtils::encodeUrl(ADMIDIO_URL. FOLDER_MODULES.'/profile/profile.php', array('user_uuid' => $similarUser->getValue('usr_uuid')));

            if ($gSettingsManager->getInt('mail_module_enabled') > 0) {
                $templateRow['emailUrl'] = SecurityUtils::encodeUrl(ADMIDIO_URL.FOLDER_MODULES.'/messages/messages_write.php', array('user_uuid' => $similarUser->getValue('usr_uuid')));
            } else {
                $templateRow['emailUrl'] = 'mailto:'.$similarUser->getValue('EMAIL');
            }

            $isMember = $similarUser->isMemberOfOrganization();
            $hasLogin = $similarUser->getValue('usr_login_name', 'database') !== '';
            $similarUserUuid = $similarUser->getValue('usr_uuid');

            if ($registrationService === null) {
                if (!$isMember) {
                    $templateRow['buttons'][] = array(
                        'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/profile/roles.php', array('user_uuid' => $similarUserUuid, 'new_user' => false)),
                        'description' => $gL10n->get('SYS_USER_NO_MEMBERSHIP', array($gCurrentOrganization->getValue('org_shortname'))),
                        'label' => $gL10n->get('SYS_ASSIGN_MEMBERSHIP'),
                        'icon' => 'bi-person-check-fill',
                        'csrfToken' => $gCurrentSession->getCsrfToken()
                    );
                }
            } elseif (!$hasLogin) {
                if ($registrationService->canAssignLogin($similarUser)) {
                    $templateRow['buttons'][] = array(
                        'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/registration.php', array('user_uuid' => $userUuid, 'user_uuid_assigned' => $similarUserUuid, 'mode' => $isMember ? 'assign_member' : 'assign_user')),
                        'description' => $isMember
                            ? $gL10n->get('SYS_CONTACT_NO_VALID_LOGIN')
                            : $gL10n->get('SYS_USER_NO_MEMBERSHIP_NO_LOGIN', array($gCurrentOrganization->getValue('org_longname'))),
                        'label' => $gL10n->get($isMember ? 'SYS_ASSIGN_LOGIN_INFORMATION' : 'SYS_ASSIGN_MEMBERSHIP'),
                        'icon' => 'bi-person-check-fill',
                        'csrfToken' => $gCurrentSession->getCsrfToken()
                    );
                }
            } else {
                if ($gCurrentUser->isAdministratorRoles()) {
                    $templateRow['buttons'][] = array(
                        'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/profile/roles.php', array('user_uuid' => $similarUserUuid, 'registration_uuid' => $userUuid)),
                        'description' => $isMember
                            ? $gL10n->get('SYS_USER_VALID_LOGIN')
                            : $gL10n->get('SYS_USER_NO_MEMBERSHIP', array($gCurrentOrganization->getValue('org_shortname'))),
                        'label' => $gL10n->get($isMember ? 'SYS_CONFIRM_REGISTRATION' : 'SYS_ASSIGN_MEMBERSHIP'),
                        'icon' => 'bi-person-check-fill',
                        'csrfToken' => $gCurrentSession->getCsrfToken()
                    );
                }

                if ($isMember && $registrationService->canSendLogin($similarUser)) {
                    $templateRow['buttons'][] = array(
                        'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/registration.php', array('user_uuid' => $userUuid, 'user_uuid_assigned' => $similarUserUuid, 'mode' => 'send_login')),
                        'description' => $gL10n->get('SYS_USER_VALID_LOGIN') . '<br />' . $gL10n->get('SYS_REMINDER_SEND_LOGIN'),
                        'label' => $gL10n->get('SYS_SEND_LOGIN_INFORMATION'),
                        'icon' => 'bi-key-fill',
                        'csrfToken' => $gCurrentSession->getCsrfToken()
                    );
                }
            }

            if ($assignRegistration && count($templateRow['buttons']) === 0) {
                $templateRow['actionUnavailable'] = $gL10n->get('SYS_NO_RIGHTS');
            }

            $templateData[] = $templateRow;
        }

        $this->smarty->assign('csrfToken', $gCurrentSession->getCsrfToken());
        $this->smarty->assign('similarUsers', $templateData);
        $this->smarty->assign('l10n', $gL10n);
        $this->pageContent .= $this->smarty->fetch('modules/contacts.assign.tpl');
    }
}
