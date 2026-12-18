<?php
/**
 * Regression coverage for the roles that a single sign-on client may offer, map and send.
 *
 * A client belongs to one organization. The edit form used to list the roles of every
 * organization, so the administrator of one organization saw the roles of all others and could
 * store them in the role mapping and the access roles of a client (issue #2081). A client may only
 * use the roles of its own organization, and those of a parent or child organization that shares
 * its roles (setting sso_share_roles_with_related_orgs of the organization that owns the roles).
 */

namespace Admidio\Tests\Integration\Sso;

use Admidio\Infrastructure\Exception;
use Admidio\Preferences\ValueObject\SettingsManager;
use Admidio\SSO\Service\OIDCService;
use Admidio\SSO\Service\SSOAccessRevocationService;
use Admidio\SSO\Service\SSORoleScope;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Users\Entity\User;

class SsoRoleScopeTest extends AdministratorTestCase
{
    use SsoClientFixture;

    /**
     * Create the fixture helper for this test.
     * @return AdmidioTestFixture Fixture that creates organizations, roles and users in the test database.
     */
    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

    /**
     * @testdox Only the roles of the client's organization are offered
     */
    public function testOnlyRolesOfTheClientOrganizationAreOffered(): void
    {
        global $gCurrentOrgId;

        [$ownRole, $foreignRole] = $this->createRolesInTwoOrganizations($this->suffix());

        $offeredIds = array_column((new SSORoleScope($this->getDatabase(), (int) $gCurrentOrgId))->getAvailableRoles(), 'rol_id');

        $this->assertContains($ownRole['rol_id'], $offeredIds);
        $this->assertNotContains($foreignRole['rol_id'], $offeredIds);
    }

    /**
     * @testdox A role of another organization in the role mapping is refused when the client is saved
     */
    public function testARoleMappingOfAnotherOrganizationIsRefused(): void
    {
        $suffix = $this->suffix();
        [$ownRole, $foreignRole] = $this->createRolesInTwoOrganizations($suffix);

        foreach (array($foreignRole['rol_id'], -$foreignRole['rol_id']) as $roleId) {
            $this->assertSaveIsRefused(
                $this->clientValues($suffix, array('team', 'other'), array($ownRole['rol_id'], $roleId)),
                array()
            );
        }
    }

    /**
     * @testdox An access role of another organization is refused when the client is saved
     */
    public function testAnAccessRoleOfAnotherOrganizationIsRefused(): void
    {
        $suffix = $this->suffix();
        [$ownRole, $foreignRole] = $this->createRolesInTwoOrganizations($suffix);

        $this->assertSaveIsRefused(
            $this->clientValues($suffix, array(), array()),
            array($ownRole['rol_id'], $foreignRole['rol_id'])
        );
    }

    /**
     * @testdox Roles of the client's organization are saved
     */
    public function testRolesOfTheOwnOrganizationAreSaved(): void
    {
        global $gCurrentUser;

        $suffix = $this->suffix();
        [$ownRole] = $this->createRolesInTwoOrganizations($suffix);

        $service = new OIDCService($this->getDatabase(), $gCurrentUser);
        $saved = $service->saveData(
            null,
            $this->clientValues($suffix, array('team', 'lead'), array($ownRole['rol_id'], -$ownRole['rol_id'])),
            array($ownRole['rol_id'])
        );
        // Re-read, so that the client knows the access roles that were saved.
        $client = $service->createClientObject((string) $saved->getValue('ocl_uuid'));

        $this->assertSame(array(array('team', $ownRole['rol_id']), array('lead', -$ownRole['rol_id'])), $client->getRoleMappingList());
        $this->assertSame(array($ownRole['rol_id']), array_map('intval', $client->getAccessRolesIds()));
    }

    /**
     * A mapping stored before the restriction may still name a role of another organization. Its
     * memberships must not be sent, and the form leaves the entry out so that saving removes it.
     *
     * @testdox A stored role of another organization is neither sent nor kept in the form
     */
    public function testAStoredRoleOfAnotherOrganizationIsNeitherSentNorKept(): void
    {
        global $gCurrentOrgId, $gProfileFields;

        $suffix = $this->suffix();
        [$ownRole, $foreignRole] = $this->createRolesInTwoOrganizations($suffix);

        $client = $this->createRestrictedClient($suffix, array());
        $client->setRoleMapping(array(array('team', $ownRole['rol_id']), array('other', $foreignRole['rol_id'])));
        $client->save();

        $fixture = $this->getFixture();
        $user = $fixture->createAndSaveUser('sso-scope-' . $suffix, 'sso-scope-' . $suffix . '@example.local');
        $fixture->assignUserToRole($user['usr_id'], $ownRole['rol_id']);
        $fixture->assignUserToRole($user['usr_id'], $foreignRole['rol_id']);

        $this->assertSame(
            array('team'),
            $client->getMappedRoleMemberships(new User($this->getDatabase(), $gProfileFields, $user['usr_id']))
        );
        $this->assertSame(
            array(array('team', $ownRole['rol_id'])),
            (new SSORoleScope($this->getDatabase(), (int) $gCurrentOrgId))->filterRoleMapping($client->getRoleMappingList())
        );
    }

    /**
     * @testdox A child organization that does not share its roles is treated like any other organization
     */
    public function testRolesOfAChildOrganizationAreOnlyOfferedWhenItSharesThem(): void
    {
        global $gCurrentOrgId;

        $suffix = $this->suffix();
        [$child, $childRole] = $this->createChildOrganizationWithRole($suffix, false);

        $scope = new SSORoleScope($this->getDatabase(), (int) $gCurrentOrgId);
        $this->assertNotContains($childRole['rol_id'], array_column($scope->getAvailableRoles(), 'rol_id'));
        $this->assertSaveIsRefused($this->clientValues($suffix, array('child'), array($childRole['rol_id'])), array());

        $this->setSharing($child['org_id'], true);

        $scope = new SSORoleScope($this->getDatabase(), (int) $gCurrentOrgId);
        $this->assertContains($childRole['rol_id'], array_column($scope->getAvailableRoles(), 'rol_id'));
    }

    /**
     * An organization without a parent or child relationship is never included, even if it has
     * switched on the sharing.
     *
     * @testdox An unrelated organization that shares its roles is still not included
     */
    public function testAnUnrelatedOrganizationIsNeverIncluded(): void
    {
        global $gCurrentOrgId;

        $suffix = $this->suffix();
        [, $foreignRole] = $this->createRolesInTwoOrganizations($suffix);
        $foreignOrganizationId = (int) $this->getDatabase()->queryPrepared(
            'SELECT cat_org_id FROM ' . TBL_ROLES . ' INNER JOIN ' . TBL_CATEGORIES . ' ON cat_id = rol_cat_id WHERE rol_id = ?',
            array($foreignRole['rol_id'])
        )->fetchColumn();
        $this->setSharing($foreignOrganizationId, true);

        $scope = new SSORoleScope($this->getDatabase(), (int) $gCurrentOrgId);
        $this->assertSame(array((int) $gCurrentOrgId), $scope->getOrganizationIds());
        $this->assertSaveIsRefused($this->clientValues($suffix, array('other'), array($foreignRole['rol_id'])), array());
    }

    /**
     * The case of the issue: the parent organization runs the client, the user is only a member
     * of a role of the child organization.
     *
     * @testdox A shared role of a child organization is sent to the client and grants access
     */
    public function testASharedRoleIsSentAndGrantsAccess(): void
    {
        global $gCurrentUser, $gCurrentOrgId;

        $suffix = $this->suffix();
        [$child, $childRole] = $this->createChildOrganizationWithRole($suffix, true);
        $unmappedChildRole = $this->getFixture()->createAndSaveRole('SSO child unmapped ' . $suffix, $child['org_id']);
        $ownRole = $this->getFixture()->createAndSaveRole('SSO own ' . $suffix, (int) $gCurrentOrgId);

        $service = new OIDCService($this->getDatabase(), $gCurrentUser);
        $values = $this->clientValues($suffix, array('child', 'child-lead'), array($childRole['rol_id'], -$childRole['rol_id']));
        $values['sso_roles_all_other'] = true;
        $saved = $service->saveData(null, $values, array($childRole['rol_id'], $unmappedChildRole['rol_id']));
        $client = $service->createClientObject((string) $saved->getValue('ocl_uuid'));

        $fixture = $this->getFixture();
        $user = $fixture->createAndSaveUser('sso-child-' . $suffix, 'sso-child-' . $suffix . '@example.local');
        $fixture->assignUserToRolePeriod($user['usr_id'], $childRole['rol_id'], DATE_NOW, '9999-12-31', true);
        $fixture->assignUserToRole($user['usr_id'], $unmappedChildRole['rol_id']);
        $outsider = $fixture->createAndSaveUser('sso-outsider-' . $suffix, 'sso-outsider-' . $suffix . '@example.local');
        $fixture->assignUserToRole($outsider['usr_id'], $ownRole['rol_id']);

        // The catch-all adds the roles of the client's own organization only, so the unmapped
        // role of the child organization is not sent.
        $groups = $client->getMappedRoleMemberships($this->readUser($user['usr_id']));
        sort($groups);
        $this->assertSame(array('child', 'child-lead'), $groups);
        $this->assertTrue($client->hasAccessRight($this->readUser($user['usr_id'])));
        $this->assertFalse($client->hasAccessRight($this->readUser($outsider['usr_id'])));
    }

    /**
     * The organization that owns the roles can take its consent back. The stored configuration of
     * the client then loses its effect at once.
     *
     * @testdox A role is no longer sent and no longer grants access once its organization stops sharing
     */
    public function testAStoppedSharingEndsTheEffectAtOnce(): void
    {
        global $gCurrentUser;

        $suffix = $this->suffix();
        [$child, $childRole] = $this->createChildOrganizationWithRole($suffix, true);

        $service = new OIDCService($this->getDatabase(), $gCurrentUser);
        $saved = $service->saveData(null, $this->clientValues($suffix, array('child'), array($childRole['rol_id'])), array($childRole['rol_id']));

        $fixture = $this->getFixture();
        $user = $fixture->createAndSaveUser('sso-stop-' . $suffix, 'sso-stop-' . $suffix . '@example.local');
        $fixture->assignUserToRole($user['usr_id'], $childRole['rol_id']);

        $this->setSharing($child['org_id'], false);
        $client = $service->createClientObject((string) $saved->getValue('ocl_uuid'));

        $this->assertSame(array(), $client->getMappedRoleMemberships($this->readUser($user['usr_id'])));
        $this->assertFalse($client->hasAccessRight($this->readUser($user['usr_id'])));
    }

    /**
     * The membership ends in the child organization, the client that it gave access to belongs to
     * the parent organization.
     *
     * @testdox Ending the membership of a shared role revokes the tokens of the client of the related organization
     */
    public function testEndingASharedMembershipRevokesTheTokens(): void
    {
        global $gCurrentOrgId;

        $suffix = $this->suffix();
        [$child, $childRole] = $this->createChildOrganizationWithRole($suffix, true);

        $fixture = $this->getFixture();
        $user = $fixture->createAndSaveUser('sso-revoke-' . $suffix, 'sso-revoke-' . $suffix . '@example.local');
        $membership = $fixture->assignUserToRole($user['usr_id'], $childRole['rol_id']);

        $client = $this->createRestrictedClient($suffix, array($childRole['rol_id']));
        $accessToken = $this->createToken($client, $user['usr_id'], TBL_OIDC_ACCESS_TOKENS, 'oat');

        $parentOrganizationId = (int) $gCurrentOrgId;
        // Memberships of the child organization are edited there, so the revocation runs in it.
        $GLOBALS['gCurrentOrgId'] = $child['org_id'];
        try {
            $revocation = new SSOAccessRevocationService($this->getDatabase());
            $this->assertSame(array(), $revocation->revokeLostClientAccess($user['usr_id']));
            $this->assertFalse($this->isRevoked($accessToken));

            $fixture->deleteMembership((int) $membership['mem_id']);
            $this->assertSame(array((string) $client->getValue('ocl_client_name')), $revocation->revokeLostClientAccess($user['usr_id']));
        } finally {
            $GLOBALS['gCurrentOrgId'] = $parentOrganizationId;
        }
        $this->assertTrue($this->isRevoked($accessToken));
    }

    /**
     * Create a role in the current organization and one in a new organization that has no
     * relationship to it.
     * @param string $suffix Unique suffix for the organization and role names.
     * @return array{0:array<string,mixed>,1:array<string,mixed>} The role of the current and the role of the other organization.
     */
    private function createRolesInTwoOrganizations(string $suffix): array
    {
        global $gCurrentOrgId;

        $fixture = $this->getFixture();
        $organization = $fixture->createAndSaveOrganization('SSO scope ' . $suffix, 'S' . substr($suffix, 0, 8));
        $fixture->seedDefaultPreferences($organization['org_id']);

        return array(
            $fixture->createAndSaveRole('SSO own ' . $suffix, (int) $gCurrentOrgId),
            $fixture->createAndSaveRole('SSO foreign ' . $suffix, $organization['org_id'])
        );
    }

    /**
     * Save a client through the production service and expect the refusal for a role the client may not use.
     * @param array<string,mixed> $values Form values of the client.
     * @param array<int,int> $accessRoles Access roles of the client.
     */
    private function assertSaveIsRefused(array $values, array $accessRoles): void
    {
        global $gCurrentUser;

        try {
            (new OIDCService($this->getDatabase(), $gCurrentUser))->saveData(null, $values, $accessRoles);
            $this->fail('A role of another organization should have been refused.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_SSO_ROLE_NOT_AVAILABLE', $exception->getTranslationId());
        }

        $count = $this->getDatabase()->queryPrepared(
            'SELECT COUNT(*) FROM ' . TBL_OIDC_CLIENTS . ' WHERE ocl_client_id = ?',
            array($values['ocl_client_id'])
        )->fetchColumn();
        $this->assertSame(0, (int) $count, 'No client may be written.');
    }

    /**
     * Create a child organization of the current organization with one role.
     * @param string $suffix Unique suffix for the organization and role names.
     * @param bool $sharing Whether the child organization shares its roles with related organizations.
     * @return array{0:array<string,mixed>,1:array<string,mixed>} The child organization and its role.
     */
    private function createChildOrganizationWithRole(string $suffix, bool $sharing): array
    {
        global $gCurrentOrgId;

        $fixture = $this->getFixture();
        $child = $fixture->createAndSaveOrganization('SSO child ' . $suffix, 'C' . substr($suffix, 0, 8));
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_ORGANIZATIONS . ' SET org_org_id_parent = ? WHERE org_id = ?',
            array((int) $gCurrentOrgId, $child['org_id'])
        );
        $fixture->seedDefaultPreferences($child['org_id']);
        $this->setSharing($child['org_id'], $sharing);

        return array($child, $fixture->createAndSaveRole('SSO child ' . $suffix, $child['org_id']));
    }

    /**
     * Switch the sharing of the roles of an organization on or off.
     * @param int $organizationId Organization that owns the roles.
     * @param bool $sharing Whether the organization shares its roles with related organizations.
     */
    private function setSharing(int $organizationId, bool $sharing): void
    {
        (new SettingsManager($this->getDatabase(), $organizationId))->set('sso_share_roles_with_related_orgs', $sharing ? '1' : '0');
    }

    /**
     * Load a user through the normal entity, so that role memberships are read from the database.
     * @param int $userId ID of the user.
     * @return User The user, read for the current organization.
     */
    private function readUser(int $userId): User
    {
        global $gProfileFields;

        return new User($this->getDatabase(), $gProfileFields, $userId);
    }

    /**
     * Whether an access token is marked as revoked.
     * @param string $tokenHash Stored hash of the token.
     * @return bool **true** if the token is revoked.
     */
    private function isRevoked(string $tokenHash): bool
    {
        return (bool) $this->getDatabase()->queryPrepared(
            'SELECT oat_revoked FROM ' . TBL_OIDC_ACCESS_TOKENS . ' WHERE oat_token = ?',
            array($tokenHash)
        )->fetchColumn();
    }

    /**
     * Build the form values for an OIDC client that only differs in its role mapping.
     * @param string $suffix Unique suffix for the client name and ID.
     * @param array<int,string> $clientRoles Role names that are sent to the client.
     * @param array<int,int> $admidioRoles Admidio role IDs, negative for role leaders.
     * @return array<string,mixed> The form values.
     */
    private function clientValues(string $suffix, array $clientRoles, array $admidioRoles): array
    {
        return array(
            'ocl_client_name' => 'Regression scope ' . $suffix,
            'ocl_client_id' => 'regression-scope-' . $suffix,
            'new_ocl_client_secret' => 'secret-' . $suffix,
            'ocl_redirect_uri' => 'https://client.example/' . $suffix . '/callback',
            'ocl_grant_types' => 'authorization_code',
            'ocl_scope' => array('profile', 'groups'),
            'ocl_userid_field' => 'usr_uuid',
            'ocl_enabled' => true,
            'fieldsmap_sso' => array(),
            'fieldsmap_Admidio' => array(),
            'rolesmap_sso' => $clientRoles,
            'rolesmap_Admidio' => $admidioRoles,
            'sso_fields_no_other' => false,
            'sso_roles_all_other' => false
        );
    }
}
