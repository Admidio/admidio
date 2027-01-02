<?php
/**
 * Token based calendar feed tests.
 *
 * These tests exercise the production service against the real database:
 * token creation, hashing, authentication, expiry, revocation and the
 * organization and user checks.
 */

namespace Admidio\Tests\Integration\Events;

use Admidio\Changelog\Service\ChangelogService;
use Admidio\Events\Entity\CalendarFeed;
use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\Service\CalendarFeedAuthService;
use Admidio\Events\Service\CalendarFeedService;
use Admidio\Events\Service\EventService;
use Admidio\Events\ValueObject\EventRecurrenceRule;
use Admidio\Infrastructure\Entity\Entity;
use Admidio\Organizations\Entity\Organization;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;
use DateTime;

/**
 * Integration tests for token based calendar feed creation, authentication and persistence.
 */
class CalendarFeedServiceTest extends DatabaseTestCase
{
    use PermissionContext;

    private array $serverBackup = array();

    /**
     * Keep the process-wide server and response state isolated between tests.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->serverBackup = $_SERVER;
    }

    /**
     * Restore the server and response state changed by the authentication tests.
     * @return void
     */
    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    /**
     * Create a fixture helper bound to the test database.
     * @return AdmidioTestFixture Test fixture helper.
     */
    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

    /**
     * Return the technical ID of the first organization in the test database.
     * @return int Organization ID.
     */
    private function getDefaultOrgId(): int
    {
        return (int)$this->getDatabase()
            ->queryPrepared('SELECT MIN(org_id) FROM ' . TBL_ORGANIZATIONS)
            ->fetchColumn();
    }

    /**
     * Enable the events module and iCal export for one organization.
     * @param Organization $organization Organization whose settings should be changed.
     * @return void
     */
    private function enableCalendarFeed(Organization $organization): void
    {
        $settings = $organization->getSettingsManager();
        $settings->set('events_module_enabled', 1);
        $settings->set('events_ical_export_enabled', 1);
    }

    /**
     * Run calendar feed authorization and capture its plain text response.
     * @param CalendarFeedAuthService $authService Service that should authenticate the request.
     * @param string $orgShortName Organization short name passed to the authentication request.
     * @return array{0: array|null, 1: string} Result and response body.
     */
    private function authorizeCalendarFeed(CalendarFeedAuthService $authService, string $orgShortName): array
    {
        ob_start();
        try {
            $result = $authService->authorize($orgShortName);
            $output = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return array($result, $output);
    }

    /**
     * Configure the server variables for an HTTPS or plain HTTP test request.
     * @param bool $https Whether the request should look like HTTPS.
     * @return void
     */
    private function setRequestScheme(bool $https): void
    {
        unset(
            $_SERVER['HTTPS'],
            $_SERVER['REQUEST_SCHEME'],
            $_SERVER['HTTP_X_FORWARDED_PROTO'],
            $_SERVER['HTTP_X_FORWARDED_SSL'],
            $_SERVER['SERVER_PORT']
        );

        if ($https) {
            $_SERVER['HTTPS'] = 'on';
        } else {
            $_SERVER['SERVER_PORT'] = 80;
        }
    }

    /**
     * Return the server-variable cases that determine whether a request counts as HTTPS.
     * @return array<string,array{0: array<string,string>, 1: bool}>
     */
    public static function requestSchemeCases(): array
    {
        return array(
            'direct HTTPS' => array(array('HTTPS' => 'on'), true),
            'direct HTTPS with value 1' => array(array('HTTPS' => '1'), true),
            'REQUEST_SCHEME https' => array(array('REQUEST_SCHEME' => 'https'), true),
            'proxied request with HTTPS set by FastCGI' => array(
                array('HTTPS' => 'on', 'HTTP_X_FORWARDED_PROTO' => 'https'),
                true
            ),
            'forged X-Forwarded-Proto only' => array(array('HTTP_X_FORWARDED_PROTO' => 'https'), false),
            'forged X-Forwarded-Proto list' => array(array('HTTP_X_FORWARDED_PROTO' => 'http, https'), false),
            'forged X-Forwarded-SSL only' => array(array('HTTP_X_FORWARDED_SSL' => 'on'), false),
            'forged forwarded headers together' => array(
                array('HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_SSL' => 'on'),
                false
            ),
            'SERVER_PORT 443 only' => array(array('SERVER_PORT' => '443'), false),
            'disabled HTTPS with forged proxy values' => array(
                array(
                    'HTTPS' => 'off',
                    'REQUEST_SCHEME' => 'http',
                    'SERVER_PORT' => '443',
                    'HTTP_X_FORWARDED_PROTO' => 'https',
                    'HTTP_X_FORWARDED_SSL' => 'on'
                ),
                false
            )
        );
    }

    /**
     * Verify HTTPS detection ignores forged headers and port values.
     *
     * @param array<string,string> $serverVariables Server variables set for this request.
     * @param bool $expected Whether the request should count as HTTPS.
     * @dataProvider requestSchemeCases
     * @testdox HTTPS trust depends only on server-populated HTTPS or REQUEST_SCHEME
     */
    public function testIsHttpsRequest(array $serverVariables, bool $expected): void
    {
        unset(
            $_SERVER['HTTPS'],
            $_SERVER['REQUEST_SCHEME'],
            $_SERVER['HTTP_X_FORWARDED_PROTO'],
            $_SERVER['HTTP_X_FORWARDED_SSL'],
            $_SERVER['SERVER_PORT']
        );
        foreach ($serverVariables as $name => $value) {
            $_SERVER[$name] = $value;
        }

        $method = new \ReflectionMethod(CalendarFeedAuthService::class, 'isHttpsRequest');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(new CalendarFeedAuthService($this->getDatabase())));
    }

    /**
     * Create a valid member of the organization.
     * @param AdmidioTestFixture $fixture Fixture used to create the user and role.
     * @param int $orgId Organization in which the user should become a member.
     * @param string $login Login name of the new user.
     * @return array User data from the fixture
     */
    private function createMember(AdmidioTestFixture $fixture, int $orgId, string $login): array
    {
        $role = $fixture->createAndSaveRole('Calendar feed role ' . $login, $orgId);
        $user = $fixture->createAndSaveUser($login, $login . '@example.local');
        $fixture->assignUserToRole($user['usr_id'], $role['rol_id']);

        return $user;
    }

    /**
     * Verify token creation, hashing and authentication.
     *
     * @testdox A created token authenticates its feed and is stored only as a hash
     */
    public function testCreateAndAuthenticate(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $organization = new Organization($this->getDatabase(), $orgId);
        $user = $this->createMember($fixture, $orgId, 'feeduser1');
        $service = new CalendarFeedService($this->getDatabase());

        $created = $service->createFeed($orgId, $user['usr_id'], 'Thunderbird');
        $this->assertStringStartsWith('admcf_', $created['token']);
        $this->assertStringContainsString('mode=feed', $created['url']);
        $this->assertStringContainsString('org_shortname=' . $organization->getValue('org_shortname'), $created['url']);

        $storedHash = $this->getDatabase()
            ->queryPrepared('SELECT cfd_token_hash FROM ' . TBL_CALENDAR_FEEDS . ' WHERE cfd_id = ?', array($created['feed']->getValue('cfd_id')))
            ->fetchColumn();
        $this->assertSame(CalendarFeedService::hashToken($created['token']), $storedHash);
        $this->assertNotSame($created['token'], $storedHash);

        $authentication = $service->authenticate($created['token'], $organization);
        $this->assertNotNull($authentication);
        $this->assertSame((int)$user['usr_id'], (int)$authentication['user']->getValue('usr_id'));

        $this->assertNull($service->authenticate($created['token'] . 'x', $organization));
        $this->assertNull($service->authenticate('', $organization));
    }

    /**
     * Verify multiple tokens stay independent and can be revoked individually.
     *
     * @testdox Multiple tokens of one user stay independent and can be revoked one by one
     */
    public function testMultipleTokensAndRevoke(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $organization = new Organization($this->getDatabase(), $orgId);
        $user = $this->createMember($fixture, $orgId, 'feeduser2');
        $service = new CalendarFeedService($this->getDatabase());

        $first = $service->createFeed($orgId, $user['usr_id'], 'Thunderbird');
        $second = $service->createFeed($orgId, $user['usr_id'], 'ICSx5');

        $this->assertNotSame($first['token'], $second['token']);
        $this->assertCount(2, $service->listFeeds($orgId, $user['usr_id']));

        $listed = $service->listFeeds($orgId, $user['usr_id']);
        $this->assertArrayNotHasKey('cfd_token_hash', $listed[0]);

        $service->revokeFeed((int)$first['feed']->getValue('cfd_id'), (int)$user['usr_id'], $orgId);

        $this->assertNull($service->authenticate($first['token'], $organization));
        $this->assertNotNull($service->authenticate($second['token'], $organization));
    }

    /**
     * Verify a feed can be bound to a visible event calendar.
     *
     * @testdox A feed can be bound to one visible calendar
     */
    public function testFeedCanBeBoundToCalendar(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $user = $this->createMember($fixture, $orgId, 'feeduser6');
        $category = $fixture->createAndSaveCategory('Feed calendar', 'EVT', $orgId);
        $service = new CalendarFeedService($this->getDatabase());

        $created = $service->createFeed($orgId, $user['usr_id'], 'Only this calendar', null, $category['cat_uuid']);

        $this->assertSame($category['cat_uuid'], $created['feed']->getValue('cfd_cat_uuid', 'database'));
        $this->assertStringContainsString('cat_uuid=' . $category['cat_uuid'], $created['url']);
    }

    /**
     * Verify a feed cannot be bound to an invisible or unknown calendar.
     *
     * @testdox A feed cannot be bound to a calendar the user cannot see
     */
    public function testFeedCannotBeBoundToInvisibleCalendar(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $user = $this->createMember($fixture, $orgId, 'feeduser7');
        $service = new CalendarFeedService($this->getDatabase());

        $this->expectException(\Admidio\Infrastructure\Exception::class);
        $service->createFeed($orgId, $user['usr_id'], 'Unknown calendar', null, '00000000-0000-0000-0000-000000000000');
    }

    /**
     * Verify expiry dates and inactive users prevent feed authentication.
     *
     * @testdox An expired or deactivated feed no longer authenticates
     */
    public function testExpiryAndInactiveUser(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $organization = new Organization($this->getDatabase(), $orgId);
        $user = $this->createMember($fixture, $orgId, 'feeduser3');
        $service = new CalendarFeedService($this->getDatabase());

        $expired = $service->createFeed($orgId, $user['usr_id'], 'Expired', new DateTime('-1 hour'));
        $this->assertNull($service->authenticate($expired['token'], $organization));

        $active = $service->createFeed($orgId, $user['usr_id'], 'Active');
        $this->assertNotNull($service->authenticate($active['token'], $organization));

        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_USERS . ' SET usr_valid = ? WHERE usr_id = ?',
            array(false, $user['usr_id'])
        );
        $this->assertNull($service->authenticate($active['token'], $organization));
    }

    /**
     * Verify active flags from both database engines normalize to booleans.
     *
     * @testdox Active values from MySQL and PostgreSQL normalize to booleans
     */
    public function testActiveValueNormalization(): void
    {
        $this->assertTrue(CalendarFeed::normalizeActiveValue(true));
        $this->assertTrue(CalendarFeed::normalizeActiveValue(1));
        $this->assertTrue(CalendarFeed::normalizeActiveValue('1'));
        $this->assertTrue(CalendarFeed::normalizeActiveValue('t'));
        $this->assertTrue(CalendarFeed::normalizeActiveValue('true'));

        $this->assertFalse(CalendarFeed::normalizeActiveValue(false));
        $this->assertFalse(CalendarFeed::normalizeActiveValue(0));
        $this->assertFalse(CalendarFeed::normalizeActiveValue('0'));
        $this->assertFalse(CalendarFeed::normalizeActiveValue('f'));
        $this->assertFalse(CalendarFeed::normalizeActiveValue('false'));
    }

    /**
     * Verify tokens cannot authenticate feeds of another organization.
     *
     * @testdox A token is only valid for the organization it was created for
     */
    public function testTokenIsBoundToOrganization(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $otherOrg = $fixture->createAndSaveOrganization('Calendar Feed Org', 'cfdorg');
        $organization = new Organization($this->getDatabase(), $orgId);
        $otherOrganization = new Organization($this->getDatabase(), $otherOrg['org_id']);
        $user = $this->createMember($fixture, $orgId, 'feeduser4');
        $service = new CalendarFeedService($this->getDatabase());

        $created = $service->createFeed($orgId, $user['usr_id'], 'Only this org');

        $this->assertNotNull($service->authenticate($created['token'], $organization));
        $this->assertNull($service->authenticate($created['token'], $otherOrganization));
    }

    /**
     * Verify successful authentication records the feed's last usage timestamp.
     *
     * @testdox A successful authentication records the last usage
     */
    public function testLastUsedIsRecorded(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $organization = new Organization($this->getDatabase(), $orgId);
        $user = $this->createMember($fixture, $orgId, 'feeduser5');
        $service = new CalendarFeedService($this->getDatabase());

        $created = $service->createFeed($orgId, $user['usr_id'], 'Used now');
        $this->assertNotNull($service->authenticate($created['token'], $organization));
        $service->touchLastUsed((int)$created['feed']->getValue('cfd_id'));

        $lastUsed = $this->getDatabase()
            ->queryPrepared('SELECT cfd_timestamp_last_used FROM ' . TBL_CALENDAR_FEEDS . ' WHERE cfd_id = ?', array($created['feed']->getValue('cfd_id')))
            ->fetchColumn();

        $this->assertNotEmpty($lastUsed);
    }

    /**
     * Verify last-use updates are throttled to one database write per hour.
     *
     * @testdox The last usage is updated at most once per hour
     */
    public function testLastUsedIsThrottled(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $user = $this->createMember($fixture, $orgId, 'feeduser8');
        $service = new CalendarFeedService($this->getDatabase());
        $created = $service->createFeed($orgId, $user['usr_id'], 'Throttled');
        $feedId = (int)$created['feed']->getValue('cfd_id');

        $service->touchLastUsed($feedId);
        $firstTimestamp = $this->getDatabase()
            ->queryPrepared('SELECT cfd_timestamp_last_used FROM ' . TBL_CALENDAR_FEEDS . ' WHERE cfd_id = ?', array($feedId))
            ->fetchColumn();

        $service->touchLastUsed($feedId);
        $secondTimestamp = $this->getDatabase()
            ->queryPrepared('SELECT cfd_timestamp_last_used FROM ' . TBL_CALENDAR_FEEDS . ' WHERE cfd_id = ?', array($feedId))
            ->fetchColumn();

        $this->assertSame($firstTimestamp, $secondTimestamp);

        $oldTimestamp = date('Y-m-d H:i:s', time() - 7200);
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_CALENDAR_FEEDS . ' SET cfd_timestamp_last_used = ? WHERE cfd_id = ?',
            array($oldTimestamp, $feedId)
        );
        $service->touchLastUsed($feedId);
        $updatedTimestamp = $this->getDatabase()
            ->queryPrepared('SELECT cfd_timestamp_last_used FROM ' . TBL_CALENDAR_FEEDS . ' WHERE cfd_id = ?', array($feedId))
            ->fetchColumn();

        $this->assertNotSame($oldTimestamp, $updatedTimestamp);
        $this->assertNotEmpty($updatedTimestamp);
    }

    /**
     * Verify feed token hashes are excluded from logs and redacted for hooks.
     *
     * @testdox Calendar feed credentials stay out of the changelog and are redacted in hooks
     */
    public function testTokenHashIsExcludedFromChangelogAndHooks(): void
    {
        $settings = $GLOBALS['gSettingsManager'];
        $moduleEnabled = $settings->getBool('changelog_module_enabled');
        $othersEnabled = $settings->getBool('changelog_table_others');
        $settings->set('changelog_module_enabled', 1);
        $settings->set('changelog_table_others', 1);
        Entity::setLoggingEnabled(true);

        try {
            $this->assertContains('calendar_feeds', ChangelogService::$noLogTables);
            $this->assertFalse(ChangelogService::isTableLogged('calendar_feeds'));

            $fixture = $this->getFixture();
            $orgId = $this->getDefaultOrgId();
            $user = $this->createMember($fixture, $orgId, 'feeduser9');
            $service = new CalendarFeedService($this->getDatabase());
            $lastLogId = (int)$this->getDatabase()
                ->queryPrepared('SELECT COALESCE(MAX(log_id), 0) FROM ' . TBL_LOG_CHANGES)
                ->fetchColumn();

            $created = $service->createFeed($orgId, $user['usr_id'], 'No changelog');

            $feedLogCount = (int)$this->getDatabase()
                ->queryPrepared(
                    'SELECT COUNT(*) FROM ' . TBL_LOG_CHANGES . ' WHERE log_id > ? AND log_table = ?',
                    array($lastLogId, 'calendar_feeds')
                )
                ->fetchColumn();

            $this->assertSame(0, $feedLogCount);
            $this->assertContains('cfd_token_hash', $created['feed']->getSensitiveHookColumns());
        } finally {
            Entity::setLoggingEnabled(false);
            $settings->set('changelog_module_enabled', $moduleEnabled ? 1 : 0);
            $settings->set('changelog_table_others', $othersEnabled ? 1 : 0);
        }
    }

    /**
     * Verify revocation only affects feeds owned by the acting user in the organization.
     *
     * @testdox Revoking a feed is bound to its owner and organization
     */
    public function testRevokeIsBoundToOwnerAndOrganization(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $organization = new Organization($this->getDatabase(), $orgId);
        $user = $this->createMember($fixture, $orgId, 'feeduser10');
        $otherUser = $this->createMember($fixture, $orgId, 'feeduser11');
        $otherOrganization = $fixture->createAndSaveOrganization('Calendar Feed Other Org', 'cfdother');
        $service = new CalendarFeedService($this->getDatabase());
        $created = $service->createFeed($orgId, $user['usr_id'], 'Owner only');

        try {
            $service->revokeFeed((int)$created['feed']->getValue('cfd_id'), (int)$otherUser['usr_id'], $orgId);
            $this->fail('A foreign user must not be able to revoke the feed.');
        } catch (\Admidio\Infrastructure\Exception $e) {
            $this->assertSame('SYS_INVALID_PAGE_VIEW', $e->getTranslationId());
        }

        try {
            $service->revokeFeed((int)$created['feed']->getValue('cfd_id'), (int)$user['usr_id'], (int)$otherOrganization['org_id']);
            $this->fail('A foreign organization must not be able to revoke the feed.');
        } catch (\Admidio\Infrastructure\Exception $e) {
            $this->assertSame('SYS_INVALID_PAGE_VIEW', $e->getTranslationId());
        }

        $this->assertNotNull($service->authenticate($created['token'], $organization));
    }

    /**
     * Verify valid HTTP Basic credentials authenticate a feed request.
     *
     * @testdox Valid Basic credentials authenticate a feed request
     */
    public function testAuthorizeAcceptsValidBasicCredentials(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $organization = new Organization($this->getDatabase(), $orgId);
        $this->enableCalendarFeed($organization);
        $user = $this->createMember($fixture, $orgId, 'feeduser12');
        $service = new CalendarFeedService($this->getDatabase());
        $created = $service->createFeed($orgId, $user['usr_id'], 'Authenticated');

        $_SERVER['PHP_AUTH_USER'] = (string)$user['usr_login_name'];
        $_SERVER['PHP_AUTH_PW'] = $created['token'];
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        $this->setRequestScheme(true);

        $authService = new CalendarFeedAuthService($this->getDatabase());
        [$result, $output] = $this->authorizeCalendarFeed(
            $authService,
            (string)$organization->getValue('org_shortname')
        );

        $this->assertNotNull($result);
        $this->assertSame('', $output);
        $this->assertSame((int)$user['usr_id'], (int)$result['user']->getValue('usr_id'));
    }

    /**
     * Verify plain HTTP requests are rejected before the Basic challenge.
     *
     * @testdox A plain HTTP request does not reach the Basic challenge
     */
    public function testAuthorizeRejectsNonHttpsRequest(): void
    {
        $this->setRequestScheme(false);
        $authService = new CalendarFeedAuthService($this->getDatabase());

        [$result, $output] = $this->authorizeCalendarFeed($authService, '');

        $this->assertNull($result);
        $this->assertSame($GLOBALS['gL10n']->get('SYS_CALENDAR_FEED_HTTPS_REQUIRED'), $output);
    }

    /**
     * Verify requests without credentials receive a Basic authentication challenge.
     *
     * @testdox Missing credentials receive a Basic challenge
     */
    public function testAuthorizeSendsChallengeWithoutCredentials(): void
    {
        $this->setRequestScheme(true);
        unset(
            $_SERVER['PHP_AUTH_USER'],
            $_SERVER['PHP_AUTH_PW'],
            $_SERVER['HTTP_AUTHORIZATION'],
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        );
        $authService = new CalendarFeedAuthService($this->getDatabase());

        [$result, $output] = $this->authorizeCalendarFeed($authService, '');

        $this->assertNull($result);
        $this->assertSame($GLOBALS['gL10n']->get('SYS_CALENDAR_FEED_INVALID_TOKEN'), $output);
    }

    /**
     * Verify invalid tokens receive the same Basic authentication challenge.
     *
     * @testdox An invalid token receives a Basic challenge
     */
    public function testAuthorizeRejectsInvalidToken(): void
    {
        $fixture = $this->getFixture();
        $orgId = $this->getDefaultOrgId();
        $organization = new Organization($this->getDatabase(), $orgId);
        $this->enableCalendarFeed($organization);
        $user = $this->createMember($fixture, $orgId, 'feeduser13');

        $_SERVER['PHP_AUTH_USER'] = (string)$user['usr_login_name'];
        $_SERVER['PHP_AUTH_PW'] = 'admcf_invalid';
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        $this->setRequestScheme(true);

        $authService = new CalendarFeedAuthService($this->getDatabase());
        [$result, $output] = $this->authorizeCalendarFeed(
            $authService,
            (string)$organization->getValue('org_shortname')
        );

        $this->assertNull($result);
        $this->assertSame($GLOBALS['gL10n']->get('SYS_CALENDAR_FEED_INVALID_TOKEN'), $output);
    }

    /**
     * Verify token exports use the owner's organization and calendar permissions.
     *
     * @testdox Feed exports use the token owner's organization and calendar permissions
     */
    public function testFeedExportUsesTokenOwnerContext(): void
    {
        $db = $this->getDatabase();
        $fixture = $this->getFixture();
        $orgA = $fixture->createAndSaveOrganization('Feed Export A', 'cfdexpA');
        $orgB = $fixture->createAndSaveOrganization('Feed Export B', 'cfdexpB');
        $fixture->seedDefaultPreferences($orgA['org_id']);
        $fixture->seedDefaultPreferences($orgB['org_id']);
        $this->enableCalendarFeed(new Organization($db, $orgA['org_id']));
        $this->enableCalendarFeed(new Organization($db, $orgB['org_id']));

        $publicA = $fixture->createAndSaveCategory('Feed Public A', 'EVT', $orgA['org_id']);
        $memberA = $fixture->createAndSaveCategory('Feed Member A', 'EVT', $orgA['org_id']);
        $restrictedA = $fixture->createAndSaveCategory('Feed Restricted A', 'EVT', $orgA['org_id']);
        $publicB = $fixture->createAndSaveCategory('Feed Public B', 'EVT', $orgB['org_id']);

        $memberRole = $fixture->createAndSaveRoleWithRights('Feed Export Member', $orgA['org_id']);
        $restrictedRole = $fixture->createAndSaveRoleWithRights('Feed Export Restricted', $orgA['org_id']);
        $adminRoleA = $fixture->createAndSaveRoleWithRights('Feed Export Admin A', $orgA['org_id'], array('rol_events' => 1));
        $adminRoleB = $fixture->createAndSaveRoleWithRights('Feed Export Admin B', $orgB['org_id'], array('rol_events' => 1));
        (new RolesRights($db, 'category_view', $memberA['cat_id']))->saveRoles(array($memberRole['rol_id']));
        (new RolesRights($db, 'category_view', $restrictedA['cat_id']))->saveRoles(array($restrictedRole['rol_id']));

        $owner = $fixture->createAndSaveUser('feedexportowner', 'feedexportowner@example.local');
        $fixture->assignUserToRole($owner['usr_id'], $memberRole['rol_id']);
        $adminA = $fixture->createAndSaveUser('feedexportadmina', 'feedexportadmina@example.local');
        $fixture->assignUserToRole($adminA['usr_id'], $adminRoleA['rol_id']);
        $adminB = $fixture->createAndSaveUser('feedexportadminb', 'feedexportadminb@example.local');
        $fixture->assignUserToRole($adminB['usr_id'], $adminRoleB['rol_id']);
        $adminAUser = $this->loadUserInOrganization($adminA['usr_id'], $orgA['org_id']);
        $adminBUser = $this->loadUserInOrganization($adminB['usr_id'], $orgB['org_id']);

        // Create a test event in the given calendar and return its technical ID.
        $createEvent = function (
            User $admin,
            int $orgId,
            int $categoryId,
            string $headline,
            string $begin = '2030-06-01 10:00:00',
            string $end = '2030-06-01 11:00:00',
            array $additionalValues = array()
        ): int {
            $eventId = 0;
            $this->withCurrentUser($admin, $orgId, true, function () use (
                $categoryId,
                $headline,
                $begin,
                $end,
                $additionalValues,
                &$eventId
            ): void {
                $event = new Event($this->getDatabase());
                $event->setValue('dat_cat_id', $categoryId);
                $event->setValue('dat_headline', $headline);
                $event->setValue('dat_begin', $begin);
                $event->setValue('dat_end', $end);
                foreach ($additionalValues as $column => $value) {
                    $event->setValue($column, $value);
                }
                $event->save();
                $eventId = (int)$event->getValue('dat_id');
            });
            return $eventId;
        };
        $createEvent($adminAUser, $orgA['org_id'], $publicA['cat_id'], 'Public A Event');
        $createEvent($adminAUser, $orgA['org_id'], $memberA['cat_id'], 'Member A Event');
        $createEvent($adminAUser, $orgA['org_id'], $restrictedA['cat_id'], 'Restricted A Event');
        $createEvent($adminBUser, $orgB['org_id'], $publicB['cat_id'], 'Org B Event');

        $service = new CalendarFeedService($db);
        $aggregate = $service->createFeed($orgA['org_id'], $owner['usr_id'], 'Aggregate feed');
        $bound = $service->createFeed($orgA['org_id'], $owner['usr_id'], 'Bound feed', null, $memberA['cat_uuid']);

        $globalNames = array(
            'gCurrentUser', 'gCurrentUserId', 'gCurrentUserUUID', 'gCurrentOrganization',
            'gCurrentOrgId', 'gValidLogin', 'gSettingsManager', 'gProfileFields', 'gL10n', 'gTimezone'
        );
        $previousGlobals = array();
        foreach ($globalNames as $name) {
            $exists = array_key_exists($name, $GLOBALS);
            $previousGlobals[$name] = array($exists, $exists ? $GLOBALS[$name] : null);
        }

        try {
            $GLOBALS['gTimezone'] = 'UTC';
            $this->withCurrentUser($adminBUser, $orgB['org_id'], true, function () use (
                $db, $orgA, $owner, $aggregate, $bound, $publicA, $memberA, $adminAUser, $createEvent
            ): void {
                $exportFeed = function (string $token, string $categoryUuid = '') use ($db, $orgA, $owner): string {
                    $_SERVER['PHP_AUTH_USER'] = (string)$owner['usr_login_name'];
                    $_SERVER['PHP_AUTH_PW'] = $token;
                    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
                    $this->setRequestScheme(true);

                    $authService = new CalendarFeedAuthService($db);
                    [$result, $output] = $this->authorizeCalendarFeed($authService, (string)$orgA['org_shortname']);
                    $this->assertNotNull($result);
                    $this->assertSame('', $output);
                    $this->assertSame($orgA['org_id'], (int)$result['organization']->getValue('org_id'));
                    $this->assertSame($owner['usr_id'], (int)$result['user']->getValue('usr_id'));

                    $authService->establishContext($result);
                    $feedCategoryUuid = (string)$result['feed']->getValue('cfd_cat_uuid', 'database');
                    if ($feedCategoryUuid === '') {
                        $feedCategoryUuid = $categoryUuid;
                    }

                    ob_start();
                    try {
                        (new EventService($db))->exportICal('', $feedCategoryUuid, '', '', true, true);
                        $body = ob_get_clean();
                    } catch (\Throwable $exception) {
                        ob_end_clean();
                        throw $exception;
                    }
                    $this->assertIsString($body);
                    return $body;
                };

                $aggregateBody = $exportFeed($aggregate['token']);
                $this->assertStringContainsString('Public A Event', $aggregateBody);
                $this->assertStringContainsString('Member A Event', $aggregateBody);
                $this->assertStringNotContainsString('Restricted A Event', $aggregateBody);
                $this->assertStringNotContainsString('Org B Event', $aggregateBody);

                // A bound token ignores the requested calendar parameter and only exports its calendar.
                $boundBody = $exportFeed($bound['token'], $publicA['cat_uuid']);
                $this->assertStringContainsString('Member A Event', $boundBody);
                $this->assertStringNotContainsString('Public A Event', $boundBody);
                $this->assertStringNotContainsString('Restricted A Event', $boundBody);
                $this->assertStringNotContainsString('Org B Event', $boundBody);

                // A series whose master is outside the bound calendar must not disclose the master.
                $masterId = $createEvent(
                    $adminAUser,
                    $orgA['org_id'],
                    $publicA['cat_id'],
                    'Hidden Series Master',
                    '2030-07-01 10:00:00',
                    '2030-07-01 11:00:00',
                    array(
                        'dat_description' => 'Hidden master description',
                        'dat_location' => 'Hidden master location'
                    )
                );
                $recurrenceId = $this->withCurrentUser(
                    $adminAUser,
                    $orgA['org_id'],
                    true,
                    function () use ($db, $masterId): int {
                        $recurrence = (new EventRecurrenceRepository($db))->save(
                            $masterId,
                            new EventRecurrenceRule('daily')
                        );
                        $recurrenceId = (int)$recurrence->getValue('evr_id');
                        $master = new Event($db, $masterId);
                        $master->setValue('dat_evr_id', $recurrenceId);
                        $master->setValue('dat_recurrence_status', 'master');
                        $master->save();
                        return $recurrenceId;
                    }
                );
                $createEvent(
                    $adminAUser,
                    $orgA['org_id'],
                    $memberA['cat_id'],
                    'Visible Series Occurrence',
                    '2030-07-02 10:00:00',
                    '2030-07-02 11:00:00',
                    array(
                        'dat_evr_id' => $recurrenceId,
                        'dat_recurrence_status' => 'modified',
                        'dat_recurrence_original_begin' => '2030-07-02 10:00:00'
                    )
                );
                $createEvent(
                    $adminAUser,
                    $orgA['org_id'],
                    $memberA['cat_id'],
                    'Visible Generated Occurrence',
                    '2030-07-03 10:00:00',
                    '2030-07-03 11:00:00',
                    array(
                        'dat_evr_id' => $recurrenceId,
                        'dat_recurrence_status' => 'generated',
                        'dat_recurrence_original_begin' => '2030-07-03 10:00:00'
                    )
                );

                $scopedBody = $exportFeed($bound['token'], $publicA['cat_uuid']);
                $this->assertStringContainsString('Visible Series Occurrence', $scopedBody);
                $this->assertStringContainsString('Visible Generated Occurrence', $scopedBody);
                $this->assertStringNotContainsString('Hidden Series Master', $scopedBody);
                $this->assertStringNotContainsString('Hidden master description', $scopedBody);
                $this->assertStringNotContainsString('Hidden master location', $scopedBody);
                $this->assertStringNotContainsString('RRULE:', $scopedBody);
                $this->assertStringNotContainsString('RECURRENCE-ID', $scopedBody);
            });
        } finally {
            foreach ($previousGlobals as $name => [$exists, $value]) {
                unset($GLOBALS[$name]);
                if ($exists) {
                    $GLOBALS[$name] = $value;
                }
            }
        }
    }
}
