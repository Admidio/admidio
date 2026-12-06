<?php
namespace Admidio\Infrastructure\Service;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\SystemMail;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Users\Entity\User;
use Admidio\Users\Entity\UserRegistration;

/**
 * @brief Class with methods to display the module pages.
 *
 * This class adds some functions that are used in the registration module to keep the
 * code easy to read and short
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class RegistrationService
{
    /**
     * @var Database $db An object of the class Database for communication with the database
     */
    protected Database $db;
    /**
     * @var string $registrationUserUUID UUID of the user who wants to confirm his registration.
     */
    protected string $registrationUserUUID = '';

    /**
     * Constructor that will create an object of a recordset of the table adm_lists.
     * If the id is set than the specific list will be loaded.
     * @param Database $database Object of the class Database. This should be the default global object **$gDb**.
     * @param string $registrationUserUUID UUID of the user who wants to confirm his registration.
     */
    public function __construct(Database $database, string $registrationUserUUID = '')
    {
        $this->db = $database;
        $this->registrationUserUUID = $registrationUserUUID;
    }

    /**
     * Assign a pending registration to an existing contact without a login.
     * @param string $assignUserUUID The UUID of the user to whom the new login should be assigned
     * @param bool $memberOfOrganization True if the user is already a member of the organization, otherwise false.
     * @return array{message: string, forwardUrl: string} Array with message and forward url.
     * @throws Exception
     */
    public function assignRegistration(string $assignUserUUID, bool $memberOfOrganization,
        bool $redirectToRoleAssignment = true): array
    {
        global $gSettingsManager, $gProfileFields, $gCurrentUser, $gL10n, $gNavigation;

        if (!$gCurrentUser->isAdministratorRegistration()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $this->db->startTransaction();
        try {
            $registrationUser = $this->lockPendingRegistration($assignUserUUID);
            if ($registrationUser->getValue('usr_login_name', 'database') === ''
                || $registrationUser->getValue('usr_password', 'database') === '') {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }

            $user = new User($this->db, $gProfileFields);
            if (!$user->readDataByUuid($assignUserUUID) || !$this->canAssignLogin($user, $memberOfOrganization)) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // adopt the data of the registration user to the existing user account
            $registrationUser->adoptUser($user);

            // first delete the new user set, then update the old one to avoid a
            // duplicate key because of the login name
            $registrationUser->notSendEmail();
            if (!$registrationUser->delete() || !$user->save() || !$user->invalidateAllOtherLogins()) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }

            // every new user to the organization will get the default roles for registration
            if (!$memberOfOrganization) {
                $user->assignDefaultRoles();
            }
            $this->db->endTransaction();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        $this->db->registerAfterCommit(function () use ($user) {
            Hooks::doAction('user_registration_accepted', $user, UserRegistration::ACCEPTED_BY_ASSIGNMENT);
        });

        // A notification failure happens after the assignment has committed.
        try {
            if ($gSettingsManager->getBool('system_notifications_enabled')) {
                // Send mail to the user to confirm the registration or the assignment to the new organization
                $systemMail = new SystemMail($this->db);
                $systemMail->addRecipientsByUser($assignUserUUID);
                $systemMail->sendSystemMail('SYSMAIL_REGISTRATION_APPROVED', $user);
                $message = $gL10n->get('SYS_ASSIGN_LOGIN_EMAIL', array($user->getValue('EMAIL')));
            } else {
                $message = $gL10n->get('SYS_ASSIGN_LOGIN_SUCCESSFUL');
            }

            // if current user has the right to assign roles then show roles dialog
            // otherwise go to previous url (default roles are assigned automatically)
            if ($redirectToRoleAssignment && $gCurrentUser->isAdministratorRoles()) {
                // User already exists, but is not yet a member of the current organization, so first assign roles and then send mail later
                admRedirect(SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES.'/profile/roles.php', array('user_uuid' => $assignUserUUID, 'accept_registration' => true)));
                // => EXIT
            }
        } catch (Exception $e) {
            return array('message' => $e->getMessage(), 'forwardUrl' => isset($gNavigation) ? $gNavigation->getPreviousUrl() : '');
        }

        return array('message' => $message, 'forwardUrl' => ADMIDIO_URL.FOLDER_MODULES.'/registration.php');
    }

    /**
     * Check whether the approver may provision credentials for this contact.
     */
    public function canAssignLogin(User $user, ?bool $memberOfOrganization = null): bool
    {
        global $gCurrentUser, $gCurrentOrgId;

        if (!$gCurrentUser->isAdministratorRegistration() || !$user->getValue('usr_valid')
            || $user->getValue('usr_login_name', 'database') !== ''
            || !$gCurrentUser->hasRightEditProfile($user)
            || ($memberOfOrganization !== null && $memberOfOrganization !== $user->isMemberOfOrganization())
            || (!$gCurrentUser->isAdministrator() && $user->isAdministrator())) {
            return false;
        }

        // Credentials are installation-wide and could unlock memberships outside this organization.
        $sql = 'SELECT mem_usr_id
                  FROM ' . TBL_MEMBERS . '
            INNER JOIN ' . TBL_ROLES . ' ON rol_id = mem_rol_id
            INNER JOIN ' . TBL_CATEGORIES . ' ON cat_id = rol_cat_id
                 WHERE mem_usr_id = ? AND mem_end > ?
                   AND (cat_org_id <> ? OR cat_org_id IS NULL)';
        $memberships = $this->db->queryPrepared($sql, array($user->getValue('usr_id'), DATE_NOW, $gCurrentOrgId));

        return $memberships !== false && $memberships->fetchColumn() === false;
    }

    public function canSendLogin(User $user): bool
    {
        global $gCurrentUser, $gSettingsManager;

        return $gCurrentUser->isAdministratorRegistration()
            && $gSettingsManager->getBool('system_notifications_enabled')
            && $user->getValue('usr_valid')
            && $user->getValue('usr_login_name', 'database') !== ''
            && $user->isMemberOfOrganization()
            && $gCurrentUser->hasRightEditProfile($user);
    }

    /**
     * Finish a registration by rejecting it, resending credentials, or linking it to an existing membership.
     * A stale rejection is a successful no-op so the client can clear its outdated card.
     */
    public function closeRegistration(?string $existingUserUuid = null, bool $sendLogin = false): void
    {
        global $gCurrentUser, $gSettingsManager, $gProfileFields, $gLogger;

        $reject = $existingUserUuid === null;
        if (!$gCurrentUser->isAdministratorRegistration() || ($reject && $sendLogin)
            || (!$reject && !$sendLogin && !$gCurrentUser->isAdministratorRoles())) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $mail = null;
        $mailUser = null;
        $this->db->startTransaction();
        try {
            $registration = $this->lockPendingRegistration($existingUserUuid, $reject);
            if ($registration !== null) {
                if ($reject && $gSettingsManager->getBool('system_notifications_enabled') && $registration->getValue('EMAIL') !== '') {
                    // Preserve the mail recipient and template data before the pending record is removed.
                    $mailUser = new User($this->db, $gProfileFields, (int) $registration->getValue('usr_id'));
                    $mail = new SystemMail($this->db);
                    $mail->addRecipientsByUser($this->registrationUserUUID);
                } elseif (!$reject) {
                    $user = new User($this->db, $gProfileFields);
                    if (!$user->readDataByUuid($existingUserUuid)
                        || !$user->getValue('usr_valid') || $user->getValue('usr_login_name', 'database') === '') {
                        throw new Exception('SYS_NO_RIGHTS');
                    }

                    if ($sendLogin) {
                        if (!$this->canSendLogin($user)) {
                            throw new Exception('SYS_NO_RIGHTS');
                        }
                        $user->sendNewPassword();
                    } elseif (!$user->isMemberOfOrganization()) {
                        throw new Exception('SYS_ASSIGN_ROLE_TO_USER');
                    }
                }

                $registration->notSendEmail();
                if (!$registration->delete()) {
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
                }

                if ($mail !== null) {
                    $this->db->registerAfterCommit(function () use ($mail, $mailUser, $gLogger) {
                        try {
                            $mail->sendSystemMail('SYSMAIL_REGISTRATION_REFUSED', $mailUser);
                        } catch (\Throwable $e) {
                            $gLogger->warning('Could not send registration rejection notification.', array('exception' => $e));
                        }
                    });
                } elseif (!$reject && !$sendLogin) {
                    $this->db->registerAfterCommit(function () use ($user) {
                        Hooks::doAction('user_registration_accepted', $user, UserRegistration::ACCEPTED_BY_ASSIGNMENT);
                    });
                }
            }
            $this->db->endTransaction();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * Acquire user locks before reading or mutating a registration within the current transaction.
     */
    private function lockPendingRegistration(?string $targetUuid = null, bool $allowResolved = false): ?UserRegistration
    {
        global $gProfileFields;

        $uuids = array($this->registrationUserUUID);
        if ($targetUuid !== null) {
            $uuids[] = $targetUuid;
        }

        $sql = 'SELECT usr_id FROM ' . TBL_USERS . '
                 WHERE usr_uuid IN (' . Database::getQmForValues($uuids) . ')
              ORDER BY usr_id
                   FOR UPDATE';
        $statement = $this->db->queryPrepared($sql, $uuids);
        if ($statement === false) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $lockedIds = $statement->fetchAll(\PDO::FETCH_COLUMN);
        if ($allowResolved && count($lockedIds) === 0) {
            return null;
        }
        if (count($lockedIds) !== count($uuids)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $registration = new UserRegistration($this->db, $gProfileFields);
        if (!$registration->readDataByUuid($this->registrationUserUUID) || !$registration->isPendingRegistration()) {
            if ($allowResolved) {
                return null;
            }
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
        return $registration;
    }

    /**
     * User has clicked the link in his registration email, and now check if it's a valid request
     * and then confirm his registration. If manual approval is enabled, notify all authorized members
     * otherwise accept the registration.
     * @param string $registrationId The validation id to confirm the registration by the user.
     * @return array{message: string, forwardUrl: string} Array with message and forward url.
     * @throws Exception
     */
    public function confirmRegistration(string $registrationId): array
    {
        global $gSettingsManager, $gProfileFields, $gCurrentOrganization, $gL10n;

        $userRegistration = new UserRegistration($this->db, $gProfileFields);
        $userRegistration->readDataByUuid($this->registrationUserUUID);

        if ($userRegistration->validate($registrationId)) {
            if ($gSettingsManager->getBool('registration_manual_approval')) {
                // notify all authorized members about the new registration to approve it
                $userRegistration->notifyAuthorizedMembers();
                $forwardUrl = $gCurrentOrganization->getValue('org_homepage');
                $message = $gL10n->get('SYS_REGISTRATION_VALIDATION_OK', array($gCurrentOrganization->getValue('org_longname')));
            } else {
                // user has done a successful registration, so the account could be activated
                $userRegistration->acceptRegistration();
                $forwardUrl = ADMIDIO_URL . FOLDER_SYSTEM . '/login.php';
                $message = $gL10n->get('SYS_REGISTRATION_VALIDATION_OK_SELF');
            }
        } else {
            throw new Exception('SYS_REGISTRATION_VALIDATION_FAILED');
        }
        return array('message' => $message, 'forwardUrl' => $forwardUrl);
    }

    /**
     * Creates an array with all available registrations.
     * The returned array contains the following information:
     * usr_id, usr_uuid, usr_login_name, reg_timestamp, reg_validation_id
     * @return array Returns an array with all available registrations.
     * @throws Exception
     */
    public function findAll(): array
    {
        global $gCurrentOrgId;

        // Select new Members of the group
        $sql = 'SELECT usr_id, usr_uuid, usr_login_name, reg_timestamp, reg_validation_id
                  FROM '.TBL_REGISTRATIONS.'
            INNER JOIN '.TBL_USERS.'
                    ON usr_id = reg_usr_id
                 WHERE usr_valid = false
                   AND reg_org_id = ? -- $gCurrentOrgId
              ORDER BY reg_validation_id DESC, reg_timestamp DESC';
        $queryParameters = array($gCurrentOrgId);

        return $this->db->getArrayFromSql($sql, $queryParameters);
    }
}
