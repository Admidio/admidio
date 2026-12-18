<?php
/**
 * Regression coverage for the roles that a single sign-on client may offer, map and send.
 *
 * A client belongs to one organization. The edit form used to list the roles of every
 * organization, so the administrator of one organization saw the roles of all others and could
 * store them in the role mapping and the access roles of a client (issue #2081). A client may only
 * use the roles of its own organization.
 */

namespace Admidio\Tests\Integration\Sso;

use Admidio\Infrastructure\Exception;
use Admidio\SSO\Service\OIDCService;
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
