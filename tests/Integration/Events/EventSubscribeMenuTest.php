<?php
/**
 * Presenter tests for the public event subscription menu item.
 *
 * The access tests decide whether a view is public. These tests verify that the actual event
 * view adds the public webcal link only for public views and otherwise offers token based feeds
 * to signed-in members.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Application\Navigation;
use Admidio\Organizations\Entity\Organization;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\EventListPresenter;
use Admidio\Users\Entity\User;

/**
 * Presenter tests for the public event subscription menu wiring.
 */
class EventSubscribeMenuTest extends DatabaseTestCase
{
    use PermissionContext;

    private array $previousGlobals = array();

    /**
     * Provide the session, navigation and cookie globals the presenter expects.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        foreach (array('gCurrentSession', 'gNavigation', 'gSetCookieForDomain') as $name) {
            $exists = array_key_exists($name, $GLOBALS);
            $this->previousGlobals[$name] = array($exists, $exists ? $GLOBALS[$name] : null);
        }

        $GLOBALS['gCurrentSession'] = new Session($this->getDatabase(), COOKIE_PREFIX);
        $GLOBALS['gNavigation'] = new Navigation();
        $GLOBALS['gSetCookieForDomain'] = false;
    }

    /**
     * Restore the globals replaced for the presenter.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->previousGlobals as $name => [$exists, $value]) {
            unset($GLOBALS[$name]);
            if ($exists) {
                $GLOBALS[$name] = $value;
            }
        }

        parent::tearDown();
    }

    /**
     * Create an organization with the default preferences and the requested event settings.
     *
     * @param AdmidioTestFixture $fixture Test fixture helper.
     * @param int $moduleAccess Value for events_module_enabled.
     * @param bool $exportEnabled Value for events_ical_export_enabled.
     * @return array{0: array, 1: Organization} Fixture data and loaded organization.
     */
    private function createOrganization(
        AdmidioTestFixture $fixture,
        int $moduleAccess,
        bool $exportEnabled
    ): array {
        $org = $fixture->createAndSaveOrganization('Subscribe Menu', 'submenu');
        $fixture->seedDefaultPreferences($org['org_id']);
        $organization = new Organization($this->getDatabase(), $org['org_id']);
        $settings = $organization->getSettingsManager();
        $settings->set('events_module_enabled', (string)$moduleAccess);
        $settings->set('events_ical_export_enabled', $exportEnabled ? '1' : '0');

        return array($org, $organization);
    }

    /**
     * Create a signed-in member with the given roles.
     *
     * @param AdmidioTestFixture $fixture Test fixture helper.
     * @param int $orgId Organization ID.
     * @param array<int,int> $roleIds Roles the member should belong to.
     * @return User Member in the organization context.
     */
    private function createMember(AdmidioTestFixture $fixture, int $orgId, array $roleIds): User
    {
        $user = $fixture->createAndSaveUser(
            'submenu' . $orgId,
            'submenu' . $orgId . '@example.local'
        );
        foreach ($roleIds as $roleId) {
            $fixture->assignUserToRole($user['usr_id'], $roleId);
        }

        return $this->loadUserInOrganization($user['usr_id'], $orgId);
    }

    /**
     * Build the event list presenter for the given view and capture its page function menu items.
     *
     * @param int $orgId Organization ID.
     * @param User $visitor Current guest or member.
     * @param bool $loggedIn Whether the visitor counts as signed in.
     * @param string $categoryUuid Selected calendar UUID, or empty for the aggregate view.
     * @param string $dateFrom Start of the selected date range.
     * @param string $dateTo End of the selected date range.
     * @return array<string,array{name: string,url: string,icon: string}> Captured menu items by ID.
     */
    private function captureMenu(
        int $orgId,
        User $visitor,
        bool $loggedIn,
        string $categoryUuid = '',
        string $dateFrom = '',
        string $dateTo = ''
    ): array {
        return $this->withCurrentUser($visitor, $orgId, $loggedIn, function () use (
            $categoryUuid,
            $dateFrom,
            $dateTo
        ): array {
            $presenter = new class('') extends EventListPresenter {
                public array $capturedMenuItems = array();

                /**
                 * Capture each page function item instead of building the complete page menu.
                 *
                 * @param string $id ID of the menu item.
                 * @param string $name Translated menu label.
                 * @param string $url Target URL of the menu item.
                 * @param string $icon Icon class of the menu item.
                 * @param string $parentMenuItemId Optional parent menu item ID.
                 * @param int $badgeCount Optional badge count.
                 * @param string $description Optional menu description.
                 * @return void
                 */
                public function addPageFunctionsMenuItem(
                    string $id,
                    string $name,
                    string $url,
                    string $icon,
                    string $parentMenuItemId = '',
                    int $badgeCount = 0,
                    string $description = ''
                ): void {
                    $this->capturedMenuItems[$id] = array(
                        'name' => $name,
                        'url' => $url,
                        'icon' => $icon
                    );
                }
            };
            $presenter->createCards('actual', 0, $categoryUuid, '', 'all', $dateFrom, $dateTo);

            return $presenter->capturedMenuItems;
        });
    }

    /**
     * Return public event views that must offer the webcal subscription link.
     *
     * @return array<string,array{0: bool}> Whether the public calendar is selected explicitly.
     */
    public static function publicViewCases(): array
    {
        return array(
            'public aggregate view' => array(false),
            'selected public calendar' => array(true)
        );
    }

    /**
     * Verify a guest with a public event view receives a webcal subscription menu item.
     *
     * @param bool $selectPublicCalendar Whether the public calendar is selected instead of the aggregate view.
     * @dataProvider publicViewCases
     * @testdox A public event view offers the webcal subscription link with the selected filters
     */
    public function testPublicViewAddsSubscribeMenuWithWebcalUrl(bool $selectPublicCalendar): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org] = $this->createOrganization($fixture, 1, true);
        $public = $fixture->createAndSaveCategory('Public Calendar', 'EVT', $org['org_id']);
        $visitor = $this->withOrganization($org['org_id'], fn () => new User($this->getDatabase()));

        $menu = $this->captureMenu(
            $org['org_id'],
            $visitor,
            false,
            $selectPublicCalendar ? $public['cat_uuid'] : '',
            '2030-01-01',
            '2030-02-01'
        );

        $this->assertArrayHasKey('menu_item_event_subscribe', $menu);
        $this->assertArrayNotHasKey('menu_item_event_calendar_feeds', $menu);

        $url = $menu['menu_item_event_subscribe']['url'];
        $this->assertStringStartsWith('webcal://', $url);
        $parts = parse_url('https://' . substr($url, strlen('webcal://')));
        $this->assertIsArray($parts);
        $this->assertSame('/modules/events.php', $parts['path']);

        parse_str($parts['query'] ?? '', $query);
        $this->assertSame('subscribe', $query['mode']);
        if ($selectPublicCalendar) {
            $this->assertSame($public['cat_uuid'], $query['cat_uuid']);
        } else {
            $this->assertArrayNotHasKey('cat_uuid', $query);
        }
        $this->assertSame('2030-01-01', $query['date_from']);
        $this->assertSame('2030-02-01', $query['date_to']);
    }

    /**
     * Return module and visibility combinations that require token based feeds.
     *
     * @return array<string,array{0: int, 1: bool}> Module access mode and whether the member sees a private calendar.
     */
    public static function tokenFeedCases(): array
    {
        return array(
            'member sees a private calendar in the aggregate view' => array(1, true),
            'members-only module does not offer the public subscription' => array(2, false)
        );
    }

    /**
     * Verify non-public views hide the subscribe link and offer token feeds instead.
     *
     * @param int $moduleAccess Configured events module access mode.
     * @param bool $hasPrivateCategory Whether the member sees a restricted private calendar.
     * @dataProvider tokenFeedCases
     * @testdox Non-public views hide the subscribe link and offer token based feeds to members
     */
    public function testNonPublicViewOffersTokenFeedsInsteadOfSubscribe(int $moduleAccess, bool $hasPrivateCategory): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org] = $this->createOrganization($fixture, $moduleAccess, true);
        $fixture->createAndSaveCategory('Public Calendar', 'EVT', $org['org_id']);
        $memberRole = $fixture->createAndSaveRole('Subscribe Members', $org['org_id']);
        $roleIds = array($memberRole['rol_id']);

        if ($hasPrivateCategory) {
            $private = $fixture->createAndSaveCategory('Private Calendar', 'EVT', $org['org_id']);
            $privateRole = $fixture->createAndSaveRole('Private Calendar Readers', $org['org_id']);
            (new RolesRights($this->getDatabase(), 'category_view', $private['cat_id']))
                ->saveRoles(array($privateRole['rol_id']));
            $roleIds[] = $privateRole['rol_id'];
        }

        $member = $this->createMember($fixture, $org['org_id'], $roleIds);
        $menu = $this->captureMenu($org['org_id'], $member, true);

        $this->assertArrayNotHasKey('menu_item_event_subscribe', $menu);
        $this->assertArrayHasKey('menu_item_event_calendar_feeds', $menu);
        $this->assertStringContainsString(
            '/modules/profile/calendar_feeds.php',
            $menu['menu_item_event_calendar_feeds']['url']
        );
    }

    /**
     * Return member views that would otherwise offer subscribe or token feed menu items.
     *
     * @return array<string,array{0: bool}> Whether the member also sees a private calendar.
     */
    public static function disabledExportCases(): array
    {
        return array(
            'public view would offer the subscribe link' => array(false),
            'mixed view would offer token feeds' => array(true)
        );
    }

    /**
     * Verify disabled iCal export hides both the public subscription and token feed menu items.
     *
     * @param bool $hasPrivateCategory Whether the member also sees a restricted private calendar.
     * @dataProvider disabledExportCases
     * @testdox Disabled iCal export hides both public subscription and token feeds
     */
    public function testDisabledICalExportHidesSubscriptionMenuItems(bool $hasPrivateCategory): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org] = $this->createOrganization($fixture, 1, false);
        $fixture->createAndSaveCategory('Public Calendar', 'EVT', $org['org_id']);
        $memberRole = $fixture->createAndSaveRole('Subscribe Members', $org['org_id']);
        $roleIds = array($memberRole['rol_id']);

        if ($hasPrivateCategory) {
            $private = $fixture->createAndSaveCategory('Private Calendar', 'EVT', $org['org_id']);
            $privateRole = $fixture->createAndSaveRole('Private Calendar Readers', $org['org_id']);
            (new RolesRights($this->getDatabase(), 'category_view', $private['cat_id']))
                ->saveRoles(array($privateRole['rol_id']));
            $roleIds[] = $privateRole['rol_id'];
        }

        $member = $this->createMember($fixture, $org['org_id'], $roleIds);
        $menu = $this->captureMenu($org['org_id'], $member, true);

        $this->assertArrayNotHasKey('menu_item_event_subscribe', $menu);
        $this->assertArrayNotHasKey('menu_item_event_calendar_feeds', $menu);
    }
}
