<?php
/**
 * Access tests for the token-free public event subscription.
 *
 * The link is only offered when the events module is public and every calendar in the selected
 * view is public as well. These tests use real organization settings, users and category role
 * rights so that the database visibility rules are part of the decision.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Events\Service\EventSubscribeAccess;
use Admidio\Organizations\Entity\Organization;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;

/**
 * Database backed tests for the public event subscription access decision.
 */
class EventSubscribeAccessTest extends DatabaseTestCase
{
    use PermissionContext;

    /**
     * Create an organization with the default preferences and the requested events module access.
     *
     * @param AdmidioTestFixture $fixture Test fixture helper.
     * @param int $moduleAccess Value for events_module_enabled.
     * @param string $name Organization long name.
     * @param string $shortName Organization short name.
     * @return array{0: array, 1: Organization} Fixture data and loaded organization.
     */
    private function createOrganization(
        AdmidioTestFixture $fixture,
        int $moduleAccess,
        string $name = 'Subscribe Access',
        string $shortName = 'subaccess'
    ): array {
        $org = $fixture->createAndSaveOrganization($name, $shortName);
        $fixture->seedDefaultPreferences($org['org_id']);
        $organization = new Organization($this->getDatabase(), $org['org_id']);
        $organization->getSettingsManager()->set('events_module_enabled', (string)$moduleAccess);

        return array($org, $organization);
    }

    /**
     * Create a guest or a signed-in member of the organization with the given roles.
     *
     * @param AdmidioTestFixture $fixture Test fixture helper.
     * @param int $orgId Organization the visitor belongs to.
     * @param bool $loggedIn Whether a member account should be created instead of a guest.
     * @param array<int,int> $roleIds Roles the member should belong to.
     * @return User Visitor in the organization context.
     */
    private function createVisitor(
        AdmidioTestFixture $fixture,
        int $orgId,
        bool $loggedIn,
        array $roleIds = array()
    ): User {
        if (!$loggedIn) {
            return $this->withOrganization($orgId, fn () => new User($this->getDatabase()));
        }

        $user = $fixture->createAndSaveUser(
            'subscriber' . $orgId,
            'subscriber' . $orgId . '@example.local'
        );
        foreach ($roleIds as $roleId) {
            $fixture->assignUserToRole($user['usr_id'], $roleId);
        }

        return $this->loadUserInOrganization($user['usr_id'], $orgId);
    }

    /**
     * Evaluate the access decision in the visitor's organization and login context.
     *
     * @param bool $expected Expected decision.
     * @param int $orgId Organization ID.
     * @param Organization $organization Organization with the events module settings.
     * @param User $visitor Current guest or member.
     * @param bool $loggedIn Whether the visitor counts as signed in.
     * @param string $categoryUuid Selected calendar UUID, or empty for the aggregate view.
     * @return void
     */
    private function assertPublicSubscription(
        bool $expected,
        int $orgId,
        Organization $organization,
        User $visitor,
        bool $loggedIn,
        string $categoryUuid
    ): void {
        $database = $this->getDatabase();
        $this->withCurrentUser($visitor, $orgId, $loggedIn, function () use (
            $expected,
            $database,
            $organization,
            $categoryUuid
        ): void {
            $this->assertSame(
                $expected,
                EventSubscribeAccess::isPublicSubscription(
                    $database,
                    $organization,
                    $GLOBALS['gCurrentUser'],
                    $categoryUuid
                )
            );
        });
    }

    /**
     * Return the module access modes combined with guest and member visitors.
     *
     * @return array<string,array{0: int, 1: bool, 2: bool}> Module access mode, login state and expected decision.
     */
    public static function moduleAccessCases(): array
    {
        return array(
            'disabled module for guest' => array(0, false, false),
            'disabled module for member' => array(0, true, false),
            'members-only module for guest' => array(2, false, false),
            'members-only module for member' => array(2, true, false),
            'public module for guest' => array(1, false, true),
            'public module for member' => array(1, true, true)
        );
    }

    /**
     * Verify the subscription is only offered for a publicly accessible events module.
     *
     * @param int $moduleAccess Configured events module access mode.
     * @param bool $loggedIn Whether the visitor is a signed-in member.
     * @param bool $expected Expected public subscription decision.
     * @dataProvider moduleAccessCases
     * @testdox Public subscription requires events module access for guests
     */
    public function testModuleAccessControlsPublicSubscription(
        int $moduleAccess,
        bool $loggedIn,
        bool $expected
    ): void {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org, $organization] = $this->createOrganization($fixture, $moduleAccess);
        $fixture->createAndSaveCategory('Public Calendar', 'EVT', $org['org_id']);
        $memberRole = $fixture->createAndSaveRole('Subscribe Members', $org['org_id']);
        $visitor = $this->createVisitor(
            $fixture,
            $org['org_id'],
            $loggedIn,
            array($memberRole['rol_id'])
        );

        $this->assertPublicSubscription($expected, $org['org_id'], $organization, $visitor, $loggedIn, '');
    }

    /**
     * Return selected public and private calendar cases for guests and members.
     *
     * @return array<string,array{0: string, 1: bool, 2: bool, 3: bool}> Selection, login state, private role membership and expected decision.
     */
    public static function selectedCategoryCases(): array
    {
        return array(
            'public calendar for guest' => array('public', false, false, true),
            'public calendar for member' => array('public', true, false, true),
            'public calendar for member with private calendar right' => array('public', true, true, true),
            'private calendar for guest' => array('private', false, false, false),
            'private calendar for member with access' => array('private', true, true, false),
            'private calendar for member without access' => array('private', true, false, false)
        );
    }

    /**
     * Verify a selected calendar must be visible and must not have category view restrictions.
     *
     * @param string $selection Calendar key to select ("public" or "private").
     * @param bool $loggedIn Whether the visitor is a signed-in member.
     * @param bool $memberHasPrivateRole Whether the member may view the private calendar.
     * @param bool $expected Expected public subscription decision.
     * @dataProvider selectedCategoryCases
     * @testdox A selected calendar is only public without category view restrictions
     */
    public function testSelectedCalendarMustBeVisibleAndPublic(
        string $selection,
        bool $loggedIn,
        bool $memberHasPrivateRole,
        bool $expected
    ): void {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org, $organization] = $this->createOrganization($fixture, 1);
        $public = $fixture->createAndSaveCategory('Public Calendar', 'EVT', $org['org_id']);
        $private = $fixture->createAndSaveCategory('Private Calendar', 'EVT', $org['org_id']);
        $memberRole = $fixture->createAndSaveRole('Subscribe Members', $org['org_id']);
        $privateRole = $fixture->createAndSaveRole('Private Calendar Readers', $org['org_id']);
        (new RolesRights($this->getDatabase(), 'category_view', $private['cat_id']))
            ->saveRoles(array($privateRole['rol_id']));

        $roleIds = array($memberRole['rol_id']);
        if ($memberHasPrivateRole) {
            $roleIds[] = $privateRole['rol_id'];
        }
        $visitor = $this->createVisitor($fixture, $org['org_id'], $loggedIn, $roleIds);
        $categoryUuid = $selection === 'public' ? $public['cat_uuid'] : $private['cat_uuid'];

        $this->assertPublicSubscription(
            $expected,
            $org['org_id'],
            $organization,
            $visitor,
            $loggedIn,
            $categoryUuid
        );
    }

    /**
     * Return aggregate views with public and mixed category visibility.
     *
     * @return array<string,array{0: bool, 1: bool, 2: bool, 3: bool}> Private category presence, login state, private role membership and expected decision.
     */
    public static function aggregateViewCases(): array
    {
        return array(
            'public view for guest' => array(false, false, false, true),
            'public view for member' => array(false, true, false, true),
            'mixed view for guest' => array(true, false, false, true),
            'mixed view for member with private access' => array(true, true, true, false),
            'mixed view for member without private access' => array(true, true, false, true)
        );
    }

    /**
     * Verify the aggregate subscription only considers event calendars visible to the visitor.
     *
     * @param bool $hasPrivateCategory Whether the organization has a restricted event calendar.
     * @param bool $loggedIn Whether the visitor is a signed-in member.
     * @param bool $memberHasPrivateRole Whether the member may view the private calendar.
     * @param bool $expected Expected public subscription decision.
     * @dataProvider aggregateViewCases
     * @testdox The aggregate view only counts calendars visible to the current visitor
     */
    public function testAggregateViewUsesVisibleCalendars(
        bool $hasPrivateCategory,
        bool $loggedIn,
        bool $memberHasPrivateRole,
        bool $expected
    ): void {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org, $organization] = $this->createOrganization($fixture, 1);
        $fixture->createAndSaveCategory('Public Calendar', 'EVT', $org['org_id']);
        $memberRole = $fixture->createAndSaveRole('Subscribe Members', $org['org_id']);
        $privateRole = $fixture->createAndSaveRole('Private Calendar Readers', $org['org_id']);
        if ($hasPrivateCategory) {
            $private = $fixture->createAndSaveCategory('Private Calendar', 'EVT', $org['org_id']);
            (new RolesRights($this->getDatabase(), 'category_view', $private['cat_id']))
                ->saveRoles(array($privateRole['rol_id']));
        }

        $roleIds = array($memberRole['rol_id']);
        if ($memberHasPrivateRole) {
            $roleIds[] = $privateRole['rol_id'];
        }
        $visitor = $this->createVisitor($fixture, $org['org_id'], $loggedIn, $roleIds);

        $this->assertPublicSubscription($expected, $org['org_id'], $organization, $visitor, $loggedIn, '');
    }

    /**
     * Verify the aggregate rights check uses one query for all visible calendars.
     *
     * @testdox Public aggregate view checks all category rights with a constant number of queries
     */
    public function testPublicAggregateViewUsesConstantQueryCount(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org, $organization] = $this->createOrganization($fixture, 1);
        $fixture->createAndSaveCategory('Public Calendar One', 'EVT', $org['org_id']);
        $fixture->createAndSaveCategory('Public Calendar Two', 'EVT', $org['org_id']);
        $fixture->createAndSaveCategory('Public Calendar Three', 'EVT', $org['org_id']);
        $fixture->createAndSaveCategory('Public Calendar Four', 'EVT', $org['org_id']);
        $visitor = $this->createVisitor($fixture, $org['org_id'], false);
        $database = $this->getDatabase();
        $logger = $GLOBALS['gLogger'];

        $this->withCurrentUser($visitor, $org['org_id'], false, function () use (
            $database,
            $organization,
            $logger
        ): void {
            $logger->resetQueryCount();
            $result = EventSubscribeAccess::isPublicSubscription(
                $database,
                $organization,
                $GLOBALS['gCurrentUser'],
                ''
            );

            $this->assertTrue($result);
            $this->assertSame(2, $logger->getQueryCount());
        });
    }

    /**
     * Verify an empty aggregate view does not offer the public subscription.
     *
     * @testdox An empty aggregate view does not offer a public subscription
     */
    public function testEmptyAggregateViewIsNotPublic(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org, $organization] = $this->createOrganization($fixture, 1);
        $memberRole = $fixture->createAndSaveRole('Subscribe Members', $org['org_id']);

        foreach (array(false, true) as $loggedIn) {
            $visitor = $this->createVisitor(
                $fixture,
                $org['org_id'],
                $loggedIn,
                array($memberRole['rol_id'])
            );
            $this->assertPublicSubscription(false, $org['org_id'], $organization, $visitor, $loggedIn, '');
        }
    }

    /**
     * Verify selected calendar UUIDs are resolved against the visible event calendars.
     *
     * @testdox Unknown, foreign and non-event calendars cannot be selected for the public subscription
     */
    public function testSelectedCalendarMustBelongToVisibleEventCalendars(): void
    {
        $fixture = new AdmidioTestFixture($this->getDatabase());
        [$org, $organization] = $this->createOrganization($fixture, 1);
        $public = $fixture->createAndSaveCategory('Public Calendar', 'EVT', $org['org_id']);
        $announcement = $fixture->createAndSaveCategory('Public Announcements', 'ANN', $org['org_id']);
        [$otherOrg] = $this->createOrganization($fixture, 1, 'Other Subscribe Org', 'subother');
        $foreign = $fixture->createAndSaveCategory('Other Public Calendar', 'EVT', $otherOrg['org_id']);
        $visitor = $this->createVisitor($fixture, $org['org_id'], false);

        $this->assertPublicSubscription(true, $org['org_id'], $organization, $visitor, false, $public['cat_uuid']);
        $this->assertPublicSubscription(false, $org['org_id'], $organization, $visitor, false, $announcement['cat_uuid']);
        $this->assertPublicSubscription(false, $org['org_id'], $organization, $visitor, false, $foreign['cat_uuid']);
        $this->assertPublicSubscription(
            false,
            $org['org_id'],
            $organization,
            $visitor,
            false,
            '00000000-0000-4000-8000-000000000000'
        );
        $this->assertPublicSubscription(false, $org['org_id'], $organization, $visitor, false, 'not-a-uuid');
    }
}
