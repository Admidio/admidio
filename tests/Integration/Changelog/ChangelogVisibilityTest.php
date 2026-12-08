<?php

namespace Admidio\Tests\Integration\Changelog;

use Admidio\Changelog\Entity\LogChanges;
use Admidio\Changelog\Service\ChangelogService;
use Admidio\Infrastructure\Cli\CliApplication;
use Admidio\Infrastructure\Cli\CoreTasks;
use Admidio\Infrastructure\Database;
use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventChangelog;
use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\ChangeNotification;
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
    private ?array $savedCallbacks = null;
    private ?array $savedHooks = null;
    private bool $hadChangeNotification = false;
    private ?ChangeNotification $previousChangeNotification = null;

    /**
     * Creates the roles, profile fields and users of the tests and registers the changelog rule of
     * the events module, as system/common.php does in every request. Saves the static callbacks,
     * hooks and change notification so that tearDown() can restore them.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousProfileFields = $GLOBALS['gProfileFields'];
        // as in every request (system/common.php), the events module adds its rule
        $this->savedCallbacks = (new \ReflectionProperty(ChangelogService::class, 'customCallbacks'))->getValue();
        // testCommandLineBootstrapRegistersTheEventRule() runs the bootstrap of the command line.
        // It registers the listeners of the change notification and of the single sign-on module
        // in the static hook registry. The test environment has none of them, and a listener that
        // stays changes how EntityHookQueue merges the operations of one transaction, which breaks
        // the following tests of the suite. The registrations and the change notification object
        // are therefore put back in tearDown().
        $this->savedHooks = (new \ReflectionProperty(Hooks::class, 'registrations'))->getValue();
        $this->hadChangeNotification = array_key_exists('gChangeNotification', $GLOBALS);
        $this->previousChangeNotification = $this->hadChangeNotification ? $GLOBALS['gChangeNotification'] : null;
        EventChangelog::register();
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

    /**
     * Restores the profile fields, changelog callbacks, hook registrations and change notification
     * that setUp() and the tests replaced.
     * @return void
     */
    protected function tearDown(): void
    {
        $GLOBALS['gProfileFields'] = $this->previousProfileFields;
        if ($this->savedCallbacks !== null) {
            (new \ReflectionProperty(ChangelogService::class, 'customCallbacks'))->setValue(null, $this->savedCallbacks);
            ChangelogService::resetCache();
        }
        if ($this->savedHooks !== null) {
            (new \ReflectionProperty(Hooks::class, 'registrations'))->setValue(null, $this->savedHooks);
        }
        if ($this->hadChangeNotification) {
            $GLOBALS['gChangeNotification'] = $this->previousChangeNotification;
        } else {
            unset($GLOBALS['gChangeNotification']);
        }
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
     * Register a visibility restriction for the duration of the test.
     */
    private function registerVisibilityRestriction(string $table, mixed $callback): void
    {
        $this->savedCallbacks ??= (new \ReflectionProperty(ChangelogService::class, 'customCallbacks'))->getValue();
        ChangelogService::registerCallback('getVisibilityRestriction', $table, $callback);
    }

    /**
     * Return the ids of the entries of this test that the leader may see in the history of the member.
     * @return array<int,int>
     */
    private function visibleLogIdsForLeader(): array
    {
        [$condition, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
        $ids = $this->getDatabase()->queryPrepared(
            'SELECT log_id FROM ' . TBL_LOG_CHANGES . ' WHERE log_id IN ('
            . Database::getQmForValues($this->logIds) . ')' . $condition . ' ORDER BY log_id',
            array_merge($this->logIds, $params)
        )->fetchAll(\PDO::FETCH_COLUMN);
        return array_map('intval', $ids);
    }

    /**
     * A module hides single entries of a table through a callback, while the core restrictions and
     * the entries of other tables stay as they are.
     */
    public function testRegisteredRestrictionHidesEntriesOnlyInItsTable(): void
    {
        // same field name in a table the callback is not registered for
        $otherTableId = $this->addEntry('users', 'mem_comment');
        $beginId = $this->addEntry('members', 'mem_begin', $this->team['rol_uuid']);
        $this->addEntry('members', 'mem_comment', $this->team['rol_uuid']);
        $this->addEntry('members', 'mem_begin', $this->hiddenRole['rol_uuid']);

        $this->registerVisibilityRestriction('members', static fn (User $user, ?User $subject) => array('log_field <> ?', array('mem_comment')));

        $this->withCurrentUser($this->leader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($otherTableId, $beginId) {
            $this->assertSame(array($otherTableId, $beginId), $this->visibleLogIdsForLeader());
        });
    }

    /**
     * A restriction registered for all tables applies to every table, and a second callback for the
     * same table is added to the first one instead of replacing it.
     */
    public function testRegisteredRestrictionsAllApply(): void
    {
        $publicId = $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PUBLIC_FIELD, 'usf_id'), '', 'Visible note');
        $this->addEntry('user_data', (string) $this->profileFields->getProperty(self::PUBLIC_FIELD, 'usf_id'), '', 'Hidden everywhere');
        $beginId = $this->addEntry('members', 'mem_begin', $this->team['rol_uuid'], 'Visible begin');
        $this->addEntry('members', 'mem_end', $this->team['rol_uuid'], 'Visible end');
        $this->addEntry('members', 'mem_comment', $this->team['rol_uuid'], 'Visible comment');
        $this->addEntry('members', 'mem_leader', $this->team['rol_uuid'], 'Hidden everywhere');

        $this->registerVisibilityRestriction('', static fn () => array('log_value_new <> ?', array('Hidden everywhere')));
        $this->registerVisibilityRestriction('members', static fn () => array('log_field <> ?', array('mem_comment')));
        $this->registerVisibilityRestriction('members', static fn () => array('log_field <> ?', array('mem_end')));
        // nothing to restrict for this user
        $this->registerVisibilityRestriction('members', static fn () => null);

        $this->withCurrentUser($this->leader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($publicId, $beginId) {
            $this->assertSame(array($publicId, $beginId), $this->visibleLogIdsForLeader());
        });
    }

    /**
     * The callback decides for the user and the subject passed to getVisibilityRestriction(), not
     * for the current user.
     */
    public function testRegisteredRestrictionReceivesTheGivenUserAndSubject(): void
    {
        $commentId = $this->addEntry('members', 'mem_comment', $this->team['rol_uuid']);
        $arguments = array();
        $this->registerVisibilityRestriction('members', function (User $user, ?User $subject) use (&$arguments) {
            $arguments = array((int) $user->getValue('usr_id'), (int) $subject?->getValue('usr_id'));
            return $user->isAdministrator() ? null : array('log_field <> ?', array('mem_comment'));
        });

        // The current user is the administrator of the test case, who may see everything.
        $this->assertTrue($GLOBALS['gCurrentUser']->isAdministrator());
        $this->assertNotContains($commentId, $this->visibleLogIdsForLeader());
        $this->assertSame(array((int) $this->leader->getValue('usr_id'), (int) $this->member->getValue('usr_id')), $arguments);
    }

    /**
     * A restriction that cannot be applied stops the request instead of showing what it should hide.
     * @dataProvider malformedRestrictions
     * @param mixed $restriction What the callback returns instead of null or a condition.
     */
    public function testMalformedRegisteredRestrictionIsRejected(mixed $restriction): void
    {
        $this->registerVisibilityRestriction('members', static fn () => $restriction);

        $this->expectException(\UnexpectedValueException::class);
        ChangelogService::getVisibilityRestriction($this->leader, $this->member);
    }

    /**
     * changelog:list and changelog:show of the command line hide the entries that the changelog
     * page hides: those of roles the user may not see, and those a module restriction hides.
     */
    public function testCommandLineHidesWhatThePageHides(): void
    {
        $memberUuid = (string) $this->member->getValue('usr_uuid');
        $beginId = $this->addEntry('members', 'mem_begin', $this->team['rol_uuid']);
        $commentId = $this->addEntry('members', 'mem_comment', $this->team['rol_uuid']);
        $hiddenRoleId = $this->addEntry('members', 'mem_begin', $this->hiddenRole['rol_uuid']);
        $this->registerVisibilityRestriction('members', static fn () => array('log_field <> ?', array('mem_comment')));

        $this->withCurrentUser($this->leader, (int) $GLOBALS['gCurrentOrgId'], true, function () use ($memberUuid, $beginId, $commentId, $hiddenRoleId) {
            $rows = json_decode($this->runCommand(static fn () => CoreTasks::changelogList(
                array(),
                array('table' => 'members', 'object' => $memberUuid, 'format' => 'json')
            )), true);
            $ids = array_map('intval', array_column($rows, 'id'));
            $this->assertContains($beginId, $ids);
            $this->assertNotContains($commentId, $ids);
            $this->assertNotContains($hiddenRoleId, $ids);

            $row = json_decode($this->runCommand(static fn () => CoreTasks::changelogShow(array((string) $beginId), array('format' => 'json'))), true);
            $this->assertSame($beginId, (int) $row['id']);

            foreach (array($commentId, $hiddenRoleId) as $id) {
                try {
                    $this->runCommand(static fn () => CoreTasks::changelogShow(array((string) $id), array('format' => 'json')));
                    $this->fail('changelog:show revealed the hidden entry ' . $id . '.');
                } catch (Exception $exception) {
                    $this->assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
                }
            }
        });
    }

    /**
     * Run a command of the command line and return what it printed.
     * @param callable $command The command to run, e.g. a static method of CoreTasks with its arguments.
     * @return string The output of the command.
     */
    private function runCommand(callable $command): string
    {
        ob_start();
        try {
            $command();
        } finally {
            $output = (string) ob_get_clean();
        }
        return $output;
    }

    /**
     * Return values of a restriction callback that are neither null nor a condition. An empty one
     * is rejected as well: only null says that there is nothing to restrict.
     * @return array<string,array{0:mixed}>
     */
    public static function malformedRestrictions(): array
    {
        return array(
            'string' => array('log_field <> 1'),
            'false' => array(false),
            'empty string' => array(''),
            'empty array' => array(array()),
            'empty condition' => array(array('', array())),
            'parameters not an array' => array(array('log_field <> ?', 'mem_comment'))
        );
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

    /**
     * The command line does not run system/common.php. Its bootstrap registers the rule of the
     * events module itself, so that changelog:list and changelog:show hide the comments as well.
     */
    public function testCommandLineBootstrapRegistersTheEventRule(): void
    {
        // the callbacks as they were before setUp() registered the rule
        (new \ReflectionProperty(ChangelogService::class, 'customCallbacks'))->setValue(null, $this->savedCallbacks);

        $event = $this->createEventWithPrivateComments();
        $commentId = $this->addEntry('members', 'mem_comment', $event['rol_uuid'], 'Private decline reason');
        $role = new Role($this->getDatabase(), $event['rol_id']);
        $role->saveChangesWithoutRights();
        $role->setValue('rol_view_memberships', Role::VIEW_LOGIN_USERS);
        $role->save();
        $leader = new User($this->getDatabase(), $this->profileFields, (int)$this->leader->getValue('usr_id'));
        $leader->checkRolesRight();

        [$condition, $params] = ChangelogService::getVisibilityRestriction($leader, $this->member);
        $this->assertContains($commentId, $this->visibleLogIds($condition, $params));

        CliApplication::ensureAnonymousActor();

        [$condition, $params] = ChangelogService::getVisibilityRestriction($leader, $this->member);
        $this->assertNotContains($commentId, $this->visibleLogIds($condition, $params));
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

            // ... so the private-comment filter applies to them ...
            [, $params] = ChangelogService::getVisibilityRestriction($this->member, $this->member);
            $this->assertContains($event['rol_uuid'], $params);

            // ... while the given user leads the participation role and therefore manages the
            // event, so the filter must not hide the comment for them.
            [$condition, $params] = ChangelogService::getVisibilityRestriction($this->leader, $this->member);
            $this->assertContains($commentId, $this->visibleLogIds($condition, $params));
        });
    }

    /**
     * A participant who may not manage the event still sees the history of their own comment, which
     * the participation form shows them anyway, but not the comments of other participants.
     */
    public function testParticipantsSeeTheHistoryOfTheirOwnPrivateComments(): void
    {
        $event = $this->createEventWithPrivateComments();
        // addEntry() records the entry for the member
        $ownCommentId = $this->addEntry('members', 'mem_comment', $event['rol_uuid'], 'Own decline reason');

        $entry = new LogChanges($this->getDatabase());
        $entry->setLogModification('members', 1, $this->leader->getValue('usr_uuid'), 'Leader',
            'mem_comment', 'Field', '', 'Other decline reason');
        $entry->setLogRelated($event['rol_uuid'], 'Role');
        $this->assertTrue($entry->save());
        $otherCommentId = (int) $entry->getValue('log_id');
        $this->logIds[] = $otherCommentId;

        [$condition, $params] = EventChangelog::getCommentRestriction($this->member);
        $visible = $this->visibleLogIds(' AND (' . $condition . ')', $params);
        $this->assertContains($ownCommentId, $visible);
        $this->assertNotContains($otherCommentId, $visible);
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
