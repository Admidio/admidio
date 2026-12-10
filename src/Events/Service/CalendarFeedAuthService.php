<?php
namespace Admidio\Events\Service;

use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Organizations\Entity\Organization;
use Admidio\ProfileFields\ValueObjects\ProfileFields;

/**
 * HTTP Basic authentication for token based calendar feeds.
 *
 * The login name is the Admidio login name of the user and the password is
 * the feed token. The service never falls back to the normal HTML login.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class CalendarFeedAuthService
{
    private CalendarFeedService $feedService;

    /**
     * Create the calendar feed authentication service.
     * @param Database $database Database connection used for feed authentication.
     */
    public function __construct(private readonly Database $database)
    {
        $this->feedService = new CalendarFeedService($database);
    }

    /**
     * Authenticate an HTTP request for a calendar feed.
     *
     * On any failure the corresponding HTTP response is sent and null is returned.
     * The caller must not continue in that case.
     *
     * @param string $organizationShortName Optional organization short name from the request.
     * @return array{feed: \Admidio\Events\Entity\CalendarFeed, user: \Admidio\Users\Entity\User, organization: Organization}|null
     * @throws Exception
     */
    public function authorize(string $organizationShortName): ?array
    {
        if (!$this->isHttpsRequest()) {
            $this->sendError(403, 'SYS_CALENDAR_FEED_HTTPS_REQUIRED');
            return null;
        }

        $credentials = $this->getBasicCredentials();
        if ($credentials === null) {
            $this->sendChallenge();
            return null;
        }

        $organization = $this->resolveOrganization($organizationShortName);
        if ($organization === null) {
            $this->sendChallenge();
            return null;
        }

        $settings = $organization->getSettingsManager();
        if ($settings->getInt('events_module_enabled') === 0) {
            $this->sendError(403, 'SYS_MODULE_DISABLED');
            return null;
        }
        if (!$settings->getBool('events_ical_export_enabled')) {
            $this->sendError(403, 'SYS_ICAL_DISABLED');
            return null;
        }

        $authentication = $this->feedService->authenticate($credentials['password'], $organization);
        if ($authentication === null) {
            $this->sendChallenge();
            return null;
        }

        $loginName = (string)$authentication['user']->getValue('usr_login_name', 'database');
        if ($loginName === '' || strcasecmp($loginName, $credentials['username']) !== 0) {
            $this->sendChallenge();
            return null;
        }

        $authentication['organization'] = $organization;
        $this->feedService->touchLastUsed((int)$authentication['feed']->getValue('cfd_id'));

        return $authentication;
    }

    /**
     * Make the authenticated user the current user for the rest of the request.
     *
     * This is the same context the normal login establishes, so the event
     * repository applies the regular visibility rules of that user.
     *
     * @param array{feed: \Admidio\Events\Entity\CalendarFeed, user: \Admidio\Users\Entity\User, organization: Organization} $authentication
     * @throws Exception
     */
    public function establishContext(array $authentication): void
    {
        $organization = $authentication['organization'];
        $user = $authentication['user'];
        $orgId = (int)$organization->getValue('org_id');
        $settings = $organization->getSettingsManager();

        // Build the replacement objects before detaching the session globals. If one of the
        // constructors fails, the caller's context is still complete and the feed error handler
        // can report a normal 500 response.
        $profileFields = new ProfileFields($this->database, $orgId);
        $language = new Language($settings->getString('system_language'), true);

        // common.php binds these globals by reference to objects stored in the caller's session.
        // Detach them before assigning the feed context, so this request cannot write another
        // organization, user or language back into that session.
        unset(
            $GLOBALS['gCurrentOrganization'],
            $GLOBALS['gSettingsManager'],
            $GLOBALS['gProfileFields'],
            $GLOBALS['gCurrentUser'],
            $GLOBALS['gL10n']
        );

        $GLOBALS['gCurrentOrganization'] = $organization;
        $GLOBALS['gSettingsManager'] = $settings;
        $GLOBALS['gCurrentOrgId'] = $orgId;
        $GLOBALS['gProfileFields'] = $profileFields;
        $GLOBALS['gCurrentUser'] = $user;
        $GLOBALS['gCurrentUserId'] = (int)$user->getValue('usr_id');
        $GLOBALS['gCurrentUserUUID'] = $user->getValue('usr_uuid');
        $GLOBALS['gValidLogin'] = true;
        $GLOBALS['gL10n'] = $language;
    }

    /**
     * Check whether the current request reached the application over HTTPS.
     *
     * The configured HTTPS constant only describes the scheme of the installation URL and
     * cannot detect a direct HTTP request to a server that is also configured for HTTPS.
     * Check the request itself and accept the usual reverse-proxy headers.
     */
    private function isHttpsRequest(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strcasecmp((string)$_SERVER['HTTPS'], 'off') !== 0) {
            return true;
        }
        if (isset($_SERVER['REQUEST_SCHEME']) && strcasecmp((string)$_SERVER['REQUEST_SCHEME'], 'https') === 0) {
            return true;
        }
        if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        $forwardedProto = (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        foreach (explode(',', $forwardedProto) as $protocol) {
            if (strcasecmp(trim($protocol), 'https') === 0) {
                return true;
            }
        }

        return isset($_SERVER['HTTP_X_FORWARDED_SSL'])
            && strcasecmp((string)$_SERVER['HTTP_X_FORWARDED_SSL'], 'on') === 0;
    }

    /**
     * Read the Basic credentials from the different server variants.
     * @return array{username: string, password: string}|null
     */
    private function getBasicCredentials(): ?array
    {
        if (isset($_SERVER['PHP_AUTH_USER'])) {
            return array(
                'username' => (string)$_SERVER['PHP_AUTH_USER'],
                'password' => (string)($_SERVER['PHP_AUTH_PW'] ?? '')
            );
        }

        $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($authorization === '' || !preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)\s*$/i', $authorization, $matches)) {
            return null;
        }

        $decoded = base64_decode($matches[1], true);
        if ($decoded === false) {
            return null;
        }

        $separator = strpos($decoded, ':');
        if ($separator === false) {
            return null;
        }

        return array(
            'username' => substr($decoded, 0, $separator),
            'password' => substr($decoded, $separator + 1)
        );
    }

    /**
     * Resolve the organization of a feed. Without a short name the current
     * organization of the request is used.
     * @param string $shortName Organization short name from the request.
     * @throws Exception
     */
    private function resolveOrganization(string $shortName): ?Organization
    {
        if ($shortName === '' && isset($GLOBALS['gCurrentOrganization']) && $GLOBALS['gCurrentOrganization'] instanceof Organization) {
            $organization = $GLOBALS['gCurrentOrganization'];
        } else {
            $organization = new Organization($this->database, $shortName);
        }

        if ((int)$organization->getValue('org_id') === 0) {
            return null;
        }

        return $organization;
    }

    /**
     * Send a Basic challenge. Calendar clients must never receive the HTML login.
     */
    public function sendChallenge(): void
    {
        global $gL10n;

        http_response_code(401);
        if (!headers_sent()) {
            header('WWW-Authenticate: Basic realm="Admidio calendar", charset="UTF-8"');
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo $gL10n->get('SYS_CALENDAR_FEED_INVALID_TOKEN');
    }

    /**
     * Send a plain text error response.
     * @param int $statusCode HTTP status code of the response.
     * @param string $translationId Translation ID used as the response text.
     */
    private function sendError(int $statusCode, string $translationId): void
    {
        global $gL10n;

        http_response_code($statusCode);
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo $gL10n->get($translationId);
    }
}
