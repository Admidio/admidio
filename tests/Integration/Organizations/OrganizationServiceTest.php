<?php

namespace Admidio\Tests\Integration\Organizations;

use Admidio\Infrastructure\Entity\Entity;
use Admidio\Infrastructure\Exception;
use Admidio\Organizations\Entity\Organization;
use Admidio\Organizations\Service\OrganizationService;
use Admidio\Preferences\Service\PreferenceDefinitions;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\OrganizationPresenter;

/**
 * Tests creating sub-organizations and changing their parent relationships.
 */
class OrganizationServiceTest extends AdministratorTestCase
{
    use PermissionContext;

    /**
     * Keep the current parent and authorized destinations available, and disable moves for parents.
     */
    public function testChildOrganizationFormRequiresItsParent(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $rootId = (int)$GLOBALS['gCurrentOrgId'];
        $parent = $fixture->createAndSaveOrganization('Nested Parent', 'nested', $rootId);
        $otherParent = $fixture->createAndSaveOrganization('Other Nested Parent', 'other', $rootId);
        $unauthorized = $fixture->createAndSaveOrganization('Unauthorized Parent', 'denied', $rootId);
        $child = $fixture->createAndSaveOrganization('Child Organization', 'child', $parent['org_id']);
        $role = $fixture->createAndSaveRoleWithRights('Administrator', $otherParent['org_id'], array('rol_administrator' => 1));
        $fixture->assignUserToRole((int)$GLOBALS['gCurrentUserId'], $role['rol_id']);
        $organization = new Organization($this->getDatabase(), $child['org_id']);
        $organization->getSettingsManager()->setMulti(PreferenceDefinitions::defaults(), false);

        $previousSession = $GLOBALS['gCurrentSession'];
        $GLOBALS['gCurrentSession'] = new Session($this->getDatabase(), COOKIE_PREFIX);
        try {
            $this->withCurrentUser($GLOBALS['gCurrentUser'], $child['org_id'], true, function () use ($rootId, $parent, $otherParent, $unauthorized, $child): void {
                $presenter = new OrganizationPresenter();
                $presenter->createEditForm();

                $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
                $field = $elements['org_org_id_parent'];
                $optionIds = array_map('strval', array_column($field['values'], 'id'));
                $this->assertSame(FormPresenter::FIELD_REQUIRED, $field['property']);
                $this->assertSame($parent['org_id'], (int)$field['defaultValue']);
                $this->assertContains((string)$rootId, $optionIds);
                $this->assertContains((string)$parent['org_id'], $optionIds);
                $this->assertContains((string)$otherParent['org_id'], $optionIds);
                $this->assertNotContains((string)$unauthorized['org_id'], $optionIds);
                $this->assertNotContains((string)$child['org_id'], $optionIds);
                $this->assertNotContains('', $optionIds);
            });

            $fixture->createAndSaveOrganization('Grandchild Organization', 'grandchild', $child['org_id']);
            $this->withCurrentUser($GLOBALS['gCurrentUser'], $child['org_id'], true, function () use ($parent): void {
                $presenter = new OrganizationPresenter();
                $presenter->createEditForm();
                $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
                $field = $elements['org_org_id_parent'];
                $this->assertSame(FormPresenter::FIELD_DISABLED, $field['property']);
                $this->assertSame($parent['org_id'], (int)$field['defaultValue']);
            });

            $presenter = new OrganizationPresenter();
            $presenter->createEditForm();
            $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
            $this->assertArrayNotHasKey('org_org_id_parent', $elements);
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
        }
    }

    /**
     * A legacy root without children can keep its root status or choose an authorized parent.
     */
    public function testLegacyLeafRootCanChooseAnAuthorizedParent(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $targetId = (int)$GLOBALS['gCurrentOrgId'];
        $legacyId = $fixture->createAndSaveOrganization('Legacy Root', 'legacy')['org_id'];
        $otherId = $fixture->createAndSaveOrganization('Other Root', 'other')['org_id'];
        $role = $fixture->createAndSaveRoleWithRights('Administrator', $legacyId, array('rol_administrator' => 1));
        $fixture->assignUserToRole((int)$GLOBALS['gCurrentUserId'], $role['rol_id']);
        (new Organization($db, $legacyId))->getSettingsManager()->setMulti(PreferenceDefinitions::defaults(), false);

        $previousSession = $GLOBALS['gCurrentSession'];
        $GLOBALS['gCurrentSession'] = new Session($db, COOKIE_PREFIX);
        try {
            $this->withCurrentUser($GLOBALS['gCurrentUser'], $legacyId, true, function () use ($db, $legacyId, $targetId, $otherId): void {
                foreach (array('' => null, $targetId => $targetId) as $selection => $expectedParentId) {
                    $presenter = new OrganizationPresenter();
                    $presenter->createEditForm();
                    $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
                    $field = $elements['org_org_id_parent'];
                    $this->assertSame(FormPresenter::FIELD_DEFAULT, $field['property']);
                    $this->assertSame('', $field['defaultValue']);
                    $this->assertSame(array('', (string)$targetId), array_map('strval', array_column($field['values'], 'id')));

                    (new OrganizationService())->save(array(
                        'adm_csrf_token' => $elements['adm_csrf_token']['value'],
                        'org_longname' => 'Legacy Root',
                        'org_homepage' => 'https://www.example.local',
                        'org_email_administrator' => 'admin@example.local',
                        'org_org_id_parent' => (string)$selection
                    ));
                    $this->assertSame($expectedParentId, (new Organization($db, $legacyId))->getValue('org_org_id_parent'));
                }
                $this->assertFalse((new Organization($db, $otherId))->isChildOrganization());
            });
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
        }
    }

    /**
     * Creating another root after installation is rejected before the row is inserted.
     */
    public function testNewOrganizationRequiresParentWhenAnOrganizationExists(): void
    {
        $organization = new Organization($this->getDatabase());
        $organization->setValue('org_shortname', 'newroot');
        $organization->setValue('org_longname', 'New Root');

        try {
            $organization->save();
            $this->fail('A second root organization was saved.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_FIELD_EMPTY', $exception->getTranslationId());
        }

        $this->assertTrue((new Organization($this->getDatabase(), 'newroot'))->isNewRecord());
    }

    /**
     * A direct entity save cannot remove an existing parent even with field validation disabled.
     */
    public function testChildOrganizationCannotLoseItsParent(): void
    {
        $parentId = (int)$GLOBALS['gCurrentOrgId'];
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $data = $fixture->createAndSaveOrganization('Child Organization', 'child', $parentId);
        $child = new Organization($this->getDatabase(), $data['org_id']);
        $child->setValue('org_org_id_parent', null, false);

        try {
            $child->save();
            $this->fail('The child organization was saved without its parent.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_FIELD_EMPTY', $exception->getTranslationId());
        }

        $stored = new Organization($this->getDatabase(), $data['org_id']);
        $this->assertSame($parentId, (int)$stored->getValue('org_org_id_parent'));
    }

    /**
     * A rejected edit leaves both the stored organization and the session object unchanged.
     */
    public function testRejectedParentChangeLeavesSessionOrganizationUnchanged(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $parentId = (int)$GLOBALS['gCurrentOrgId'];
        $childId = $fixture->createAndSaveOrganization('Child Organization', 'child', $parentId)['org_id'];
        $destinationId = $fixture->createAndSaveOrganization('Nested Destination', 'target', $parentId)['org_id'];
        $previousSession = $GLOBALS['gCurrentSession'];
        $previousLogging = (new \ReflectionProperty(Entity::class, 'loggingEnabled'))->getValue();
        $GLOBALS['gCurrentSession'] = new Session($this->getDatabase(), COOKIE_PREFIX);

        try {
            $this->withCurrentUser($GLOBALS['gCurrentUser'], $childId, true, function () use ($parentId, $childId, $destinationId): void {
                $session = $GLOBALS['gCurrentSession'];
                $session->addObject('gCurrentOrganization', $GLOBALS['gCurrentOrganization']);
                $form = new FormPresenter('adm_organization_edit_form', 'modules/organizations.edit.tpl');
                $form->addInput('org_longname', 'Organization name', 'Child Organization');
                $form->addSelectBox('org_org_id_parent', 'Parent organization', array(
                    $parentId => 'Current parent',
                    $destinationId => 'Nested destination'
                ));
                $session->addFormObject($form);

                try {
                    (new OrganizationService())->save(array(
                        'adm_csrf_token' => $form->getCsrfToken(),
                        'org_longname' => 'Pending name',
                        'org_org_id_parent' => (string)$destinationId
                    ));
                    $this->fail('The organization edit was saved without destination administrator rights.');
                } catch (Exception $exception) {
                    $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
                }

                $stored = new Organization($this->getDatabase(), $childId);
                $cached = $session->getObject('gCurrentOrganization');
                $this->assertSame($parentId, $stored->getValue('org_org_id_parent'));
                $this->assertSame($parentId, $cached->getValue('org_org_id_parent'));
                $this->assertSame($stored->getValue('org_longname'), $cached->getValue('org_longname'));
            });
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
            Entity::setLoggingEnabled($previousLogging);
        }
    }

    /**
     * The same parent change is rejected until the administrator has rights in the new parent.
     */
    public function testChangingParentRequiresAdministratorRightsInNewParent(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $childId = (int)$GLOBALS['gCurrentOrgId'];
        $oldParent = $fixture->createAndSaveOrganization('Old Parent', 'oldparent');
        $newParent = $fixture->createAndSaveOrganization('New Parent', 'newparent');
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_ORGANIZATIONS . ' SET org_org_id_parent = ? WHERE org_id = ?',
            array($oldParent['org_id'], $childId)
        );
        $child = new Organization($this->getDatabase(), $childId);

        // Saving unrelated changes must still work without rights in the current parent.
        $child->setValue('org_longname', 'Updated child organization');
        $this->assertTrue($child->save());

        $child->setValue('org_org_id_parent', $newParent['org_id']);
        try {
            $child->save();
            $this->fail('The parent was changed without administrator rights in the new parent.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }
        $stored = new Organization($this->getDatabase(), $childId);
        $this->assertSame($oldParent['org_id'], (int)$stored->getValue('org_org_id_parent'));

        $role = $fixture->createAndSaveRoleWithRights('Administrator', $newParent['org_id'], array('rol_administrator' => 1));
        $fixture->assignUserToRole((int)$GLOBALS['gCurrentUserId'], $role['rol_id']);

        $this->assertTrue($child->save());
        $stored = new Organization($this->getDatabase(), $childId);
        $this->assertSame($newParent['org_id'], (int)$stored->getValue('org_org_id_parent'));
    }

    /**
     * Even with administrator rights in the new parent, an organization with children cannot be moved.
     */
    public function testOrganizationWithChildrenCannotBeMoved(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $rootId = (int)$GLOBALS['gCurrentOrgId'];
        $parent = $fixture->createAndSaveOrganization('Parent Organization', 'parent', $rootId);
        $fixture->createAndSaveOrganization('Child Organization', 'child', $parent['org_id']);
        $newParent = $fixture->createAndSaveOrganization('New Parent', 'newparent');
        $role = $fixture->createAndSaveRoleWithRights('Administrator', $newParent['org_id'], array('rol_administrator' => 1));
        $fixture->assignUserToRole((int)$GLOBALS['gCurrentUserId'], $role['rol_id']);
        $organization = new Organization($this->getDatabase(), $parent['org_id']);
        $organization->setValue('org_org_id_parent', $newParent['org_id']);

        try {
            $organization->save();
            $this->fail('An organization with children was moved.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_FIELD_INVALID_INPUT', $exception->getTranslationId());
        }

        $stored = new Organization($this->getDatabase(), $parent['org_id']);
        $this->assertSame($rootId, (int)$stored->getValue('org_org_id_parent'));
    }

    /**
     * Moving a leaf to a nested parent invalidates sessions and updates the sharing scope of cached objects.
     */
    public function testMoveUpdatesSharingScopeAndInvalidatesSessions(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $rootId = (int)$GLOBALS['gCurrentOrgId'];
        $destinationId = $fixture->createAndSaveOrganization('Nested Destination', 'target', $rootId)['org_id'];
        $childId = $fixture->createAndSaveOrganization('Child Organization', 'child', $rootId)['org_id'];
        $root = new Organization($db, $rootId);
        $this->assertTrue($root->setValue('org_suborg_use_same_members', true));
        $root->save();
        $role = $fixture->createAndSaveRoleWithRights('Administrator', $destinationId, array('rol_administrator' => 1));
        $fixture->assignUserToRole((int)$GLOBALS['gCurrentUserId'], $role['rol_id']);

        $cached = new Organization($db, $childId);
        $this->assertContains($rootId, $cached->getSharedUsersOrganizationIds());
        $db->queryPrepared(
            'INSERT INTO ' . TBL_SESSIONS . ' (ses_session_id, ses_org_id, ses_ip_address, ses_reload) VALUES (?, ?, ?, false)',
            array('organization-move-session', $childId, '127.0.0.1')
        );

        $organization = new Organization($db, $childId);
        $organization->setValue('org_org_id_parent', $destinationId);
        $this->assertTrue($organization->save());

        $stored = new Organization($db, $childId);
        $this->assertSame($destinationId, $stored->getValue('org_org_id_parent'));
        $this->assertSame(array($childId), $cached->getSharedUsersOrganizationIds());
        $this->assertTrue((bool)$db->queryPrepared(
            'SELECT ses_reload FROM ' . TBL_SESSIONS . ' WHERE ses_session_id = ?',
            array('organization-move-session')
        )->fetchColumn());
    }

    /**
     * Attaching a former root clears its member-sharing setting before it can gain children again.
     */
    public function testAttachingFormerRootDisablesMemberSharing(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $rootId = (int)$GLOBALS['gCurrentOrgId'];
        $formerRootId = $fixture->createAndSaveOrganization('Legacy Root', 'legacy')['org_id'];
        $childId = $fixture->createAndSaveOrganization('Child Organization', 'child', $formerRootId)['org_id'];
        $role = $fixture->createAndSaveRoleWithRights('Administrator', $formerRootId, array('rol_administrator' => 1));
        $fixture->assignUserToRole((int)$GLOBALS['gCurrentUserId'], $role['rol_id']);

        $cachedFormerRoot = new Organization($db, $formerRootId);
        $formerRoot = new Organization($db, $formerRootId);
        $this->assertTrue($formerRoot->setValue('org_suborg_use_same_members', true));
        $this->assertTrue($formerRoot->save());

        $child = new Organization($db, $childId);
        $this->assertSame(array($formerRootId, $childId), $child->getSharedUsersOrganizationIds());
        $child->setValue('org_org_id_parent', $rootId);
        $this->assertTrue($child->save());

        $cachedFormerRoot->setValue('org_org_id_parent', $rootId);
        $this->assertTrue($cachedFormerRoot->save());
        $stored = new Organization($db, $formerRootId);
        $this->assertFalse((bool)$stored->getValue('org_suborg_use_same_members'));

        $child->setValue('org_org_id_parent', $formerRootId);
        $this->assertTrue($child->save());
        $this->assertSame(array($formerRootId), $stored->getSharedUsersOrganizationIds());
        $this->assertSame(array($childId), $child->getSharedUsersOrganizationIds());
    }

    /**
     * Reject deleting a parent before removing either the organization or its child's relationship.
     */
    public function testDeletingParentCannotLeaveChildrenWithoutParent(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $rootId = (int)$GLOBALS['gCurrentOrgId'];
        $parentId = $fixture->createAndSaveOrganization('Parent Organization', 'parent', $rootId)['org_id'];
        $childId = $fixture->createAndSaveOrganization('Child Organization', 'child', $parentId)['org_id'];
        $parent = new Organization($this->getDatabase(), $parentId);

        try {
            $parent->delete();
            $this->fail('An organization with children was deleted.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_DELETE_ORGANIZATION_WITH_CHILDREN', $exception->getTranslationId());
        }

        $child = new Organization($this->getDatabase(), $childId);
        $this->assertSame($parentId, $child->getValue('org_org_id_parent'));
        $this->assertSame($parentId, (new Organization($this->getDatabase(), $parentId))->getValue('org_id'));
    }

    /**
     * Submit the form for a new sub-organization while the given organization is the current one.
     *
     * @param int $parentId ID of the organization that becomes the parent.
     * @param string $shortName Short name of the new organization.
     * @return Organization The new organization, read back from the database.
     */
    private function createSubOrganization(int $parentId, string $shortName): Organization
    {
        $form = new FormPresenter('adm_new_sub_organization_form', 'modules/organizations.new.tpl');
        $form->addInput('adm_organization_short_name', 'Short name', '');
        $form->addInput('adm_organization_long_name', 'Name', '');
        $form->addInput('adm_organization_email', 'Email', '', array('type' => 'email'));
        $GLOBALS['gCurrentSession']->addFormObject($form);
        $_POST = array(
            'adm_csrf_token' => $form->getCsrfToken(),
            'adm_organization_short_name' => $shortName,
            'adm_organization_long_name' => 'Organization ' . $shortName,
            'adm_organization_email' => 'admin@example.org'
        );

        $this->withCurrentUser($GLOBALS['gCurrentUser'], $parentId, true, function (): void {
            (new OrganizationService())->create();
        });

        return new Organization($this->getDatabase(), $shortName);
    }

    /**
     * @testdox A sub-organization and its own sub-organization are set up with the default preferences
     */
    public function testNestedSubOrganizationsAreSetUp(): void
    {
        $previousSession = $GLOBALS['gCurrentSession'] ?? null;
        $previousProfileFields = $GLOBALS['gProfileFields'];
        $previousPost = $_POST;
        $previousLogging = (new \ReflectionProperty(Entity::class, 'loggingEnabled'))->getValue();
        $previousLongName = $_SESSION['organizationLongName'] ?? null;
        $cookieName = COOKIE_PREFIX . '_SESSION_ID';
        $previousCookie = $_COOKIE[$cookieName] ?? null;

        try {
            $_COOKIE[$cookieName] = 'organization-service-test';
            $GLOBALS['gCurrentSession'] = new Session($this->getDatabase());

            $parentId = (int)$GLOBALS['gCurrentOrgId'];
            foreach (array('SUB', 'SSUB') as $shortName) {
                $organization = $this->createSubOrganization($parentId, $shortName);
                $organizationId = (int)$organization->getValue('org_id');

                $this->assertGreaterThan(0, $organizationId);
                $this->assertSame($parentId, (int)$organization->getValue('org_org_id_parent'));

                $names = $this->getDatabase()->queryPrepared(
                    'SELECT prf_name FROM ' . TBL_PREFERENCES . ' WHERE prf_org_id = ?',
                    array($organizationId)
                )->fetchAll(\PDO::FETCH_COLUMN);
                $this->assertSame(array(), array_diff(array_keys(PreferenceDefinitions::defaults()), $names));

                $parentId = $organizationId;
            }
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
            $GLOBALS['gProfileFields'] = $previousProfileFields;
            $_POST = $previousPost;
            Entity::setLoggingEnabled($previousLogging);
            if ($previousLongName === null) {
                unset($_SESSION['organizationLongName']);
            } else {
                $_SESSION['organizationLongName'] = $previousLongName;
            }
            if ($previousCookie === null) {
                unset($_COOKIE[$cookieName]);
            } else {
                $_COOKIE[$cookieName] = $previousCookie;
            }
        }
    }
}
