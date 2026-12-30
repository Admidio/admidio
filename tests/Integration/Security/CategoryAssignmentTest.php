<?php

namespace Admidio\Tests\Integration\Security;

use Admidio\Announcements\Service\AnnouncementsService;
use Admidio\Categories\Entity\Category;
use Admidio\Events\Service\EventSaveService;
use Admidio\Forum\Entity\Topic;
use Admidio\Infrastructure\Entity\Entity;
use Admidio\Infrastructure\Exception;
use Admidio\Inventory\Service\ItemService;
use Admidio\Roles\Service\RolesService;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\ForumTopicPresenter;
use Admidio\UI\Presenter\InventoryItemPresenter;
use Admidio\Weblinks\Service\WeblinksService;
use ReflectionProperty;

/**
 * Verify that category authorization is enforced against current data.
 */
class CategoryAssignmentTest extends AdministratorTestCase
{
    use PermissionContext;

    private ?Session $previousSession;
    private bool $previousLoggingEnabled;

    /**
     * Initialize a request session for the form and presenter tests.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousSession = $GLOBALS['gCurrentSession'];
        $this->previousLoggingEnabled = (new ReflectionProperty(Entity::class, 'loggingEnabled'))->getValue();
        $GLOBALS['gCurrentSession'] = new Session($this->getDatabase());
    }

    /**
     * Restore the session and entity logging state after each test.
     */
    protected function tearDown(): void
    {
        $GLOBALS['gCurrentSession'] = $this->previousSession;
        Entity::setLoggingEnabled($this->previousLoggingEnabled);

        parent::tearDown();
    }

    /**
     * A category that was offered by the form must still be assignable at save time.
     * @param string $type Module's category type.
     * @param string $field Name of the category control in the module's edit form.
     * @dataProvider categoryForms
     */
    public function testSaveRejectsCategoryThatMovedAfterFormWasOpened(string $type, string $field): void
    {
        global $gCurrentOrgId, $gCurrentSession;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $category = $fixture->createAndSaveCategory('Original category', $type, (int)$gCurrentOrgId);
        $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
        $previousPost = $_POST;

        try {
            $form = new FormPresenter('category_assignment_test', 'sys-template-parts/form.filter.tpl');
            $form->addSelectBox($field, 'Category', [[$category['cat_uuid'], 'Original category']]);
            $gCurrentSession->addFormObject($form);
            $_POST = ['adm_csrf_token' => $form->getCsrfToken(), $field => $category['cat_uuid']];

            $moved = new Category($db, $category['cat_id']);
            $moved->setValue('cat_org_id', $otherOrg['org_id']);
            $moved->save();

            $this->expectException(Exception::class);
            $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_NO_RIGHTS'));
            match ($type) {
                'ANN' => (new AnnouncementsService($db))->save(''),
                'LNK' => (new WeblinksService($db))->save(''),
                'ROL' => (new RolesService($db))->save(),
            };
        } finally {
            $_POST = $previousPost;
        }
    }

    /**
     * Provide save paths with stateful category controls.
     * @return array<string,array{string,string}>
     */
    public function categoryForms(): array
    {
        return [
            'announcement' => ['ANN', 'ann_cat_id'],
            'weblink' => ['LNK', 'lnk_cat_id'],
            'role' => ['ROL', 'rol_cat_id'],
        ];
    }

    /**
     * Reject another organization's calendar before an event is saved.
     */
    public function testEventCannotUseForeignCalendar(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
        $calendar = $fixture->createAndSaveCategory('Foreign calendar', 'EVT', $otherOrg['org_id']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_NO_RIGHTS'));
        (new EventSaveService($db))->saveData('', [
            'cat_uuid' => $calendar['cat_uuid'],
            'event_participation_possible' => 0,
            'dat_all_day' => 0,
            'event_from' => '2026-01-02',
            'event_from_time' => '08:00',
            'event_to' => '2026-01-02',
            'event_to_time' => '09:00',
        ]);
    }

    /**
     * The inventory create, edit and bulk edit forms offer the same global categories as the save path.
     */
    public function testChildInventoryFormsOfferSharedCategories(): void
    {
        global $gCurrentOrgId, $gCurrentUser;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $parentId = $fixture->createAndSaveOrganization('Inventory parent', 'invparent')['org_id'];
        $db->queryPrepared('UPDATE ' . TBL_ORGANIZATIONS . ' SET org_org_id_parent = NULL WHERE org_id = ?', [$parentId]);
        $db->queryPrepared('UPDATE ' . TBL_ORGANIZATIONS . ' SET org_org_id_parent = ? WHERE org_id = ?', [$parentId, $gCurrentOrgId]);
        $shared = $fixture->createAndSaveCategory('Shared inventory', 'IVT');
        $local = $fixture->createAndSaveCategory('Local inventory', 'IVT', (int)$gCurrentOrgId);
        $foreign = $fixture->createAndSaveCategory('Parent inventory', 'IVT', $parentId);

        $this->withCurrentUser($gCurrentUser, (int)$gCurrentOrgId, true, function () use ($db, $shared, $local, $foreign): void {
            $this->assertTrue($GLOBALS['gCurrentOrganization']->isChildOrganization());
            (new ItemService($db))->saveData(['INF-CATEGORY' => $shared['cat_uuid'], 'INF-ITEMNAME' => 'Shared category item']);
            (new ItemService($db))->saveData(['INF-CATEGORY' => $local['cat_uuid'], 'INF-ITEMNAME' => 'Local category item']);
            $uuid = $db->queryPrepared(
                'SELECT ini_uuid FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_cat_id = ?',
                [$shared['cat_id']]
            )->fetchColumn();
            $localUuid = $db->queryPrepared(
                'SELECT ini_uuid FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_cat_id = ?',
                [$local['cat_id']]
            )->fetchColumn();
            $this->assertIsString($uuid);
            $this->assertIsString($localUuid);

            foreach ([[], [$uuid], [$uuid, $localUuid]] as $itemUUIDs) {
                $presenter = new InventoryItemPresenter();
                if (count($itemUUIDs) > 1) {
                    $presenter->createEditItemsForm($itemUUIDs);
                } else {
                    $presenter->createEditForm($itemUUIDs[0] ?? '');
                }

                $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
                $category = $elements['INF-CATEGORY'];
                $options = array_column($category['values'], 'id');
                $this->assertContains($shared['cat_uuid'], $options);
                $this->assertContains($local['cat_uuid'], $options);
                $this->assertNotContains($foreign['cat_uuid'], $options);
                $this->assertSame('', $category['alertWarning']);
                if ($itemUUIDs !== []) {
                    $this->assertSame($shared['cat_uuid'], $category['defaultValue']);
                }
            }
        });
    }

    /**
     * The bulk form does not offer visible categories to a keeper without category assignment rights.
     */
    public function testInventoryBulkFormDisablesCategoryWithoutAssignmentRights(): void
    {
        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $category = $fixture->createAndSaveCategory('Keeper inventory', 'IVT', (int)$gCurrentOrgId);
        $keeperId = $fixture->createAndSaveUser('category-keeper', 'keeper@example.local')['usr_id'];
        $keeper = $this->loadUserInOrganization($keeperId, (int)$gCurrentOrgId);
        (new ItemService($db))->saveData([
            'INF-CATEGORY' => $category['cat_uuid'],
            'INF-ITEMNAME' => 'Keeper item',
            'INF-KEEPER' => (string)$keeperId,
        ]);
        $uuid = $db->queryPrepared(
            'SELECT ini_uuid FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_cat_id = ?',
            [$category['cat_id']]
        )->fetchColumn();
        $this->assertIsString($uuid);
        $this->withCurrentUser($keeper, (int)$gCurrentOrgId, true, function () use ($keeper, $category, $uuid): void {
            $GLOBALS['gSettingsManager']->set('inventory_module_enabled', '1');
            $GLOBALS['gSettingsManager']->set('inventory_allow_keeper_edit', '1');
            $GLOBALS['gSettingsManager']->set('inventory_allowed_keeper_edit_fields', 'CATEGORY');
            $this->assertContains($category['cat_id'], $keeper->getAllVisibleCategories('IVT'));
            $this->assertSame([], $keeper->getAllEditableCategories('IVT'));
            $presenter = new InventoryItemPresenter();
            $presenter->createEditItemsForm([$uuid]);
            $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
            $this->assertSame(FormPresenter::FIELD_DISABLED, $elements['INF-CATEGORY']['property']);
        });
    }

    /**
     * Reject a foreign destination when changing an existing inventory item's category.
     */
    public function testInventoryItemCannotMoveToForeignCategory(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $local = $fixture->createAndSaveCategory('Local inventory', 'IVT', (int)$GLOBALS['gCurrentOrgId']);
        $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
        $foreign = $fixture->createAndSaveCategory('Foreign inventory', 'IVT', $otherOrg['org_id']);

        (new ItemService($db))->saveData(['INF-CATEGORY' => $local['cat_uuid'], 'INF-ITEMNAME' => 'Local item']);
        $uuid = $db->queryPrepared(
            'SELECT ini_uuid FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_cat_id = ?',
            [$local['cat_id']]
        )->fetchColumn();
        $this->assertIsString($uuid);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_NO_RIGHTS'));
        (new ItemService($db, $uuid))->saveData(['INF-CATEGORY' => $foreign['cat_uuid']]);
    }

    /**
     * A child forum with only global categories cannot offer a category for a new topic.
     */
    public function testChildForumRequiresAnAssignableCategory(): void
    {
        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $childId = $fixture->createAndSaveOrganization('Child forum organization', 'forumchild', (int)$gCurrentOrgId)['org_id'];
        $fixture->seedDefaultPreferences($childId);
        $shared = $fixture->createAndSaveCategory('Shared forum category', 'FOT');
        $role = $fixture->createAndSaveRoleWithRights('Child forum administrators', $childId, ['rol_forum_admin' => 1]);
        $user = $fixture->createAndSaveUser('child-forum-admin', 'forum-admin@example.local');
        $fixture->assignUserToRole($user['usr_id'], $role['rol_id']);
        $admin = $this->loadUserInOrganization($user['usr_id'], $childId);

        $this->withCurrentUser($admin, $childId, true, function () use ($admin, $shared): void {
            $this->assertContains($shared['cat_id'], $admin->getAllEditableCategories('FOT'));
            $this->assertSame([], $admin->getAllAssignableCategories('FOT'));

            $this->expectException(Exception::class);
            $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_NO_RIGHTS'));
            (new ForumTopicPresenter())->createEditForm();
        });
    }

    /**
     * Reserve the event role category for the event workflow even for role administrators.
     */
    public function testEventRoleCategoryIsExcludedFromNormalRoleAssignment(): void
    {
        global $gCurrentUser;

        $db = $this->getDatabase();
        foreach ($gCurrentUser->getAllEditableCategories('ROL') as $id) {
            $category = new Category($db, $id);
            if ($category->getValue('cat_name_intern') === 'EVENTS') {
                $this->assertNotContains($id, $gCurrentUser->getAllAssignableCategories('ROL'));
                $this->assertFalse($category->isAssignable('ROL'));
                return;
            }
        }

        $this->fail('The installed event role category must exist and be editable.');
    }

    /**
     * Refuse a foreign forum topic before writing its view counter.
     */
    public function testForeignForumTopicDoesNotCountAsViewed(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $category = $fixture->createAndSaveCategory('Forum category', 'FOT', (int)$GLOBALS['gCurrentOrgId']);
        $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
        $topic = new Topic($db);
        $topic->setValue('fot_cat_id', $category['cat_id']);
        $topic->setValue('fot_title', 'Forum topic');
        $topic->setValue('fop_text', 'First post');
        $topic->save();
        $initialViews = (int)$topic->getValue('fot_views');

        $moved = new Category($db, $category['cat_id']);
        $moved->setValue('cat_org_id', $otherOrg['org_id']);
        $moved->save();

        try {
            (new ForumTopicPresenter($topic->getValue('fot_uuid')))->createCards();
            $this->fail('A topic outside the current organization must be refused.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }
        $this->assertSame($initialViews, (int)$db->queryPrepared(
            'SELECT fot_views FROM ' . TBL_FORUM_TOPICS . ' WHERE fot_id = ?',
            [$topic->getValue('fot_id')]
        )->fetchColumn());
    }

    /**
     * Reject a foreign category when a module loads metadata for a filter or heading.
     */
    public function testForeignCategoryMetadataCannotBeLoadedForDisplay(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
        $foreign = $fixture->createAndSaveCategory('Foreign links', 'LNK', $otherOrg['org_id']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_NO_RIGHTS'));
        (new Category($db))->readVisibleDataByUuid($foreign['cat_uuid'], 'LNK');
    }
}
