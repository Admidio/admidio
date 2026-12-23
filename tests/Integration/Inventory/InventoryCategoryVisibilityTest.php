<?php

namespace Admidio\Tests\Integration\Inventory;

use Admidio\Infrastructure\Exception;
use Admidio\Inventory\Service\InventoryAccessService;
use Admidio\Inventory\Service\ReservationService;
use Admidio\Inventory\ValueObjects\ItemsData;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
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
