<?php

namespace Admidio\Tests\Integration\Changelog;

use Admidio\Changelog\Entity\LogChanges;
use Admidio\Changelog\Service\ChangelogService;
use Admidio\Events\Entity\Event;
use Admidio\Infrastructure\Exception;
use Admidio\ProfileFields\Entity\ProfileField;
use Admidio\ProfileFields\ValueObjects\ProfileFields;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;
use Ramsey\Uuid\Uuid;

class ChangelogVisibilityTest extends AdministratorTestCase
{
    use PermissionContext;

    private const PRIVATE_FIELD = 'CHANGELOG_PRIVATE_ID';
    private const PUBLIC_FIELD = 'CHANGELOG_PUBLIC_NOTE';
    private const SECRET = 'TH-SECRET-9912';

    private ProfileFields $previousProfileFields;
    private array $team;
    private array $hiddenRole;
    private array $logIds = array();
    private User $leader;
    private User $member;
    private ProfileFields $profileFields;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousProfileFields = $GLOBALS['gProfileFields'];
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $orgId = (int)$GLOBALS['gCurrentOrgId'];
        $role = $fixture->createAndSaveRoleWithRights('Changelog edit team', $orgId, array(
            'rol_leader_rights' => Role::ROLE_LEADER_MEMBERS_EDIT,
            'rol_profile' => 1,
            'rol_view_memberships' => Role::VIEW_LEADERS
        ));
        $this->team = $role;
        $hrRole = $fixture->createAndSaveRoleWithRights('Private HR access', $orgId, array(
            'rol_view_memberships' => Role::VIEW_NOBODY
        ));
        $this->hiddenRole = $hrRole;
        $publicCategory = $fixture->createAndSaveCategory('Changelog public data', 'USF');
        $privateCategory = $fixture->createAndSaveCategory('Private HR', 'USF');
        (new RolesRights($db, 'category_view', $privateCategory['cat_id']))->addRoles(array($hrRole['rol_id']));

        foreach (array(
            array('Changelog private ID', $privateCategory['cat_id']),
            array('Changelog public note', $publicCategory['cat_id'])
        ) as [$name, $categoryId]) {
            $field = new ProfileField($db);
            $field->setValue('usf_name', $name);
            $field->setValue('usf_type', 'TEXT');
            $field->setValue('usf_cat_id', $categoryId);
            $field->save();
        }

        $leader = $fixture->createAndSaveUser('changelog-leader', 'changelog-leader@example.local');
        $member = $fixture->createAndSaveUser('changelog-member', 'changelog-member@example.local');
        $fixture->assignUserToRolePeriod($leader['usr_id'], $role['rol_id'], DATE_NOW, DATE_MAX, true);
        $fixture->assignUserToRole($member['usr_id'], $role['rol_id']);

        $fixture->assignUserToRole($member['usr_id'], $hrRole['rol_id']);
        $this->profileFields = new ProfileFields($db, $orgId);
        $GLOBALS['gProfileFields'] = $this->profileFields;
        $this->leader = new User($db, $this->profileFields, $leader['usr_id']);
        $this->member = new User($db, $this->profileFields, $member['usr_id']);
        foreach (array($this->leader, $this->member) as $user) {
            $user->setValue(self::PRIVATE_FIELD, self::SECRET);
            $user->setValue(self::PUBLIC_FIELD, 'Original note');
            $user->save();
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['gProfileFields'] = $this->previousProfileFields;
        parent::tearDown();
    }

    private function addEntry(string $table, string $field, string $related = '', string $value = self::SECRET): int
    {
        $entry = new LogChanges($this->getDatabase());
        $entry->setLogModification($table, 1, $this->member->getValue('usr_uuid'), 'Member',
            $field, 'Field', 'Old confidential value', $value);
        $entry->setLogRelated($related, 'Role');
        $this->assertTrue($entry->save());
        $id = (int) $entry->getValue('log_id');
        $this->logIds[] = $id;
        return $id;
    }

    /**
     * Run the visibility condition of getVisibilityRestriction() over the recorded log entries
     * and return the log ids that stay visible.
     * @param string $condition SQL condition as returned by getVisibilityRestriction()
     * @param array<int,mixed> $params Parameters as returned by getVisibilityRestriction()
     * @return array<int,string> Visible log ids
     */
    private function visibleLogIds(string $condition, array $params): array
    {
        return $this->getDatabase()->queryPrepared(
            'SELECT log_id FROM ' . TBL_LOG_CHANGES
            . ' WHERE log_id IN (' . \Admidio\Infrastructure\Database::getQmForValues($this->logIds) . ')' . $condition
            . ' ORDER BY log_id',
            array_merge($this->logIds, $params)
        )->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testLeaderHistoryFiltersFieldsAndRolesBeforeSearchAndGrouping(): void
    {
        $publicId = $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PUBLIC_FIELD, 'usf_id'));
        $privateId = $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PRIVATE_FIELD, 'usf_id'));
        $teamId = $this->addEntry('members', 'mem_begin', $this->team['rol_uuid']);
        $numericTeamId = $this->addEntry('members', 'mem_end', (string) $this->team['rol_id']);
        $this->addEntry('members', 'mem_begin', $this->hiddenRole['rol_uuid']);
        $this->addEntry('members', 'mem_end', (string) $this->hiddenRole['rol_id']);
        $this->addEntry('members', 'mem_begin', 'deleted-role');
        $this->addEntry('user_data', '999999999');

        $this->withCurrentUser($this->leader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($publicId, $privateId, $teamId, $numericTeamId) {
            $this->assertTrue($this->leader->hasRightEditProfile($this->member));
            $this->assertFalse($this->leader->allowedViewProfileField($this->member, self::PRIVATE_FIELD));
            $this->assertTrue($this->leader->hasRightViewRole($this->team['rol_id']));
            $this->assertFalse($this->leader->hasRightViewRole($this->hiddenRole['rol_id']));
            $this->assertContains('user_data', ChangelogService::getReadableTables($this->leader, array('user_data'), $this->member));
            [$condition, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
            $where = ' WHERE log_id IN (' . \Admidio\Infrastructure\Database::getQmForValues($this->logIds) . ')' . $condition;
            $params = array_merge($this->logIds, $params);
            $db = $this->getDatabase();
            $ids = $db->queryPrepared('SELECT log_id FROM ' . TBL_LOG_CHANGES . $where . ' ORDER BY log_id', $params)->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertSame(array($publicId, $teamId, $numericTeamId), array_map('intval', $ids));
            $groups = $db->queryPrepared('SELECT log_table, COUNT(*) AS entries FROM ' . TBL_LOG_CHANGES . $where . ' GROUP BY log_table', $params)->fetchAll();
            $this->assertSame(3, array_sum(array_column($groups, 'entries')));
            $searchCount = $db->queryPrepared('SELECT COUNT(*) FROM ' . TBL_LOG_CHANGES . $where . ' AND log_id = ?', array_merge($params, array($privateId)))->fetchColumn();
            $this->assertSame(0, (int) $searchCount);
        });
    }

    public function testAdministratorRetainsAccessToExistingFieldsAndRoles(): void
    {
        $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PRIVATE_FIELD, 'usf_id'));
        $this->addEntry('members', 'mem_begin', $this->hiddenRole['rol_uuid']);
        foreach (array(null, $this->member) as $subject) {
            [$condition, $params] = ChangelogService::getVisibilityRestriction($GLOBALS['gCurrentUser'], $subject);
            $count = $this->getDatabase()->queryPrepared(
                'SELECT COUNT(*) FROM ' . TBL_LOG_CHANGES . ' WHERE log_id IN ('
                . \Admidio\Infrastructure\Database::getQmForValues($this->logIds) . ')' . $condition,
                array_merge($this->logIds, $params)
            )->fetchColumn();
            $this->assertSame(2, (int) $count);
        }
    }

    public function testSearchCannotRevealRestrictedValuesThroughCountsOrPaging(): void
    {
        $public = $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PUBLIC_FIELD, 'usf_id'), '', 'Public search note');
        $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PRIVATE_FIELD, 'usf_id'), '', 'DE89370400440532013000');
        $this->addEntry('members', 'mem_begin', $this->hiddenRole['rol_uuid'], 'Hidden role secret');
        $this->withCurrentUser($this->leader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($public) {
            [$visibility, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
            $restriction = ChangelogService::getUserTableRestriction($this->leader, $this->member);
            $tables = ChangelogService::getReadableTables($this->leader, array('user_data', 'members'), $this->member);
            $db = $this->getDatabase();
            $base = 'SELECT log_id, log_change_uuid, log_value_old, log_value_new FROM ' . TBL_LOG_CHANGES
                . ' WHERE log_id IN (' . \Admidio\Infrastructure\Database::getQmForValues($this->logIds) . ')'
                . ' AND log_table IN (' . \Admidio\Infrastructure\Database::getQmForValues($tables) . ')'
                . ' AND log_record_uuid = ?' . $visibility;
            $params = array_merge($this->logIds, $tables, array($restriction), $params);
            foreach (array('DE89370400', 'DE8937040X', 'Hidden role secret', 'Public search note') as $term) {
                [$search, $searchParams] = ChangelogService::getSearchCondition($term, array('log_value_old', 'log_value_new'));
                $sql = 'SELECT * FROM (' . $base . ') AS entries' . $search;
                $bound = array_merge($params, $searchParams);
                $expected = $term === 'Public search note' ? 1 : 0;
                $this->assertSame($expected, (int) $db->queryPrepared('SELECT COUNT(*) FROM (' . $sql . ') AS matches', $bound)->fetchColumn());
                $groupCount = $db->queryPrepared('SELECT COUNT(*) FROM (SELECT log_change_uuid FROM (' . $sql . ') AS visible_entries GROUP BY log_change_uuid) AS changes', $bound)->fetchColumn();
                $this->assertSame($expected, (int) $groupCount);
                $ids = $db->queryPrepared($sql . ' ORDER BY log_id LIMIT 1', $bound)->fetchAll(\PDO::FETCH_COLUMN);
                $this->assertSame($expected ? array($public) : array(), array_map('intval', $ids));
                $this->assertSame(array(), $db->queryPrepared($sql . ' ORDER BY log_id LIMIT 1 OFFSET 5', $bound)->fetchAll());
            }
        });
    }

    public function testSearchTreatsWildcardsAndEscapeCharactersLiterally(): void
    {
        $id = $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PUBLIC_FIELD, 'usf_id'), '', 'Rate 50% code A_B warning!');
        foreach (array('50%', 'A_B', 'warning!', 'rate', '50_', 'A%B', 'missing') as $term) {
            [$search, $params] = ChangelogService::getSearchCondition($term, array('log_value_new'));
            $sql = 'SELECT * FROM (SELECT log_value_new FROM ' . TBL_LOG_CHANGES . ' WHERE log_id = ?) AS entries' . $search;
            $count = $this->getDatabase()->queryPrepared('SELECT COUNT(*) FROM (' . $sql . ') AS matches', array_merge(array($id), $params))->fetchColumn();
            $this->assertSame(in_array($term, array('50_', 'A%B', 'missing'), true) ? 0 : 1, (int) $count, $term);
        }
    }

    /**
     * Create an event whose participation comments are private to the event managers.
     *
     * The installed organization already has both categories: cat_type EVT holds the events and
     * the category with cat_name_intern EVENTS holds their participation roles. They are reused
     * instead of creating a category that is then rewritten into an EVENTS category.
     *
     * @return array{dat_id: int, rol_id: int, rol_uuid: string}
     */
    private function createEventWithPrivateComments(): array
    {
        $db = $this->getDatabase();
        $orgId = (int)$GLOBALS['gCurrentOrgId'];
        $eventCategoryId = (int)$db->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . ' WHERE cat_type = ? AND cat_org_id = ? ORDER BY cat_id',
            array('EVT', $orgId)
        )->fetchColumn();
        $eventRoleCategoryId = (int)$db->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . " WHERE cat_name_intern = 'EVENTS' AND cat_org_id = ?",
            array($orgId)
        )->fetchColumn();
        $this->assertGreaterThan(0, $eventCategoryId);
        $this->assertGreaterThan(0, $eventRoleCategoryId);

        return $this->createEventWithPrivateCommentsIn($eventCategoryId, $eventRoleCategoryId);
    }

    /**
     * Create an event with private participation comments in the given categories.
     *
     * @param int $categoryId Category (EVT) the event belongs to; decides its organization
     * @param int $roleCategoryId Category (EVENTS) the participation role belongs to
     * @return array{dat_id: int, rol_id: int, rol_uuid: string}
     */
    private function createEventWithPrivateCommentsIn(int $categoryId, int $roleCategoryId): array
    {
        $db = $this->getDatabase();

        $event = new Event($db);
        $event->saveChangesWithoutRights();
        $event->setValue('dat_cat_id', $categoryId);
        $event->setValue('dat_headline', 'Private comment event');
        $event->setValue('dat_begin', DATE_NOW . ' 09:00:00');
        $event->setValue('dat_end', DATE_NOW . ' 17:00:00');
        $event->setValue('dat_allow_comments', 1);
        $event->setValue('dat_comment_privacy', 1);
        $event->save();

        $role = new Role($db);
        $role->saveChangesWithoutRights();
        $role->setType(Role::ROLE_EVENT);
        $role->setValue('rol_cat_id', $roleCategoryId);
        $role->setValue('rol_name', 'Private comment participants');
        $role->save();

        $event->setValue('dat_rol_id', (int)$role->getValue('rol_id'));
        $event->save();

        return array(
            'dat_id' => (int)$event->getValue('dat_id'),
            'rol_id' => (int)$role->getValue('rol_id'),
            'rol_uuid' => (string)$role->getValue('rol_uuid'),
        );
    }

    /**
     * Create an event with private participation comments of another organization.
     *
     * Event::readData() refuses to read an event of another organization, so Event::save() cannot
     * create one either: it re-reads the record after saving, and its role synchronization would
     * save the participation role under the rights of the current user. The event row is therefore
     * inserted directly, while the participation role is created through the entity.
     *
     * @param int $categoryId Category (EVT) of the other organization the event belongs to
     * @param int $roleCategoryId Category (ROL) of the other organization for the participation role
     * @return array{dat_id: int, rol_id: int, rol_uuid: string}
     */
    private function createForeignEventWithPrivateComments(int $categoryId, int $roleCategoryId): array
    {
        $db = $this->getDatabase();

        $role = new Role($db);
        $role->saveChangesWithoutRights();
        $role->setType(Role::ROLE_EVENT);
        $role->setValue('rol_cat_id', $roleCategoryId);
        $role->setValue('rol_name', 'Private comment participants');
        $role->save();

        $eventUuid = (string) Uuid::uuid4();
        $db->queryPrepared(
            'INSERT INTO ' . TBL_EVENTS . '
                    (dat_uuid, dat_cat_id, dat_headline, dat_begin, dat_end, dat_rol_id, dat_allow_comments, dat_comment_privacy)
             VALUES (?, ?, ?, ?, ?, ?, true, true)',
            array(
                $eventUuid,
                $categoryId,
                'Private comment event',
                DATE_NOW . ' 09:00:00',
                DATE_NOW . ' 17:00:00',
                (int)$role->getValue('rol_id')
            )
        );
        $datId = (int)$db->queryPrepared(
            'SELECT dat_id FROM ' . TBL_EVENTS . ' WHERE dat_uuid = ?',
            array($eventUuid)
        )->fetchColumn();
        $this->assertGreaterThan(0, $datId);

        return array(
            'dat_id' => $datId,
            'rol_id' => (int)$role->getValue('rol_id'),
            'rol_uuid' => (string)$role->getValue('rol_uuid'),
        );
    }

    public function testPrivateEventCommentsStayHiddenFromUsersWhoCannotManageTheEvent(): void
    {
        $event = $this->createEventWithPrivateComments();
        $commentId = $this->addEntry('members', 'mem_comment', $event['rol_uuid'], 'Private decline reason');
        $beginId = $this->addEntry('members', 'mem_begin', $event['rol_uuid'], 'Private decline reason');

        // The reader may view the event role, so the generic role condition lets its entries
        // through. Only the private-comment filter below may still hide the comment.
        $role = new Role($this->getDatabase(), $event['rol_id']);
        $role->saveChangesWithoutRights();
        $role->setValue('rol_view_memberships', Role::VIEW_LOGIN_USERS);
        $role->save();

        // A User object caches its role data when the rights are first read, so it has to be read
        // again after the role has been changed.
        $leader = new User($this->getDatabase(), $this->profileFields, (int)$this->leader->getValue('usr_id'));
        $leader->checkRolesRight();

        $this->withCurrentUser($leader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($commentId, $beginId, $event, $leader) {
            $this->assertTrue($leader->hasRightViewRole($event['rol_id']));
            $this->assertFalse((new Event($this->getDatabase(), $event['dat_id']))->canManageEvent());
            [$condition, $params] = ChangelogService::getVisibilityRestriction($leader, $this->member);
            $visible = $this->visibleLogIds($condition, $params);
            $this->assertContains($beginId, $visible);
            $this->assertNotContains($commentId, $visible);
        });
    }

    public function testPrivateEventCommentsStayVisibleToEventManagers(): void
    {
        $event = $this->createEventWithPrivateComments();
        $commentId = $this->addEntry('members', 'mem_comment', $event['rol_uuid'], 'Private decline reason');

        // isLeaderOfRole() only counts memberships with the leader flag, so the leader has to be
        // created as leader of the participation role, not as a plain member
        (new AdmidioTestFixture($this->getDatabase()))->assignUserToRolePeriod(
            (int)$this->leader->getValue('usr_id'),
            $event['rol_id'],
            DATE_NOW,
            DATE_MAX,
            true
        );
        $leaderId = (int)$this->leader->getValue('usr_id');
        $this->leader = new User($this->getDatabase(), $this->profileFields, $leaderId);

        $this->withCurrentUser($this->leader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($commentId, $event) {
            $this->assertTrue($this->leader->isLeaderOfRole($event['rol_id']));
            $this->assertTrue((new Event($this->getDatabase(), $event['dat_id']))->canManageEvent());
            [$condition, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
            $visible = $this->visibleLogIds($condition, $params);
            $this->assertContains($commentId, $visible);
        });
    }

    /**
     * getVisibilityRestriction() must evaluate the private comments against its $user parameter,
     * not against the current user. Here the current user is an administrator, who may manage every
     * event, while the given user may not manage the private one. The comments must stay hidden.
     */
    public function testPrivateEventCommentsAreRestrictedForTheGivenUserNotTheCurrentUser(): void
    {
        $event = $this->createEventWithPrivateComments();
        $this->addEntry('members', 'mem_comment', $event['rol_uuid'], 'Private decline reason');

        $this->assertTrue($GLOBALS['gCurrentUser']->isAdministrator());
        [, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);

        $this->assertContains($event['rol_uuid'], $params);
        $this->assertContains((string)$event['rol_id'], $params);
    }

    /**
     * The inverse case: the given user is the leader of the event role and therefore may manage the
     * event, while the current user may not. The comments must not be restricted for that user.
     *
     * The check runs through the returned condition instead of the merged parameter list, because
     * that list also contains the roles the user may view.
     */
    public function testPrivateEventCommentsStayVisibleForTheGivenUserNotTheCurrentUser(): void
    {
        $event = $this->createEventWithPrivateComments();
        $commentId = $this->addEntry('members', 'mem_comment', $event['rol_uuid'], 'Private decline reason');

        // isLeaderOfRole() only counts memberships with the leader flag, so the leader has to be
        // created as leader of the participation role, not as a plain member
        (new AdmidioTestFixture($this->getDatabase()))->assignUserToRolePeriod(
            (int)$this->leader->getValue('usr_id'),
            $event['rol_id'],
            DATE_NOW,
            DATE_MAX,
            true
        );
        $leaderId = (int)$this->leader->getValue('usr_id');
        $this->leader = new User($this->getDatabase(), $this->profileFields, $leaderId);

        $this->withCurrentUser($this->member, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($commentId, $event) {
            // The current user may not manage the private event ...
            $this->assertFalse($GLOBALS['gCurrentUser']->isLeaderOfRole($event['rol_id']));
            $this->assertFalse((new Event($this->getDatabase(), $event['dat_id']))->canManageEvent());

            // ... so the private-comment filter hides the comment for them ...
            [$condition, $params] = ChangelogService::getVisibilityRestriction($this->member, $this->member);
            $this->assertNotContains($commentId, $this->visibleLogIds($condition, $params));

            // ... while the given user leads the participation role and therefore manages the
            // event, so the filter must not hide the comment for them.
            [$condition, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
            $this->assertContains($commentId, $this->visibleLogIds($condition, $params));
        });
    }

    /**
     * A private event of another organization must neither break nor leak into this changelog.
     *
     * Roles are not scoped by organization, so the private-comment query sees events of every
     * organization. Reading one of them throws SYS_NO_RIGHTS, which used to abort the changelog.
     */
    public function testPrivateEventCommentsOfAnotherOrganizationAreIgnored(): void
    {
        $db = $this->getDatabase();
        $fixture = new AdmidioTestFixture($db);
        $organization = $fixture->createAndSaveOrganization('Changelog other org', 'cholorg');
        $otherOrgId = $organization['org_id'];
        $this->assertNotSame((int)$GLOBALS['gCurrentOrgId'], $otherOrgId);
        $eventCategory = $fixture->createAndSaveCategory('Other events', 'EVT', $otherOrgId);
        $eventRoleCategory = $fixture->createAndSaveCategory('Other event roles', 'ROL', $otherOrgId);

        // Event::readData() refuses to read an event of another organization, so the fixture
        // inserts the foreign event row directly (see createForeignEventWithPrivateComments()).
        $foreignEvent = $this->createForeignEventWithPrivateComments($eventCategory['cat_id'], $eventRoleCategory['cat_id']);
        try {
            (new Event($db))->readDataByRoleId($foreignEvent['rol_id']);
            $this->fail('Reading an event of another organization must throw SYS_NO_RIGHTS.');
        } catch (Exception $exception) {
            $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }

        // The restriction of this organization's own private event is still applied. The event is
        // created as the administrator, because the leader may not edit events.
        $ownEvent = $this->createEventWithPrivateComments();

        $this->withCurrentUser($this->leader, (int)$GLOBALS['gCurrentOrgId'], true, function () use ($foreignEvent, $ownEvent) {
            // The changelog of this organization is built as usual ...
            [$condition, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
            // ... and the private event of the other organization is not part of its restrictions.
            $this->assertNotContains($foreignEvent['rol_uuid'], $params);
            $this->assertNotContains((string)$foreignEvent['rol_id'], $params);

            [, $ownParams] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
            $this->assertContains($ownEvent['rol_uuid'], $ownParams);
        });
    }

    public function testMemberWithoutTableFilterCannotProbeAnotherUsersHistory(): void
    {
        $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PRIVATE_FIELD, 'usf_id'), '', 'DE89370400440532013000');
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $record = $fixture->createAndSaveUser('changelog-reader', 'changelog-reader@example.local');
        $reader = new User($this->getDatabase(), $this->profileFields, $record['usr_id']);
        $this->withCurrentUser($reader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($reader) {
            $this->assertFalse($reader->isAdministratorUsers());
            $this->assertFalse($reader->hasRightEditProfile($this->member));
            $tables = ChangelogService::getReadableTables($reader);
            $uuid = ChangelogService::getUserTableRestriction($reader);
            $this->assertSame($reader->getValue('usr_uuid'), $uuid);
            [$visibility, $visibilityParams] = ChangelogService::getVisibilityRestriction($reader);
            foreach (array('DE89370400', 'DE8937040X') as $term) {
                if (count($tables) === 0) {
                    // The endpoint returns SYS_NO_RIGHTS before running any search.
                    $this->assertSame(array(), $tables);
                    continue;
                }
                $base = 'SELECT log_value_new FROM ' . TBL_LOG_CHANGES
                    . ' WHERE log_table IN (' . \Admidio\Infrastructure\Database::getQmForValues($tables) . ')'
                    . ' AND log_record_uuid = ?' . $visibility;
                [$search, $params] = ChangelogService::getSearchCondition($term, array('log_value_new'));
                $count = $this->getDatabase()->queryPrepared(
                    'SELECT COUNT(*) FROM (' . $base . ') AS entries' . $search,
                    array_merge($tables, array($uuid), $visibilityParams, $params)
                )->fetchColumn();
                $this->assertSame(0, (int) $count);
            }
        });
    }

}
