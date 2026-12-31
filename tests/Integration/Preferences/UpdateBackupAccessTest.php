<?php

namespace Admidio\Tests\Integration\Preferences;

use Admidio\Infrastructure\Backups;
use Admidio\Infrastructure\Exception;
use Admidio\InstallationUpdate\Service\Update;
use Admidio\Organizations\Entity\Organization;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\PreferencesPresenter;
use ReflectionProperty;

/**
 * Verify access to the Update & Backup panel and the manual database update.
 */
final class UpdateBackupAccessTest extends DatabaseTestCase
{
    use PermissionContext;

    /**
     * Only administrators in organizations without a parent can open the panel.
     */
    public function testUpdateAndBackupAccessRequiresMainOrganizationAdministrator(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $orgId = $fixture->createAndSaveOrganization('Update access', 'updaccess')['org_id'];
        $fixture->seedDefaultPreferences($orgId);
        $userId = $fixture->createAndSaveUser('update-user', 'update@example.local')['usr_id'];

        $user = $this->loadUserInOrganization($userId, $orgId);
        $this->withCurrentUser($user, $orgId, true, function (): void {
            $this->assertFalse(PreferencesService::canManageUpdateAndBackups());
        });

        $role = $fixture->createAndSaveRoleWithRights('Update Administrators', $orgId, array('rol_administrator' => 1));
        $fixture->assignUserToRole($userId, $role['rol_id']);
        $admin = $this->loadUserInOrganization($userId, $orgId);
        $this->withCurrentUser($admin, $orgId, true, function (): void {
            $this->assertContains('update_backup', $this->systemPanelIds($this->createPresenter()));
        });

        $this->setParentOrganization($orgId, $GLOBALS['gCurrentOrgId']);

        $this->withCurrentUser($admin, $orgId, true, function (): void {
            $this->assertTrue($GLOBALS['gCurrentUser']->isAdministrator());

            $presenter = $this->createPresenter();
            $this->assertNotContains('update_backup', $this->systemPanelIds($presenter));
            $this->assertNoRights(static fn() => $presenter->createPanel('update_backup'));
            $this->assertNoRights(static fn() => (new PreferencesService())->save('update_backup', array()));
        });
    }

    /**
     * A child selected in config.php does not block a top-level administrator's manual update.
     */
    public function testManualUpdateChecksTheAdministratorsOrganizations(): void
    {
        global $gLoginForUpdate, $installedDbVersion;

        $fixture = new AdmidioTestFixture($this->getDatabase());
        $parentId = $GLOBALS['gCurrentOrgId'];
        $childId = $fixture->createAndSaveOrganization('Update child', 'updchild', $parentId)['org_id'];
        $fixture->seedDefaultPreferences($childId);

        $login = 'manual-update-admin';
        $userId = $fixture->createAndSaveUser($login, 'update@example.local')['usr_id'];
        $password = 'test-password-for-manual-update';
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_USERS . ' SET usr_password = ?, usr_valid = true WHERE usr_id = ?',
            array(password_hash($password, PASSWORD_BCRYPT, array('cost' => 4)), $userId)
        );
        $admin = $this->loadUserInOrganization($userId, $childId);
        $childRole = $fixture->createAndSaveRoleWithRights('Child Update Admins', $childId, array('rol_administrator' => 1));
        $fixture->assignUserToRole($userId, $childRole['rol_id']);

        $previous = array($_POST, $gLoginForUpdate, $installedDbVersion);
        try {
            $_POST = array('adm_login_name' => $login, 'adm_password' => $password);
            $gLoginForUpdate = true;
            $installedDbVersion = ADMIDIO_VERSION;
            $this->withCurrentUser($admin, $childId, true, function () use ($fixture, $parentId, $userId, $childId): void {
                $update = new Update();
                $this->assertNoRights(static fn() => $update->checkLogin());

                $parentRole = $fixture->createAndSaveRoleWithRights('Parent Update Admins', $parentId, array('rol_administrator' => 1));
                $fixture->assignUserToRole($userId, $parentRole['rol_id']);

                $update->checkLogin();
                $this->assertSame($userId, (int)$GLOBALS['gCurrentUser']->getValue('usr_id'));
                $this->assertSame($childId, $GLOBALS['gCurrentOrgId']);

                $parent = new Organization($this->getDatabase(), $parentId);
                $parent->getSettingsManager()->set('two_factor_authentication_enabled', '1');
                $GLOBALS['gSettingsManager']->set('two_factor_authentication_enabled', '0');
                $this->getDatabase()->queryPrepared(
                    'UPDATE ' . TBL_USERS . ' SET usr_tfa_secret = ? WHERE usr_id = ?',
                    array('JBSWY3DPEHPK3PXP', $userId)
                );

                try {
                    $update->checkLogin();
                    $this->fail('The top-level organization requires an authenticator code.');
                } catch (Exception $exception) {
                    $this->assertSame('SYS_TFA_TOTP_CODE_MISSING', $exception->getTranslationId());
                }
            });
        } finally {
            [$_POST, $gLoginForUpdate, $installedDbVersion] = $previous;
            $GLOBALS['gSettingsManager']->resetAll();
        }
    }

    /**
     * The parent edits the installation backup settings when the first organization is a child.
     */
    public function testParentSavesBackupSettingsToTheFirstOrganization(): void
    {
        global $gCurrentSession;

        $fixture = new AdmidioTestFixture($this->getDatabase());
        $firstId = Backups::getFirstOrganizationId();
        $parentId = $fixture->createAndSaveOrganization('Backup parent', 'backuppar')['org_id'];
        $fixture->seedDefaultPreferences($parentId);
        $this->setParentOrganization($firstId, $parentId);
        $first = new Organization($this->getDatabase(), $firstId);
        $userId = $fixture->createAndSaveUser('backup-parent-admin', 'backup@example.local')['usr_id'];
        $role = $fixture->createAndSaveRoleWithRights('Backup Parent Admins', $parentId, array('rol_administrator' => 1));
        $fixture->assignUserToRole($userId, $role['rol_id']);

        $admin = $this->loadUserInOrganization($userId, $parentId);
        $previousSession = $gCurrentSession;
        try {
            $gCurrentSession = new Session($this->getDatabase(), COOKIE_PREFIX);
            $this->withCurrentUser($admin, $parentId, true, function () use ($first, $gCurrentSession): void {
                $this->assertTrue(Backups::areSettingsEditable());
                $form = new FormPresenter('adm_preferences_form_update_backup', 'preferences/preferences.update-backup.tpl');
                $form->addInput('system_update_dump_password', 'Password', '');
                $gCurrentSession->addFormObject($form);
                (new PreferencesService())->save('update_backup', array(
                    'adm_csrf_token' => $form->getCsrfToken(),
                    'system_update_dump_password' => 'backup-test-password',
                ));

                $this->assertSame('backup-test-password', $first->getSettingsManager()->getString('system_update_dump_password', true));
                $this->assertSame('', $GLOBALS['gSettingsManager']->getString('system_update_dump_password', true));
            });
        } finally {
            $gCurrentSession = $previousSession;
        }
    }

    /**
     * Set up an existing organization hierarchy without requiring an administrator for the fixture.
     * @param int $organizationId Organization to attach to the parent.
     * @param int $parentId Organization to use as the parent.
     */
    private function setParentOrganization(int $organizationId, int $parentId): void
    {
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_ORGANIZATIONS . ' SET org_org_id_parent = ? WHERE org_id = ?',
            array($parentId, $organizationId)
        );
    }

    /**
     * Initialize a settings presenter with the temporary session required by the page.
     * @return PreferencesPresenter Presenter for the current user and organization.
     */
    private function createPresenter(): PreferencesPresenter
    {
        $previousSession = $GLOBALS['gCurrentSession'];
        $GLOBALS['gCurrentSession'] = new Session($this->getDatabase(), COOKIE_PREFIX);

        try {
            return new PreferencesPresenter();
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
        }
    }

    /**
     * Read the panel IDs provided to the settings navigation for the system tab.
     * @param PreferencesPresenter $presenter Presenter initialized in the current organization.
     * @return list<string> Visible system panel IDs.
     */
    private function systemPanelIds(PreferencesPresenter $presenter): array
    {
        $tabs = (new ReflectionProperty(PreferencesPresenter::class, 'preferenceTabs'))->getValue($presenter);

        return array_column($tabs[0]['panels'], 'id');
    }

    /**
     * Assert that an update or backup entry point denies the current user.
     * @param callable $action Entry point to invoke.
     */
    private function assertNoRights(callable $action): void
    {
        try {
            $action();
            $this->fail('The action was allowed for a child organization.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }
    }
}
