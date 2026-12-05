<?php

namespace Admidio\Tests\Integration\Changelog;

use Admidio\Changelog\Entity\LogChanges;
use Admidio\Changelog\Service\ChangelogService;
use Admidio\Infrastructure\Cli\CoreTasks;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\ProfileFields\Entity\ProfileField;
use Admidio\ProfileFields\ValueObjects\ProfileFields;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;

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
        if ($this->savedCallbacks !== null) {
            (new \ReflectionProperty(ChangelogService::class, 'customCallbacks'))->setValue(null, $this->savedCallbacks);
            ChangelogService::resetCache();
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
