<?php
/**
 * Event Manage Rights Tests
 *
 * Tests Event::canManageEvent(), the single check that decides who may see and edit the
 * participation comments of an event with comment privacy. The method decides for a given user,
 * so that the change history can judge the user whose history is shown instead of the current one.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventChangelog;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;

class EventManageRightsTest extends AdministratorTestCase
{
    use PermissionContext;

    private User $administrator;
    private User $creator;
    private User $eventAdministrator;
    private User $leader;
    private User $member;
    private User $outsider;
    private Event $event;

    /**
     * Returns a fixture helper that works on the database of the test.
     * @return AdmidioTestFixture The fixture helper.
     */
    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

    /**
     * Creates an event with comment privacy and the users whose rights to manage it are tested:
     * an event administrator, the creator, a leader and a plain member of the participation role,
     * and a user without any relation to the event.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        global $gCurrentOrgId;

        $db = $this->getDatabase();
        $fixture = $this->getFixture();
        $orgId = (int)$gCurrentOrgId;

        // The administrator of the test installation, as a user object for the explicit checks.
        $this->administrator = $GLOBALS['gCurrentUser'];

        // An event administrator: a member of a role with the events right.
        $managerRole = $fixture->createAndSaveRoleWithRights('Event Managers', $orgId, array('rol_events' => 1));
        $manager = $fixture->createAndSaveUser('event-manager', 'event-manager@example.local');
        $fixture->assignUserToRole($manager['usr_id'], $managerRole['rol_id']);
        $this->eventAdministrator = $this->loadUserInOrganization($manager['usr_id'], $orgId);

        // The creator of the event: allowed to edit the category of the event, but not an event
        // administrator, so that the creator branch of Event::isEditable() is exercised.
        $eventCategoryId = (int)$db->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . ' WHERE cat_type = ? AND cat_org_id = ? ORDER BY cat_id',
            array('EVT', $orgId)
        )->fetchColumn();
        $editorRole = $fixture->createAndSaveRole('Category Editors', $orgId);
        (new RolesRights($db, 'category_edit', $eventCategoryId))->addRoles(array($editorRole['rol_id']));
        $creator = $fixture->createAndSaveUser('event-creator', 'event-creator@example.local');
        $fixture->assignUserToRole($creator['usr_id'], $editorRole['rol_id']);
        $this->creator = $this->loadUserInOrganization($creator['usr_id'], $orgId);
        $this->assertFalse($this->creator->isAdministratorEvents());

        // The event of the creator, with a participation role and the privacy flag enabled.
        $eventRoleCategoryId = (int)$db->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . " WHERE cat_name_intern = 'EVENTS' AND cat_org_id = ?",
            array($orgId)
        )->fetchColumn();

        $this->event = $this->withCurrentUser($this->creator, $orgId, true, function () use ($db, $eventCategoryId, $eventRoleCategoryId) {
            $event = new Event($db);
            $event->setValue('dat_cat_id', $eventCategoryId);
            $event->setValue('dat_headline', 'Manage rights event');
            $event->setValue('dat_begin', DATE_NOW . ' 09:00:00');
            $event->setValue('dat_end', DATE_NOW . ' 17:00:00');
            $event->setValue('dat_allow_comments', 1);
            $event->setValue('dat_comment_privacy', 1);
            $event->save();

            $role = new Role($db);
            $role->saveChangesWithoutRights();
            $role->setType(Role::ROLE_EVENT);
            $role->setValue('rol_cat_id', $eventRoleCategoryId);
            $role->setValue('rol_name', 'Manage rights participants');
            $role->save();

            $event->setValue('dat_rol_id', (int)$role->getValue('rol_id'));
            $event->save();

            return $event;
        });

        // A leader and a plain member of the participation role, and a user without any relation
        // to the event.
        $leader = $fixture->createAndSaveUser('event-leader', 'event-leader@example.local');
        $fixture->assignUserToRolePeriod($leader['usr_id'], (int)$this->event->getValue('dat_rol_id'), DATE_NOW, DATE_MAX, true);
        $this->leader = $this->loadUserInOrganization($leader['usr_id'], $orgId);

        $member = $fixture->createAndSaveUser('event-member', 'event-member@example.local');
        $fixture->assignUserToRole($member['usr_id'], (int)$this->event->getValue('dat_rol_id'));
        $this->member = $this->loadUserInOrganization($member['usr_id'], $orgId);

        $outsider = $fixture->createAndSaveUser('event-outsider', 'event-outsider@example.local');
        $this->outsider = $this->loadUserInOrganization($outsider['usr_id'], $orgId);
    }

    /**
     * Test that the comment privacy flag of the event is stored and read back.
     *
     * @testdox The comment privacy flag of the event is stored
     */
    public function testCommentPrivacyFlagIsStored(): void
    {
        $this->assertSame('1', (string)$this->event->getValue('dat_comment_privacy'));
    }

    /**
     * Test that the administrator may manage every event.
     *
     * @testdox The administrator may manage the event
     */
    public function testAdministratorManagesTheEvent(): void
    {
        $orgId = (int)$GLOBALS['gCurrentOrgId'];

        $this->assertTrue($this->event->canManageEvent($this->administrator));

        $this->withCurrentUser($this->administrator, $orgId, true, function () {
            $this->assertTrue($this->event->canManageEvent());
        });
    }

    /**
     * Test that an event administrator may manage events he did not create.
     *
     * @testdox An event administrator may manage the event of another user
     */
    public function testEventAdministratorManagesTheEvent(): void
    {
        $this->assertTrue($this->eventAdministrator->isAdministratorEvents());
        $this->assertTrue($this->event->canManageEvent($this->eventAdministrator));
    }

    /**
     * Test that the creator of an event may manage it without being an event administrator.
     *
     * @testdox The creator of the event may manage it
     */
    public function testCreatorManagesTheirEvent(): void
    {
        $this->assertFalse($this->creator->isAdministratorEvents());
        $this->assertTrue($this->event->canManageEvent($this->creator));
    }

    /**
     * Test that a leader of the participation role may manage the event.
     *
     * @testdox A leader of the participation role may manage the event
     */
    public function testLeaderOfTheParticipationRoleManagesTheEvent(): void
    {
        $this->assertTrue($this->leader->isLeaderOfRole((int)$this->event->getValue('dat_rol_id')));
        $this->assertTrue($this->event->canManageEvent($this->leader));
    }

    /**
     * Test that a plain member of the participation role may not manage the event.
     *
     * @testdox A plain member of the participation role may not manage the event
     */
    public function testPlainMemberDoesNotManageTheEvent(): void
    {
        $orgId = (int)$GLOBALS['gCurrentOrgId'];

        $this->assertFalse($this->member->isLeaderOfRole((int)$this->event->getValue('dat_rol_id')));
        $this->assertFalse($this->event->canManageEvent($this->member));

        $this->withCurrentUser($this->member, $orgId, true, function () {
            $this->assertFalse($this->event->canManageEvent());
        });
    }

    /**
     * Test that a user without any relation to the event may not manage it.
     *
     * @testdox A user without a relation to the event may not manage it
     */
    public function testOutsiderDoesNotManageTheEvent(): void
    {
        $this->assertFalse($this->event->canManageEvent($this->outsider));
    }

    /**
     * Test that the decision follows the given user and not the current one.
     *
     * @testdox The decision follows the given user, not the current one
     */
    public function testDecisionFollowsTheGivenUserNotTheCurrentUser(): void
    {
        // The current user is the administrator of the test case, who may manage every event.
        $this->assertTrue($GLOBALS['gCurrentUser']->isAdministrator());

        // The check is still decided for the given users.
        $this->assertFalse($this->event->canManageEvent($this->member));
        $this->assertFalse($this->event->canManageEvent($this->outsider));
        $this->assertTrue($this->event->canManageEvent($this->leader));
    }

    /**
     * Test that the change history hides the comments of the event from exactly the users who may
     * not manage it. EventChangelog decides this in one query instead of calling canManageEvent().
     *
     * @testdox The change history hides the comments from exactly the users who may not manage the event
     */
    public function testChangelogRuleAgreesWithCanManageEvent(): void
    {
        $roleUuid = (string)(new Role($this->getDatabase(), (int)$this->event->getValue('dat_rol_id')))->getValue('rol_uuid');

        foreach (array(
            'administrator' => $this->administrator,
            'event administrator' => $this->eventAdministrator,
            'creator' => $this->creator,
            'leader' => $this->leader,
            'member' => $this->member,
            'outsider' => $this->outsider
        ) as $name => $user) {
            $restriction = EventChangelog::getCommentRestriction($user);
            $hidden = $restriction !== null && in_array($roleUuid, $restriction[1], true);
            $this->assertSame(!$this->event->canManageEvent($user), $hidden, $name);
        }
    }
}
