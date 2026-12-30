<?php

namespace Admidio\Tests\Integration\Security;

use Admidio\Announcements\Service\AnnouncementsService;
use Admidio\Application\Navigation;
use Admidio\Categories\Entity\Category;
use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventSaveService;
use Admidio\Forum\Entity\Topic;
use Admidio\Forum\Service\ForumService;
use Admidio\Infrastructure\Cli\CoreTasks;
use Admidio\Infrastructure\Entity\Entity;
use Admidio\Infrastructure\Exception;
use Admidio\Inventory\Service\ItemService;
use Admidio\Inventory\ValueObjects\ItemsData;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Roles\Service\RolesService;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\AnnouncementsPresenter;
use Admidio\UI\Presenter\EventFormPresenter;
use Admidio\UI\Presenter\EventListPresenter;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\ForumPresenter;
use Admidio\UI\Presenter\ForumTopicPresenter;
use Admidio\UI\Presenter\GroupsRolesPresenter;
use Admidio\UI\Presenter\InventoryItemPresenter;
use Admidio\UI\Presenter\PagePresenter;
use Admidio\UI\Presenter\WeblinksPresenter;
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
     * An invalid destination must leave the entire inventory edit unapplied.
     * @param string $destination Whether to try a foreign category or a local category of another type.
     * @dataProvider invalidInventoryDestinations
     */
    public function testInventoryItemCannotMoveToInvalidCategory(string $destination): void
    {
        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $local = $fixture->createAndSaveCategory('Local inventory', 'IVT', (int)$gCurrentOrgId);
        if ($destination === 'foreign') {
            $otherOrg = $fixture->createAndSaveOrganization('Other organization', 'other');
            $invalidCategory = $fixture->createAndSaveCategory('Foreign inventory', 'IVT', $otherOrg['org_id']);
        } else {
            $invalidCategory = $fixture->createAndSaveCategory('Local calendar', 'EVT', (int)$gCurrentOrgId);
        }

        (new ItemService($db))->saveData(['INF-CATEGORY' => $local['cat_uuid'], 'INF-ITEMNAME' => 'Local item']);
        $uuid = $db->queryPrepared(
            'SELECT ini_uuid FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_cat_id = ?',
            [$local['cat_id']]
        )->fetchColumn();
        $this->assertIsString($uuid);

        try {
            (new ItemService($db, $uuid))->saveData([
                'INF-ITEMNAME' => 'Renamed item',
                'INF-CATEGORY' => $invalidCategory['cat_uuid'],
            ]);
            $this->fail('The inventory edit must reject the invalid category.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }

        $items = new ItemsData($db, (int)$gCurrentOrgId);
        $items->readItemData($uuid);
        $this->assertSame($local['cat_uuid'], $items->getValue('CATEGORY', 'database'));
        $this->assertSame('Local item', $items->getValue('ITEMNAME', 'database'));
    }

    /**
     * Provide destinations that fail the organization or category type check.
     * @return array<string,array{string}>
     */
    public static function invalidInventoryDestinations(): array
    {
        return ['foreign inventory category' => ['foreign'], 'local category of another type' => ['wrong type']];
    }

    /**
     * Allow a global category as the only option and persist the assignment in a child organization.
     * @param string $type Category type used by the module.
     * @param string $right Role permission for administering the module.
     * @param string $addItem Menu item for creating a record.
     * @param string $manageItem Menu item for managing categories or calendars.
     * @param string $field Required category control in the form.
     * @dataProvider childCreationForms
     */
    public function testChildCreationAllowsGlobalCategory(
        string $type,
        string $right,
        string $addItem,
        string $manageItem,
        string $field
    ): void {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $childId = $fixture->createAndSaveOrganization('Child organization', 'child', (int)$GLOBALS['gCurrentOrgId'])['org_id'];
        $fixture->seedDefaultPreferences($childId);
        $shared = $fixture->createAndSaveCategory('Shared category', $type);
        $role = $fixture->createAndSaveRoleWithRights('Module administrators', $childId, [$right => 1]);
        $user = $fixture->createAndSaveUser('child-admin', 'child-admin@example.local');
        $fixture->assignUserToRole($user['usr_id'], $role['rol_id']);
        $admin = $this->loadUserInOrganization($user['usr_id'], $childId);

        $previousNavigation = $GLOBALS['gNavigation'] ?? null;
        $GLOBALS['gNavigation'] = new Navigation();
        try {
            $this->withCurrentUser($admin, $childId, true, function () use ($admin, $childId, $fixture, $shared, $type, $addItem, $manageItem, $field): void {
                $this->assertContains($shared['cat_id'], $admin->getAllEditableCategories($type));
                $this->assertSame([$shared['cat_id']], $admin->getAllAssignableCategories($type));
                $items = $this->getCreationMenuItems($type);
                $this->assertArrayHasKey($addItem, $items);
                $this->assertArrayHasKey($manageItem, $items);

                $elements = $this->getCreationFormElements($type);
                $this->assertSame([$shared['cat_uuid']], array_column($elements[$field]['values'], 'id'));
                $this->assertSame($shared['cat_uuid'], $elements[$field]['defaultValue']);
                $this->saveWithGlobalCategory($type, $elements['adm_csrf_token']['value'], $shared);

                $local = $fixture->createAndSaveCategory('Local category', $type, $childId);
                $options = array_column($this->getCreationFormElements($type)[$field]['values'], 'id');
                $this->assertContains($local['cat_uuid'], $options);
                $this->assertContains($shared['cat_uuid'], $options);
            });
        } finally {
            $GLOBALS['gNavigation'] = $previousNavigation;
        }
    }

    /**
     * Provide the module rights, menu items and controls for the three creation forms.
     * @return array<string,array{string,string,string,string,string}>
     */
    public static function childCreationForms(): array
    {
        return [
            'announcement' => ['ANN', 'rol_announcements', 'menu_item_announcement_add', 'menu_item_announcement_categories', 'ann_cat_id'],
            'weblink' => ['LNK', 'rol_weblinks', 'menu_item_links_add', 'menu_item_links_maintain_categories', 'lnk_cat_id'],
            'event' => ['EVT', 'rol_events', 'menu_item_event_add', 'menu_item_event_categories', 'cat_uuid'],
        ];
    }

    /**
     * Read the page actions produced by the module overview.
     * @param string $type Category type identifying the module to open.
     * @return array Menu items indexed by their action IDs.
     */
    private function getCreationMenuItems(string $type): array
    {
        $page = match ($type) {
            'ANN' => new AnnouncementsPresenter(),
            'LNK' => new WeblinksPresenter(),
            'EVT' => new EventListPresenter(),
        };
        if ($page instanceof EventListPresenter) {
            $page->createCards('actual', 0, '', '', 'all', '', '');
        } else {
            $page->createCards();
        }
        return (new ReflectionProperty(PagePresenter::class, 'menuNodePageFunctions'))->getValue($page)->getAllItems();
    }

    /**
     * Open the module's new record form directly and return its controls.
     * @param string $type Category type identifying the module to open.
     * @return array Form controls indexed by field name.
     */
    private function getCreationFormElements(string $type): array
    {
        $page = match ($type) {
            'ANN' => new AnnouncementsPresenter(),
            'LNK' => new WeblinksPresenter(),
            'EVT' => new EventFormPresenter(),
        };
        if ($page instanceof AnnouncementsPresenter) {
            $page->createEditForm('', false);
        } else {
            $page->createEditForm('');
        }
        return $page->getSmartyTemplate()->getTemplateVars('elements');
    }

    /**
     * Submit a new record in the selected shared category and verify the saved category.
     * @param string $type Module category type.
     * @param string $token CSRF token from the module's actual creation form.
     * @param array $category Shared category with its ID and UUID.
     */
    private function saveWithGlobalCategory(string $type, string $token, array $category): void
    {
        $db = $this->getDatabase();
        $previousPost = $_POST;
        try {
            if ($type === 'ANN') {
                $_POST = [
                    'adm_csrf_token' => $token, 'ann_cat_id' => $category['cat_uuid'],
                    'ann_headline' => 'Shared announcement', 'ann_description' => 'Announcement text',
                ];
                (new AnnouncementsService($db))->save('');
                $saved = $db->queryPrepared(
                    'SELECT ann_cat_id FROM ' . TBL_ANNOUNCEMENTS . ' WHERE ann_headline = ?',
                    ['Shared announcement']
                )->fetchColumn();
            } elseif ($type === 'LNK') {
                $_POST = [
                    'adm_csrf_token' => $token, 'lnk_cat_id' => $category['cat_uuid'],
                    'lnk_name' => 'Shared weblink', 'lnk_url' => 'https://example.test/',
                ];
                (new WeblinksService($db))->save('');
                $saved = $db->queryPrepared(
                    'SELECT lnk_cat_id FROM ' . TBL_LINKS . ' WHERE lnk_name = ?',
                    ['Shared weblink']
                )->fetchColumn();
            } else {
                $values = [
                    'cat_uuid' => $category['cat_uuid'], 'dat_headline' => 'Shared event',
                    'event_participation_possible' => 0, 'dat_all_day' => 0, 'dat_max_members' => 0,
                    'event_from' => '2030-01-02', 'event_from_time' => '08:00',
                    'event_to' => '2030-01-02', 'event_to_time' => '09:00',
                ];
                $saved = (new EventSaveService($db))->saveData('', $values)->getValue('dat_cat_id');
            }
            $this->assertSame($category['cat_id'], (int)$saved);
        } finally {
            $_POST = $previousPost;
        }
    }

    /**
     * A forum form shows and selects its sole category on creation and on permitted edits.
     * @param bool $shared Whether the category is global or local to the child organization.
     * @dataProvider singleForumCategoryScopes
     */
    public function testChildForumShowsSingleCategory(bool $shared): void
    {
        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $childId = $fixture->createAndSaveOrganization('Child forum organization', 'forumchild', (int)$gCurrentOrgId)['org_id'];
        $fixture->seedDefaultPreferences($childId);
        $category = $fixture->createAndSaveCategory('Forum category', 'FOT', $shared ? 0 : $childId);
        $role = $fixture->createAndSaveRoleWithRights('Child forum administrators', $childId, ['rol_forum_admin' => 1]);
        $user = $fixture->createAndSaveUser('child-forum-admin', 'forum-admin@example.local');
        $fixture->assignUserToRole($user['usr_id'], $role['rol_id']);
        $admin = $this->loadUserInOrganization($user['usr_id'], $childId);

        $this->withCurrentUser($admin, $childId, true, function () use ($admin, $category, $db, $shared): void {
            $this->assertContains($category['cat_id'], $admin->getAllEditableCategories('FOT'));
            $this->assertSame([$category['cat_id']], $admin->getAllAssignableCategories('FOT'));

            $forum = new ForumPresenter();
            $forum->createCards();
            $menuProperty = new ReflectionProperty(ForumPresenter::class, 'menuNodePageFunctions');
            $items = $menuProperty->getValue($forum)->getAllItems();
            $this->assertArrayHasKey('menu_item_forum_topic_add', $items);
            $this->assertArrayHasKey('menu_item_forum_categories', $items);
            $presenter = new ForumTopicPresenter();
            $presenter->createEditForm();
            $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
            $this->assertSame([$category['cat_uuid']], array_column($elements['fot_cat_id']['values'], 'id'));
            $this->assertSame($category['cat_uuid'], $elements['fot_cat_id']['defaultValue']);

            $previousPost = $_POST;
            try {
                $_POST = [
                    'adm_csrf_token' => $elements['adm_csrf_token']['value'],
                    'fot_cat_id' => $elements['fot_cat_id']['defaultValue'],
                    'fot_title' => 'Child organization topic',
                    'fop_text' => 'A topic in the only assignable category',
                ];
                $uuid = (new ForumService($db))->saveTopic();
            } finally {
                $_POST = $previousPost;
            }
            $topic = new Topic($db);
            $this->assertTrue($topic->readDataByUuid($uuid));
            $this->assertSame($category['cat_id'], (int)$topic->getValue('fot_cat_id'));

            if (!$shared) {
                $presenter = new ForumTopicPresenter($uuid);
                $presenter->createEditForm();
                $controls = $presenter->getSmartyTemplate()->getTemplateVars('elements');
                $this->assertSame([$category['cat_uuid']], array_column($controls['fot_cat_id']['values'], 'id'));
                $this->assertSame($category['cat_uuid'], $controls['fot_cat_id']['defaultValue']);
            }
        });
    }

    /**
     * Provide child forums with one global or one local category.
     * @return array<string,array{bool}>
     */
    public static function singleForumCategoryScopes(): array
    {
        return ['global category' => [true], 'local category' => [false]];
    }

    /**
     * Offer and persist a global category when a child organization creates an ordinary role.
     */
    public function testChildRoleFormAllowsGlobalCategory(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $childId = $fixture->createAndSaveOrganization('Child organization', 'rolechild', (int)$GLOBALS['gCurrentOrgId'])['org_id'];
        $fixture->seedDefaultPreferences($childId);
        $shared = $fixture->createAndSaveCategory('Shared role category', 'ROL');
        $role = $fixture->createAndSaveRoleWithRights('Role managers', $childId, ['rol_assign_roles' => 1]);
        $user = $fixture->createAndSaveUser('child-role-manager', 'role-manager@example.local');
        $fixture->assignUserToRole($user['usr_id'], $role['rol_id']);
        $manager = $this->loadUserInOrganization($user['usr_id'], $childId);

        $this->withCurrentUser($manager, $childId, true, function () use ($db, $shared): void {
            $presenter = new GroupsRolesPresenter();
            $presenter->createEditForm();
            $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
            $this->assertContains($shared['cat_uuid'], array_column($elements['rol_cat_id']['values'], 'id'));
            $previousPost = $_POST;
            try {
                $_POST = [
                    'adm_csrf_token' => $elements['adm_csrf_token']['value'],
                    'rol_cat_id' => $shared['cat_uuid'],
                    'rol_name' => 'Shared group',
                ];
                (new RolesService($db))->save();
            } finally {
                $_POST = $previousPost;
            }
            $this->assertSame($shared['cat_id'], (int)$db->queryPrepared(
                'SELECT rol_cat_id FROM ' . TBL_ROLES . ' WHERE rol_name = ?',
                ['Shared group']
            )->fetchColumn());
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
     * Reject creating an ordinary group in the category reserved for event participation.
     */
    public function testCliGroupAddRejectsEventCategory(): void
    {
        $db = $this->getDatabase();
        $categoryIds = $GLOBALS['gCurrentUser']->getAllAssignableCategories('ROL_EVENT');
        $this->assertNotEmpty($categoryIds);
        try {
            CoreTasks::groupAdd(['Weekly meeting'], ['category' => (string)$categoryIds[0]]);
            $this->fail('A group must not be created in the event role category.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }
        $this->assertSame(0, (int)$db->queryPrepared(
            'SELECT COUNT(*) FROM ' . TBL_ROLES . ' WHERE rol_cat_id = ? AND rol_name = ?',
            [$categoryIds[0], 'Weekly meeting']
        )->fetchColumn());
    }

    /**
     * Reject moving an existing group to an event category without saving other changes.
     */
    public function testCliGroupUpdateRejectsEventCategory(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $local = $fixture->createAndSaveCategory('Local groups', 'ROL', (int)$GLOBALS['gCurrentOrgId']);
        $group = $fixture->createAndSaveRoleInCategory('Basketball', $local['cat_id']);
        $categoryIds = $GLOBALS['gCurrentUser']->getAllAssignableCategories('ROL_EVENT');
        $this->assertNotEmpty($categoryIds);
        $eventCategory = new Category($db, $categoryIds[0]);
        try {
            CoreTasks::groupUpdate([$group['rol_uuid']], ['category' => $eventCategory->getValue('cat_uuid'), 'name' => 'Team']);
            $this->fail('A group must not move to the event role category.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }
        $saved = new Role($db, $group['rol_id']);
        $this->assertSame($local['cat_id'], (int)$saved->getValue('rol_cat_id'));
        $this->assertSame('Basketball', $saved->getValue('rol_name'));
    }

    /**
     * Reject a group name already used in another category of the same organization.
     */
    public function testGroupNameMustBeUniqueAcrossLocalCategories(): void
    {
        global $gCurrentOrgId, $gCurrentSession;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $first = $fixture->createAndSaveCategory('First groups', 'ROL', (int)$gCurrentOrgId);
        $second = $fixture->createAndSaveCategory('Second groups', 'ROL', (int)$gCurrentOrgId);
        $fixture->createAndSaveRoleInCategory('Coaches', $first['cat_id']);

        $form = new FormPresenter('role_name_scope', 'sys-template-parts/form.filter.tpl');
        $form->addInput('rol_name', 'Name', '');
        $form->addSelectBox('rol_cat_id', 'Category', [[$second['cat_uuid'], $second['cat_name']]]);
        $gCurrentSession->addFormObject($form);
        $previousPost = $_POST;
        try {
            $_POST = ['adm_csrf_token' => $form->getCsrfToken(), 'rol_name' => 'coaches', 'rol_cat_id' => $second['cat_uuid']];
            $this->expectException(Exception::class);
            $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_ROLE_NAME_EXISTS_IN_ORGANIZATION'));
            (new RolesService($db))->save();
        } finally {
            $_POST = $previousPost;
        }
    }

    /**
     * Keep names independent for local groups, while a global group must be unique in both organizations.
     */
    public function testGlobalGroupNameConflictsWithAnotherOrganizationsLocalGroup(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $local = $fixture->createAndSaveCategory('Local groups', 'ROL', (int)$GLOBALS['gCurrentOrgId']);
        $otherOrg = $fixture->createAndSaveOrganization('Other group organization', 'othergroup');
        $foreign = $fixture->createAndSaveCategory('Other groups', 'ROL', $otherOrg['org_id']);
        $global = $fixture->createAndSaveCategory('Shared groups', 'ROL');
        $fixture->createAndSaveRoleInCategory('Coaches', $foreign['cat_id']);
        $first = $fixture->createAndSaveRoleInCategory('Coaches', $local['cat_id']);
        $this->assertGreaterThan(0, $first['rol_id']);
        $fixture->createAndSaveRoleInCategory('Only in other organization', $foreign['cat_id']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($GLOBALS['gL10n']->get('SYS_ROLE_NAME_EXISTS_IN_ORGANIZATION'));
        CoreTasks::groupAdd(['Only in other organization'], ['category' => $global['cat_uuid']]);
    }

    /**
     * Reject renaming a local group to a name already used by a global group.
     */
    public function testCliGroupUpdateRejectsANameUsedByAGlobalGroup(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $local = $fixture->createAndSaveCategory('Local groups', 'ROL', (int)$GLOBALS['gCurrentOrgId']);
        $global = $fixture->createAndSaveCategory('Shared groups', 'ROL');
        $localGroup = $fixture->createAndSaveRoleInCategory('Local coaches', $local['cat_id']);
        $fixture->createAndSaveRoleInCategory('Shared coaches', $global['cat_id']);

        try {
            CoreTasks::groupUpdate([$localGroup['rol_uuid']], ['name' => 'Shared coaches']);
            $this->fail('A local group must not take an existing global group name.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_ROLE_NAME_EXISTS_IN_ORGANIZATION', $exception->getTranslationId());
        }
        $this->assertSame('Local coaches', (new Role($db, $localGroup['rol_id']))->getValue('rol_name', 'database'));
    }

    /**
     * Save an allowed event role change even when a value is submitted for the disabled category control.
     * @param bool $includeCategory Whether the request also supplies an ordinary role category.
     * @dataProvider eventRoleSubmissions
     */
    public function testEditingAnEventRolePreservesItsCategory(bool $includeCategory): void
    {
        $db = $this->getDatabase();
        $categoryId = (int)$db->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . ' WHERE cat_name_intern = ? AND cat_org_id = ?',
            ['EVENTS', $GLOBALS['gCurrentOrgId']]
        )->fetchColumn();
        $this->assertGreaterThan(0, $categoryId);
        $fixture = new AdmidioTestFixture($db);
        $calendar = $fixture->createAndSaveCategory('Participation calendar', 'EVT', (int)$GLOBALS['gCurrentOrgId']);
        $role = new Role($db);
        $role->setType(Role::ROLE_EVENT);
        $role->setValue('rol_cat_id', $categoryId);
        $role->setValue('rol_name', 'Event participation role');
        $role->setValue('rol_view_memberships', Role::VIEW_ROLE_MEMBERS);
        $role->setValue('rol_leader_rights', 0);
        $role->save();

        $event = new Event($db);
        $event->setValue('dat_cat_id', $calendar['cat_id']);
        $event->setValue('dat_rol_id', $role->getValue('rol_id'));
        $event->setValue('dat_headline', 'Event with participation role');
        $event->setValue('dat_begin', '2030-05-01 09:00:00');
        $event->setValue('dat_end', '2030-05-01 10:00:00');
        $event->save();
        (new RolesRights($db, 'event_participation', (int)$event->getValue('dat_id')))
            ->saveRoles($GLOBALS['gCurrentUser']->getRoleMemberships());

        $presenter = new GroupsRolesPresenter();
        $presenter->createEditForm($role->getValue('rol_uuid'));
        $elements = $presenter->getSmartyTemplate()->getTemplateVars('elements');
        $this->assertSame(FormPresenter::FIELD_DISABLED, $elements['rol_cat_id']['property']);

        $previousPost = $_POST;
        try {
            $_POST = [
                'adm_csrf_token' => $elements['adm_csrf_token']['value'],
                'rol_name' => $role->getValue('rol_name'),
                'rol_leader_rights' => '1',
            ];
            if ($includeCategory) {
                $ordinaryCategory = $fixture->createAndSaveCategory('Ordinary roles', 'ROL', (int)$GLOBALS['gCurrentOrgId']);
                $_POST['rol_cat_id'] = $ordinaryCategory['cat_uuid'];
            }
            (new RolesService($db, $role->getValue('rol_uuid')))->save();
        } finally {
            $_POST = $previousPost;
        }

        $savedRole = new Role($db, $role->getValue('rol_id'));
        $this->assertSame(1, (int)$savedRole->getValue('rol_leader_rights'));
        $this->assertSame($categoryId, (int)$savedRole->getValue('rol_cat_id'));
    }

    /**
     * Provide the normal submission and a submission with a disabled control value.
     * @return array<string,array{bool}>
     */
    public static function eventRoleSubmissions(): array
    {
        return ['category omitted' => [false], 'category submitted' => [true]];
    }

    /**
     * Moving a child organization's item to a global category preserves its ownership and display.
     */
    public function testMovingInventoryItemToSharedCategoryPreservesOrganization(): void
    {
        global $gCurrentOrgId, $gCurrentUser;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $childId = (int)$gCurrentOrgId;
        $parentId = $fixture->createAndSaveOrganization('Inventory parent', 'invparent')['org_id'];
        $db->queryPrepared('UPDATE ' . TBL_ORGANIZATIONS . ' SET org_org_id_parent = NULL WHERE org_id = ?', [$parentId]);
        $db->queryPrepared('UPDATE ' . TBL_ORGANIZATIONS . ' SET org_org_id_parent = ? WHERE org_id = ?', [$parentId, $childId]);
        $local = $fixture->createAndSaveCategory('Local inventory category', 'IVT', $childId);
        $shared = $fixture->createAndSaveCategory('Shared inventory category', 'IVT');

        $this->withCurrentUser($gCurrentUser, $childId, true, function () use ($db, $local, $shared, $childId): void {
            $this->assertTrue($GLOBALS['gCurrentOrganization']->isChildOrganization());
            (new ItemService($db))->saveData(['INF-CATEGORY' => $local['cat_uuid'], 'INF-ITEMNAME' => 'Child inventory item']);
            $uuid = $db->queryPrepared(
                'SELECT ini_uuid FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_cat_id = ?',
                [$local['cat_id']]
            )->fetchColumn();
            $this->assertIsString($uuid);

            (new ItemService($db, $uuid))->saveData(['INF-CATEGORY' => $shared['cat_uuid']]);

            $row = $db->queryPrepared(
                'SELECT ini_org_id, ini_cat_id FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_uuid = ?',
                [$uuid]
            )->fetch();
            $this->assertSame($childId, (int)$row['ini_org_id']);
            $this->assertSame($shared['cat_id'], (int)$row['ini_cat_id']);

            foreach ([false, true] as $preload) {
                $items = new ItemsData($db, $childId);
                if ($preload) {
                    $items->preloadItemData([$uuid]);
                }
                $items->readItemData($uuid);
                $this->assertSame($shared['cat_uuid'], $items->getValue('CATEGORY', 'database'));
                $this->assertSame($shared['cat_name'], $items->getValue('CATEGORY'));
                $this->assertSame($shared['cat_name'], $items->getHtmlValue('CATEGORY', $shared['cat_uuid']));
            }
        });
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
