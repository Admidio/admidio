<?php

namespace Admidio\Tests\Integration\Inventory;

use Admidio\Application\Navigation;
use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventSaveService;
use Admidio\Infrastructure\Exception;
use Admidio\Inventory\Entity\Reservation;
use Admidio\Inventory\Service\InventoryAccessService;
use Admidio\Inventory\Service\ReservationService;
use Admidio\Inventory\ValueObjects\ItemsData;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\EventFormPresenter;
use DateTimeImmutable;

/** Verify inventory category rights with real items, roles and memberships. */
final class InventoryCategoryVisibilityTest extends AdministratorTestCase
{
    use PermissionContext;

    /**
     * Verify the keeper and receiver queries for members with and without access and for administrators.
     */
    public function testProfileInventoryRespectsTheViewersCategoryRights(): void
    {
        global $gCurrentOrgId;

        [$publicUuid, $privateUuid, $keeperId, $receiverId] = $this->createInventoryFixture();
        $checkProfile = function (array $expected) use ($gCurrentOrgId, $keeperId, $receiverId): void {
            $items = new ItemsData($this->getDatabase(), $gCurrentOrgId);
            $items->readItemsByUser($keeperId);
            $this->assertEqualsCanonicalizing($expected, array_column($items->getItems(), 'ini_uuid'));
            $items->readItemsByUser($receiverId, ['LAST_RECEIVER']);
            $this->assertEqualsCanonicalizing($expected, array_column($items->getItems(), 'ini_uuid'));
        };

        $checkProfile([$publicUuid, $privateUuid]);
        $authorized = $this->loadUserInOrganization($keeperId, $gCurrentOrgId);
        $this->withCurrentUser($authorized, $gCurrentOrgId, true, fn () => $checkProfile([$publicUuid, $privateUuid]));
        $unauthorized = $this->loadUserInOrganization($receiverId, $gCurrentOrgId);
        $this->withCurrentUser($unauthorized, $gCurrentOrgId, true, fn () => $checkProfile([$publicUuid]));
    }

    /** Return the supported item loading paths. */
    public static function itemLoadingPaths(): array
    {
        return ['direct read' => [false], 'preloaded read' => [true]];
    }

    /**
     * Ensure an item outside the viewer's visible categories is denied by both loading paths.
     *
     * @dataProvider itemLoadingPaths
     * @param bool $preload Whether to preload both item records before reading them.
     */
    public function testItemCannotBeReadOutsideItsCategoryRoles(bool $preload): void
    {
        global $gCurrentOrgId, $gL10n;

        [$publicUuid, $privateUuid, , $receiverId] = $this->createInventoryFixture();
        $viewer = $this->loadUserInOrganization($receiverId, $gCurrentOrgId);
        $this->withCurrentUser($viewer, $gCurrentOrgId, true, function () use ($gCurrentOrgId, $gL10n, $publicUuid, $privateUuid, $preload): void {
            $items = new ItemsData($this->getDatabase(), $gCurrentOrgId);
            if ($preload) {
                $items->preloadItemData([$publicUuid, $privateUuid]);
            }
            $items->readItemData($publicUuid);
            $this->assertSame('Shared equipment', $items->getValue('ITEMNAME'));

            $this->expectException(Exception::class);
            $this->expectExceptionMessage($gL10n->get('SYS_NO_RIGHTS'));
            $items->readItemData($privateUuid);
        });
    }

    /** Verify that request rights also require visibility of the item being reserved. */
    public function testReservationRequiresCategoryVisibility(): void
    {
        global $gCurrentOrgId, $gL10n;

        [, $privateUuid, , $receiverId] = $this->createInventoryFixture();
        $items = new ItemsData($this->getDatabase(), $gCurrentOrgId);
        $items->readItemData($privateUuid);
        $itemId = $items->getItemId();
        $viewer = $this->loadUserInOrganization($receiverId, $gCurrentOrgId);
        $this->withCurrentUser($viewer, $gCurrentOrgId, true, function () use ($itemId, $gL10n): void {
            global $gSettingsManager;

            $gSettingsManager->set('inventory_reservations_enabled', '1');
            $gSettingsManager->set('inventory_reservation_requesters', 'members');
            $start = new DateTimeImmutable('tomorrow 09:00');

            $this->assertTrue(InventoryAccessService::canRequestReservation());
            $this->expectException(Exception::class);
            $this->expectExceptionMessage($gL10n->get('SYS_NO_RIGHTS'));
            (new ReservationService($this->getDatabase()))->request($itemId, $start, $start->modify('+1 hour'));
        });
    }

    /** Verify that the event editor cannot add an item in a hidden category. */
    public function testEventReservationRequiresCategoryVisibility(): void
    {
        global $gCurrentOrgId;

        [, $privateUuid, , $receiverId] = $this->createInventoryFixture();
        $items = new ItemsData($this->getDatabase(), $gCurrentOrgId);
        $items->readItemData($privateUuid);
        $event = $this->createReservationEvent();
        $viewer = $this->loadUserInOrganization($receiverId, $gCurrentOrgId);
        $this->withCurrentUser($viewer, $gCurrentOrgId, true, function () use ($items, $event): void {
            $this->assertTrue(InventoryAccessService::canRequestReservation());
            try {
                (new ReservationService($this->getDatabase()))->syncEventReservations(
                    (int) $event->getValue('dat_id'),
                    [$items->getItemId()],
                    new DateTimeImmutable('2030-08-20 10:00:00'),
                    new DateTimeImmutable('2030-08-20 12:00:00'),
                );
                $this->fail('An event editor must be denied access to new reservations for hidden items.');
            } catch (Exception $exception) {
                $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
            }
        });
    }

    /** Verify that the form hides restricted reservations and saving its selection leaves them intact. */
    public function testEventEditPreservesReservationsOutsideTheEditorsCategoryRoles(): void
    {
        global $gCurrentOrgId;

        [$publicUuid, $privateUuid, , $receiverId] = $this->createInventoryFixture();
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $editorRole = $fixture->createAndSaveRoleWithRights('Equipment event editors', $gCurrentOrgId, ['rol_events' => 1]);
        $fixture->assignUserToRole($receiverId, $editorRole['rol_id']);
        $event = $this->createReservationEvent();
        $eventId = (int) $event->getValue('dat_id');
        $eventUuid = (string) $event->getValue('dat_uuid');
        $items = new ItemsData($db, $gCurrentOrgId);
        $items->readItemData($publicUuid);
        $publicId = $items->getItemId();
        $items->readItemData($privateUuid);
        $privateId = $items->getItemId();
        $start = new DateTimeImmutable('2030-08-20 10:00:00');
        $end = new DateTimeImmutable('2030-08-20 12:00:00');
        $service = new ReservationService($db);
        $service->syncEventReservations($eventId, [$publicId, $privateId], $start, $end);

        $readReservations = fn (): array => $db->queryPrepared(
            'SELECT ivr_id, ivr_begin, ivr_end, ivr_status FROM ' . TBL_INVENTORY_RESERVATIONS . '
              WHERE ivr_dat_id = ? ORDER BY ivr_ini_id',
            [$eventId],
        )->fetchAll();
        $before = $readReservations();
        $editor = $this->loadUserInOrganization($receiverId, $gCurrentOrgId);
        $this->withCurrentUser($editor, $gCurrentOrgId, true, function () use ($db, $event, $eventUuid, $publicId): void {
            global $gCurrentSession, $gNavigation;

            $previousSession = $gCurrentSession;
            $previousNavigation = $gNavigation ?? null;
            try {
                $gCurrentSession = new Session($db, COOKIE_PREFIX);
                $gNavigation = new Navigation();
                $presenter = new EventFormPresenter();
                $presenter->createEditForm($eventUuid);
                $smarty = $presenter->getSmartyTemplate();
                $this->assertSame([['id' => $publicId, 'name' => 'Shared equipment']], $smarty->getTemplateVars('eventInventoryReservationItems'));
                $this->assertSame([['itemId' => $publicId]], $smarty->getTemplateVars('eventInventoryReservationRows'));
                $status = $presenter->getReservationStatusData($eventUuid, 'this', 1, 0, 25, 'Restricted equipment', -1, 'desc');
                $this->assertSame(1, $status['recordsTotal']);
                $this->assertSame(0, $status['recordsFiltered']);
                $this->assertSame([], $status['data']);
            } finally {
                $gCurrentSession = $previousSession;
                $gNavigation = $previousNavigation;
            }
            (new EventSaveService($db))->saveData($eventUuid, [
                'dat_headline' => 'Updated event with inventory reservations',
                'dat_location' => '', 'dat_all_day' => '0',
                'event_from' => '2030-08-21', 'event_from_time' => '10:00',
                'event_to' => '2030-08-21', 'event_to_time' => '12:00',
                'cat_uuid' => $event->getValue('cat_uuid'), 'dat_max_members' => 0,
                'event_participation_possible' => 0, 'event_deadline' => '', 'event_deadline_time' => '',
                'event_inventory_items' => [''],
            ]);
        });

        $after = $readReservations();
        $this->assertCount(2, $after);
        $this->assertSame(Reservation::STATUS_CANCELLED, $after[0]['ivr_status']);
        $this->assertSame($before[1], $after[1]);
    }

    /** Create an event and enable manual reservation requests for signed-in members. */
    private function createReservationEvent(): Event
    {
        global $gCurrentOrgId, $gSettingsManager;

        $gSettingsManager->set('inventory_reservations_enabled', '1');
        $gSettingsManager->set('inventory_reservations_events_enabled', '1');
        $gSettingsManager->set('inventory_reservation_requesters', 'members');
        $gSettingsManager->set('inventory_reservation_approval', 'manual');
        $category = (new AdmidioTestFixture($this->getDatabase()))->createAndSaveCategory('Equipment events', 'EVT', $gCurrentOrgId);
        $event = new Event($this->getDatabase());
        $event->setValue('dat_cat_id', $category['cat_id']);
        $event->setValue('dat_headline', 'Event with inventory reservations');
        $event->setValue('dat_begin', '2030-08-20 10:00:00');
        $event->setValue('dat_end', '2030-08-20 12:00:00');
        $event->save();

        return $event;
    }

    /**
     * Create two items assigned to the same keeper and receiver, with one category restricted to the keeper's role.
     *
     * @return array{string, string, int, int} Public UUID, restricted UUID, keeper ID and receiver ID.
     */
    private function createInventoryFixture(): array
    {
        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $public = $fixture->createAndSaveCategory('Shared equipment', 'IVT', $gCurrentOrgId);
        $private = $fixture->createAndSaveCategory('Restricted equipment', 'IVT', $gCurrentOrgId);
        $role = $fixture->createAndSaveRole('Equipment team', $gCurrentOrgId);
        $keeper = $fixture->createAndSaveUser('category_keeper', 'category-keeper@example.local');
        $receiver = $fixture->createAndSaveUser('category_receiver', 'category-receiver@example.local');
        $fixture->assignUserToRole($keeper['usr_id'], $role['rol_id']);
        (new RolesRights($db, 'category_view', $private['cat_id']))->saveRoles([$role['rol_id']]);

        $uuids = [];
        foreach ([$public, $private] as $category) {
            $items = new ItemsData($db, $gCurrentOrgId);
            $items->readItemData();
            $items->createNewItem($category['cat_uuid']);
            $items->setValue('ITEMNAME', $category['cat_name']);
            $items->setValue('KEEPER', (string) $keeper['usr_id']);
            $items->setValue('LAST_RECEIVER', (string) $receiver['usr_id']);
            $items->setValue('BORROW_DATE', '2020-02-14');
            $items->saveItemData();
            $uuids[] = $db->queryPrepared(
                'SELECT ini_uuid FROM ' . TBL_INVENTORY_ITEMS . ' WHERE ini_id = ?',
                [$items->getItemId()],
            )->fetchColumn();
        }

        return [$uuids[0], $uuids[1], $keeper['usr_id'], $receiver['usr_id']];
    }
}
