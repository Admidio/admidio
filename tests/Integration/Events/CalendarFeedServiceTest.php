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
use Admidio\Events\Service\CalendarFeedAuthService;
use Admidio\Events\Service\CalendarFeedService;
use Admidio\Infrastructure\Entity\Entity;
use Admidio\Organizations\Entity\Organization;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use DateTime;

class CalendarFeedServiceTest extends DatabaseTestCase
{
    private array $serverBackup = array();

    /**
     * Keep the process-wide server and response state isolated between tests.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->serverBackup = $_SERVER;
        http_response_code(200);
    }

    /**
     * Restore the server and response state changed by the authentication tests.
     * @return void
     */
    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        http_response_code(200);
        parent::tearDown();
    }

    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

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
     * @param string $orgShortName Optional organization short name from the request.
     * @return array{0: array|null, 1: string, 2: int|false} Result, response body and HTTP status.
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

        return array($result, $output, http_response_code());
    }

    /**
     * Configure the server variables for an HTTPS or plain HTTP test request.
     * @param bool $https Whether the request should look like HTTPS.
     * @return void
     */
    private function setRequestScheme(bool $https): void
    {
        unset($_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_SSL']);

        if ($https) {
            $_SERVER['HTTPS'] = 'on';
            $_SERVER['SERVER_PORT'] = 443;
        } else {
            unset($_SERVER['HTTPS']);
            $_SERVER['SERVER_PORT'] = 80;
        }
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
        [$result, $output, $status] = $this->authorizeCalendarFeed(
            $authService,
            (string)$organization->getValue('org_shortname')
        );

        $this->assertNotNull($result);
        $this->assertSame(200, $status);
        $this->assertSame('', $output);
        $this->assertSame((int)$user['usr_id'], (int)$result['user']->getValue('usr_id'));
    }

    /**
     * @testdox A plain HTTP request does not reach the Basic challenge
     */
    public function testAuthorizeRejectsNonHttpsRequest(): void
    {
        $this->setRequestScheme(false);
        $authService = new CalendarFeedAuthService($this->getDatabase());

        [$result, $output, $status] = $this->authorizeCalendarFeed($authService, '');

        $this->assertNull($result);
        $this->assertSame(403, $status);
        $this->assertNotSame('', $output);
    }

    /**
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

        [$result, $output, $status] = $this->authorizeCalendarFeed($authService, '');

        $this->assertNull($result);
        $this->assertSame(401, $status);
        $this->assertNotSame('', $output);
    }

    /**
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
        [$result, $output, $status] = $this->authorizeCalendarFeed(
            $authService,
            (string)$organization->getValue('org_shortname')
        );

        $this->assertNull($result);
        $this->assertSame(401, $status);
        $this->assertNotSame('', $output);
    }
}
