<?php

namespace Admidio\Tests\Integration\Services;

use Admidio\Infrastructure\Entity\Entity;
use Admidio\Infrastructure\Exception;
use Admidio\ProfileFields\Entity\ProfileField;
use Admidio\ProfileFields\Service\ProfileFieldService;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\ProfileFieldsPresenter;
use ReflectionProperty;

/**
 * Regression coverage for profile field administration and persistence.
 */
class ProfileFieldServicePathTest extends AdministratorTestCase
{
    use PermissionContext;

    /**
     * @testdox Profile fields created and updated through ProfileFieldService are really persisted
     */
    public function testProfileFieldLifecycleUsesProductionService(): void
    {
        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $categoryId = $db->queryPrepared(
            'SELECT cat_id
               FROM ' . TBL_CATEGORIES . '
              WHERE cat_type = ?
                AND (cat_org_id = ? OR cat_org_id IS NULL)
           ORDER BY cat_id
              LIMIT 1',
            array('USF', $gCurrentOrgId)
        )->fetchColumn();

        $this->assertGreaterThan(0, (int)$categoryId);

        $suffix = bin2hex(random_bytes(5));
        $name = 'Regression profile field ' . $suffix;

        (new ProfileFieldService($db))->saveData(array(
            'usf_cat_id' => (int)$categoryId,
            'usf_type' => 'TEXT',
            'usf_name' => $name,
            'usf_description' => 'Created through ProfileFieldService',
            'usf_required_input' => 0,
            'usf_registration' => 0,
            'usf_hidden' => 0,
            'usf_disabled' => 0
        ));

        $field = $db->queryPrepared(
            'SELECT usf_uuid, usf_name_intern, usf_description
               FROM ' . TBL_USER_FIELDS . '
              WHERE usf_cat_id = ?
                AND usf_name = ?',
            array((int)$categoryId, $name)
        )->fetch();

        $this->assertIsArray($field);
        $this->assertNotSame('', (string)$field['usf_uuid']);
        $this->assertNotSame('', (string)$field['usf_name_intern']);
        $this->assertSame('Created through ProfileFieldService', (string)$field['usf_description']);

        $updatedName = $name . ' updated';
        (new ProfileFieldService($db, (string)$field['usf_uuid']))->saveData(array(
            'usf_cat_id' => (int)$categoryId,
            'usf_name' => $updatedName,
            'usf_description' => 'Updated through ProfileFieldService'
        ));

        $updated = $db->queryPrepared(
            'SELECT usf_name, usf_name_intern, usf_description
               FROM ' . TBL_USER_FIELDS . '
              WHERE usf_uuid = ?',
            array($field['usf_uuid'])
        )->fetch();

        $this->assertIsArray($updated);
        $this->assertSame($updatedName, (string)$updated['usf_name']);
        $this->assertSame((string)$field['usf_name_intern'], (string)$updated['usf_name_intern']);
        $this->assertSame('Updated through ProfileFieldService', (string)$updated['usf_description']);

        (new ProfileFieldService($db, (string)$field['usf_uuid']))->delete();

        $this->assertSame(
            0,
            (int)$db->queryPrepared(
                'SELECT COUNT(*)
                   FROM ' . TBL_USER_FIELDS . '
                  WHERE usf_uuid = ?',
                array($field['usf_uuid'])
            )->fetchColumn()
        );
    }

    /**
     * Rejects a field from another organization when loading it for administration.
     */
    public function testForeignProfileFieldCannotBeLoadedForAdministration(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $foreignOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
        $category = $fixture->createAndSaveCategory('Foreign profile fields', 'USF', $foreignOrg['org_id']);

        $field = new ProfileField($db);
        $field->setValue('usf_cat_id', $category['cat_id']);
        $field->setValue('usf_type', 'TEXT');
        $field->setValue('usf_name', 'Foreign profile field');
        $field->save();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_NO_RIGHTS'));
        new ProfileFieldService($db, $field->getValue('usf_uuid'));
    }

    /**
     * Allows moving a shared field to a local category and rejects a foreign destination.
     */
    public function testProfileFieldDestinationMustBeAccessible(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $sharedCategory = $fixture->createAndSaveCategory('Shared profile fields', 'USF');
        $localCategory = $fixture->createAndSaveCategory('Local profile fields', 'USF', (int)$GLOBALS['gCurrentOrgId']);
        $foreignOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
        $foreignCategory = $fixture->createAndSaveCategory('Foreign profile fields', 'USF', $foreignOrg['org_id']);

        $field = new ProfileField($db);
        $field->setValue('usf_cat_id', $sharedCategory['cat_id']);
        $field->setValue('usf_type', 'TEXT');
        $field->setValue('usf_name', 'Shared profile field');
        $field->save();
        $uuid = $field->getValue('usf_uuid');

        (new ProfileFieldService($db, $uuid))->saveData(array('usf_cat_id' => $localCategory['cat_uuid']));
        $field->readDataForAdministration($uuid);
        $this->assertSame($localCategory['cat_id'], (int)$field->getValue('usf_cat_id'));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_NO_RIGHTS'));
        (new ProfileFieldService($db, $uuid))->saveData(array('usf_cat_id' => $foreignCategory['cat_uuid']));
    }

    /**
     * A child organization administrator can select and save a shared category in the profile field form.
     */
    public function testChildOrganizationCanAssignSharedProfileFieldCategory(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $sharedCategory = $fixture->createAndSaveCategory('Shared profile fields', 'USF');
        $childId = $fixture->createAndSaveOrganization('Child organization', 'child', (int)$GLOBALS['gCurrentOrgId'])['org_id'];
        $localCategory = $fixture->createAndSaveCategory('Child profile fields', 'USF', $childId);
        $parentCategory = $fixture->createAndSaveCategory('Parent profile fields', 'USF', (int)$GLOBALS['gCurrentOrgId']);
        $fixture->seedDefaultPreferences($childId);
        $role = $fixture->createAndSaveRoleWithRights('Child administrators', $childId, array('rol_administrator' => 1));
        $user = $fixture->createAndSaveUser('child-admin', 'child-admin@example.local');
        $fixture->assignUserToRole($user['usr_id'], $role['rol_id']);
        $administrator = $this->loadUserInOrganization($user['usr_id'], $childId);

        $this->withCurrentUser($administrator, $childId, true, function () use ($db, $sharedCategory, $localCategory, $parentCategory, $administrator): void {
            $this->assertTrue($GLOBALS['gCurrentOrganization']->isChildOrganization());
            $this->assertTrue($administrator->isAdministrator());
            $this->assertFalse($administrator->isAdministratorUsers());

            $previousSession = $GLOBALS['gCurrentSession'];
            $previousLogging = (new ReflectionProperty(Entity::class, 'loggingEnabled'))->getValue();
            try {
                $GLOBALS['gCurrentSession'] = new Session($db);
                $presenter = new ProfileFieldsPresenter();
                $presenter->createEditForm();
                $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
                $options = array_column($elements['usf_cat_id']['values'], 'id');
                $this->assertContains($sharedCategory['cat_uuid'], $options);
                $this->assertContains($localCategory['cat_uuid'], $options);
                $this->assertNotContains($parentCategory['cat_uuid'], $options);
            } finally {
                $GLOBALS['gCurrentSession'] = $previousSession;
                Entity::setLoggingEnabled($previousLogging);
            }

            (new ProfileFieldService($db))->saveData(array(
                'usf_cat_id' => $sharedCategory['cat_uuid'],
                'usf_name' => 'Shared child profile field',
                'usf_type' => 'TEXT',
            ));

            $categoryId = $db->queryPrepared(
                'SELECT usf_cat_id FROM ' . TBL_USER_FIELDS . ' WHERE usf_name = ?',
                array('Shared child profile field')
            )->fetchColumn();
            $this->assertSame($sharedCategory['cat_id'], (int)$categoryId);
        });
    }

    /**
     * @testdox ProfileFieldService rejects duplicate field names in one category
     */
    public function testDuplicateProfileFieldNameIsRejectedByService(): void
    {
        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $categoryId = (int)$db->queryPrepared(
            'SELECT cat_id
               FROM ' . TBL_CATEGORIES . '
              WHERE cat_type = ?
                AND (cat_org_id = ? OR cat_org_id IS NULL)
           ORDER BY cat_id
              LIMIT 1',
            array('USF', $gCurrentOrgId)
        )->fetchColumn();

        $this->assertGreaterThan(0, $categoryId);

        $name = 'Duplicate service field ' . bin2hex(random_bytes(5));
        $values = array(
            'usf_cat_id' => $categoryId,
            'usf_type' => 'TEXT',
            'usf_name' => $name
        );

        (new ProfileFieldService($db))->saveData($values);

        $this->expectException(Exception::class);
        (new ProfileFieldService($db))->saveData($values);
    }

    /**
     * Compare field labels as plain text even when the form renders an escaped ampersand.
     */
    public function testDuplicateProfileFieldNameWithAmpersandIsRejected(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $category = $fixture->createAndSaveCategory('Departments', 'USF', (int)$GLOBALS['gCurrentOrgId']);
        $values = [
            'usf_cat_id' => $category['cat_uuid'],
            'usf_type' => 'TEXT',
            'usf_name' => 'Research & Development',
        ];
        (new ProfileFieldService($db))->saveData($values);

        try {
            (new ProfileFieldService($db))->saveData($values);
            $this->fail('A label containing an ampersand must still be unique within its category.');
        } catch (Exception $exception) {
            $this->assertSame('ORG_FIELD_EXIST', $exception->getTranslationId());
        }
        $this->assertSame(1, (int)$db->queryPrepared(
            'SELECT COUNT(*) FROM ' . TBL_USER_FIELDS . ' WHERE usf_cat_id = ? AND usf_name = ?',
            [$category['cat_id'], $values['usf_name']]
        )->fetchColumn());
    }

    /**
     * Allow the same label in different categories and reject a move that would make it a duplicate.
     */
    public function testMovingProfileFieldRejectsDuplicateNameInDestination(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $source = $fixture->createAndSaveCategory('Source fields', 'USF', (int)$GLOBALS['gCurrentOrgId']);
        $target = $fixture->createAndSaveCategory('Target fields', 'USF', (int)$GLOBALS['gCurrentOrgId']);
        foreach ([$source, $target] as $category) {
            (new ProfileFieldService($db))->saveData([
                'usf_cat_id' => $category['cat_uuid'],
                'usf_name' => 'Department',
                'usf_type' => 'TEXT',
            ]);
        }
        $uuid = $db->queryPrepared(
            'SELECT usf_uuid FROM ' . TBL_USER_FIELDS . ' WHERE usf_cat_id = ? AND usf_name = ?',
            [$source['cat_id'], 'Department']
        )->fetchColumn();
        $this->assertIsString($uuid);

        try {
            (new ProfileFieldService($db, $uuid))->saveData(['usf_cat_id' => $target['cat_uuid']]);
            $this->fail('The destination already contains a field with this label.');
        } catch (Exception $exception) {
            $this->assertSame('ORG_FIELD_EXIST', $exception->getTranslationId());
        }

        $field = new ProfileField($db);
        $field->readDataForAdministration($uuid);
        $this->assertSame($source['cat_id'], (int)$field->getValue('usf_cat_id'));

        (new ProfileFieldService($db, $uuid))->saveData(['usf_cat_id' => $target['cat_uuid'], 'usf_name' => 'Team']);
        $field->readDataForAdministration($uuid);
        $this->assertSame($target['cat_id'], (int)$field->getValue('usf_cat_id'));
        $this->assertSame('Team', $field->getValue('usf_name'));
    }

}
