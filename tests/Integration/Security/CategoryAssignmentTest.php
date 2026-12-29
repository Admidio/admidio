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
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\ForumTopicPresenter;
use Admidio\Weblinks\Service\WeblinksService;
use ReflectionProperty;

/**
 * Verify that category authorization is enforced against current data.
 */
class CategoryAssignmentTest extends AdministratorTestCase
{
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
