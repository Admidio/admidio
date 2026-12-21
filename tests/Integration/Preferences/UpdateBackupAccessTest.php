<?php

namespace Admidio\Tests\Integration\Preferences;

use Admidio\Infrastructure\Exception;
use Admidio\InstallationUpdate\Service\Update;
use Admidio\Organizations\Entity\Organization;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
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

        $organization = new Organization($this->getDatabase(), $orgId);
        $organization->setValue('org_org_id_parent', $GLOBALS['gCurrentOrgId']);
        $organization->save();

        $this->withCurrentUser($admin, $orgId, true, function (): void {
            $this->assertTrue($GLOBALS['gCurrentUser']->isAdministrator());

            $presenter = $this->createPresenter();
            $this->assertNotContains('update_backup', $this->systemPanelIds($presenter));
            $this->assertNoRights(static fn() => $presenter->createPanel('update_backup'));
            $this->assertNoRights(static fn() => (new PreferencesService())->save('update_backup', array()));
            $this->assertNoRights(static fn() => (new Update())->checkLogin());
        });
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
