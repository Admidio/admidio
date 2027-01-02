<?php

namespace Admidio\Tests\Integration\Events;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Route level HTTP tests for the production calendar feed endpoint.
 *
 * The tests start the PHP built-in server with an isolated bootstrap that supplies
 * predictable feed data while using the unchanged modules/events.php router.
 */
class CalendarFeedHttpTest extends TestCase
{
    private static Process $server;
    private static string $directory;
    private static string $baseUrl;

    /**
     * Start a temporary PHP built-in server for the events router.
     * @return void
     */
    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 3);
        self::$directory = sys_get_temp_dir() . '/admidio-calendar-feed-http-' . bin2hex(random_bytes(8));
        mkdir(self::$directory . '/modules', 0700, true);
        mkdir(self::$directory . '/system', 0700, true);
        // Copy the production router unchanged and provide a controlled common.php beside it.
        copy($root . '/modules/events.php', self::$directory . '/modules/events.php');
        copy($root . '/tests/fixtures/calendar-feed/common.php', self::$directory . '/system/common.php');
        [self::$server, self::$baseUrl] = self::startServer(self::$directory);
    }

    /**
     * Start a temporary PHP built-in server for a copy of the events router.
     *
     * @param string $directory Temporary document root containing the router and bootstrap.
     * @return array{0: Process, 1: string} Started server process and router base URL.
     */
    private static function startServer(string $directory): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new \RuntimeException('Cannot bind HTTP test server: ' . $errorMessage);
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $root = dirname(__DIR__, 3);
        $environment = array_merge($_ENV, getenv() ?: array(), array(
            'ADMIDIO_CALENDAR_FEED_HTTP_TEST_ROOT' => $root
        ));
        $server = new Process(
            [PHP_BINARY, '-S', $address, '-t', $directory],
            $root,
            $environment
        );
        $server->setTimeout(10);
        $server->start();
        if (!$server->waitUntil(static fn ($type, $output) => str_contains($output, 'Development Server'))) {
            throw new \RuntimeException('HTTP test server did not start: ' . $server->getErrorOutput());
        }

        return array($server, 'http://' . $address . '/modules/events.php?');
    }

    /**
     * Copy a directory tree into a temporary test document root.
     *
     * @param string $source Source directory to copy.
     * @param string $target Destination directory that should be created.
     * @return void
     */
    private static function copyDirectory(string $source, string $target): void
    {
        mkdir($target, 0700, true);
        foreach (new \DirectoryIterator($source) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            if ($entry->isDir()) {
                self::copyDirectory($entry->getPathname(), $target . '/' . $entry->getFilename());
            } else {
                copy($entry->getPathname(), $target . '/' . $entry->getFilename());
            }
        }
    }

    /**
     * Remove a temporary directory tree created for an HTTP test.
     *
     * @param string $directory Directory that should be removed.
     * @return void
     */
    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if (!$entry->isLink() && $entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($directory);
    }

    /**
     * Stop the temporary HTTP server and remove its fixture directory.
     * @return void
     */
    public static function tearDownAfterClass(): void
    {
        if (isset(self::$server)) {
            self::$server->stop();
        }
        if (isset(self::$directory)) {
            self::removeDirectory(self::$directory);
        }
    }

    /**
     * Convert the raw response header lines into a lower-case header map.
     * @param array<int,string> $headerLines Raw header lines of the response.
     * @return array<string,string>
     */
    private static function headerMap(array $headerLines): array
    {
        $headers = array();
        foreach (array_slice($headerLines, 1) as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
        }

        return $headers;
    }

    /**
     * Send one request to the production events router.
     * @param array<string,string> $query Query parameters for the request.
     * @param array<int,string> $headers Additional HTTP request headers.
     * @return array{status: int, headers: array<string,string>, body: string, serverError: string}
     */
    private function request(array $query, array $headers = array()): array
    {
        return $this->requestUrl(
            self::$baseUrl,
            array_merge(array('mode' => 'feed'), $query),
            $headers
        );
    }

    /**
     * Send one HTTP request to a router URL.
     * @param string $baseUrl Router URL including the query separator.
     * @param array<string,string> $query Query parameters for the request.
     * @param array<int,string> $headers Additional HTTP request headers.
     * @param Process|null $server Server process whose error output should be included.
     * @return array{status: int, headers: array<string,string>, body: string, serverError: string}
     */
    private function requestUrl(string $baseUrl, array $query, array $headers = array(), ?Process $server = null): array
    {
        $context = stream_context_create(array(
            'http' => array(
                'timeout' => 5,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headers)
            )
        ));
        $body = file_get_contents($baseUrl . http_build_query($query), false, $context);
        $this->assertIsString($body);
        $headerLines = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : $http_response_header;
        $this->assertIsArray($headerLines);
        $this->assertNotEmpty($headerLines);
        $this->assertMatchesRegularExpression('/^HTTP\/\S+\s+(\d{3})/', $headerLines[0], 'No HTTP status line was received.');
        preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerLines[0], $matches);

        return array(
            'status' => (int)$matches[1],
            'headers' => self::headerMap($headerLines),
            'body' => $body,
            'serverError' => trim(($server ?? self::$server)->getIncrementalErrorOutput())
        );
    }

    /**
     * Return request scenarios and expected responses for the feed route.
     * @return array<string,array{0: array<string,string>, 1: array<int,string>, 2: int, 3: string, 4: array<string,string>}>
     */
    public static function feedRequests(): array
    {
        $credentials = 'Authorization: Basic ' . base64_encode('feeduser:valid-token');

        return array(
            'direct HTTPS' => array(
                array('_test_https' => 'on'),
                array($credentials),
                200,
                'HTTP feed sentinel',
                array(
                    'content-type' => 'text/calendar; charset=utf-8',
                    'cache-control' => 'private',
                    'vary' => 'Authorization'
                )
            ),
            'REQUEST_SCHEME HTTPS' => array(
                array('_test_scheme' => 'https'),
                array($credentials),
                200,
                'HTTP feed sentinel',
                array(
                    'content-type' => 'text/calendar; charset=utf-8',
                    'cache-control' => 'private',
                    'vary' => 'Authorization'
                )
            ),
            'requested category UUID uses generic download filename' => array(
                array('_test_https' => 'on', 'cat_uuid' => '44444444-4444-4444-8444-444444444444'),
                array($credentials),
                200,
                'HTTP feed sentinel',
                array(
                    'content-type' => 'text/calendar; charset=utf-8',
                    'content-disposition' => 'inline; filename="HTTP Calendar Feed Org.ics"; filename*=UTF-8\'\'HTTP%20Calendar%20Feed%20Org.ics',
                    'cache-control' => 'private',
                    'vary' => 'Authorization'
                )
            ),
            'plain HTTP' => array(
                array(),
                array($credentials),
                403,
                'SYS_CALENDAR_FEED_HTTPS_REQUIRED',
                array('content-type' => 'text/plain; charset=utf-8')
            ),
            'SERVER_PORT 443 without HTTPS' => array(
                array('_test_port' => '443'),
                array($credentials),
                403,
                'SYS_CALENDAR_FEED_HTTPS_REQUIRED',
                array('content-type' => 'text/plain; charset=utf-8')
            ),
            'forged forwarded headers' => array(
                array(),
                array($credentials, 'X-Forwarded-Proto: https', 'X-Forwarded-SSL: on'),
                403,
                'SYS_CALENDAR_FEED_HTTPS_REQUIRED',
                array('content-type' => 'text/plain; charset=utf-8')
            ),
            'missing credentials' => array(
                array('_test_https' => 'on'),
                array(),
                401,
                'SYS_CALENDAR_FEED_INVALID_TOKEN',
                array(
                    'content-type' => 'text/plain; charset=utf-8',
                    'www-authenticate' => 'Basic realm="Admidio calendar", charset="UTF-8"'
                )
            ),
            'invalid token' => array(
                array('_test_https' => 'on'),
                array('Authorization: Basic ' . base64_encode('feeduser:wrong-token')),
                401,
                'SYS_CALENDAR_FEED_INVALID_TOKEN',
                array(
                    'content-type' => 'text/plain; charset=utf-8',
                    'www-authenticate' => 'Basic realm="Admidio calendar", charset="UTF-8"'
                )
            ),
            'export failure' => array(
                array('_test_https' => 'on'),
                array($credentials, 'X-Test-Fail: 1'),
                500,
                'SYS_CALENDAR_FEED_ERROR',
                array(
                    'content-type' => 'text/plain; charset=utf-8',
                    'cache-control' => 'no-store'
                )
            )
        );
    }

    /**
     * Verify the feed route status, headers and plain text response for a request scenario.
     *
     * @param array<string,string> $query Query parameters sent to the router.
     * @param array<int,string> $requestHeaders Additional HTTP request headers.
     * @param int $expectedStatus Expected HTTP status code.
     * @param string $expectedBody Text expected in the response body.
     * @param array<string,string> $expectedHeaders Expected response headers.
     * @dataProvider feedRequests
     * @testdox The feed route returns the expected status, headers and plain text body
     */
    public function testFeedRouteResponse(
        array $query,
        array $requestHeaders,
        int $expectedStatus,
        string $expectedBody,
        array $expectedHeaders
    ): void {
        $response = $this->request($query, $requestHeaders);
        $diagnostic = "\nResponse body:\n" . $response['body'];
        if ($response['serverError'] !== '') {
            $diagnostic .= "\nServer output:\n" . $response['serverError'];
        }

        $this->assertSame($expectedStatus, $response['status'], $diagnostic);
        $this->assertStringContainsString($expectedBody, $response['body'], $diagnostic);
        $this->assertStringNotContainsString('secret internal export detail', $response['body'], $diagnostic);
        foreach ($expectedHeaders as $name => $value) {
            $this->assertArrayHasKey($name, $response['headers'], $diagnostic);
            $this->assertSame($value, $response['headers'][$name], $diagnostic);
        }
        if ($expectedStatus === 200) {
            $this->assertArrayNotHasKey('pragma', $response['headers'], $diagnostic);
        }
        if ($expectedStatus === 500) {
            $this->assertStringNotContainsString('HTTP feed sentinel', $response['body'], $diagnostic);
        }
    }

    /**
     * Verify normal export and subscribe filenames do not expose hidden calendar or event names.
     *
     * @testdox Public export filenames only use names from the visible export scope
     */
    public function testNormalExportFilenameDoesNotLeakHiddenNames(): void
    {
        $cases = array(
            'hidden calendar export' => array(
                'export',
                array('cat_uuid' => '44444444-4444-4444-8444-444444444444'),
                'attachment'
            ),
            'hidden calendar subscribe' => array(
                'subscribe',
                array('cat_uuid' => '44444444-4444-4444-8444-444444444444'),
                'inline'
            ),
            'hidden event export' => array(
                'export',
                array('dat_uuid' => '55555555-5555-4555-8555-555555555555'),
                'attachment'
            )
        );

        foreach ($cases as $label => [$mode, $parameters, $disposition]) {
            $response = $this->requestUrl(
                self::$baseUrl,
                array_merge(array('mode' => $mode), $parameters)
            );

            $this->assertSame(200, $response['status'], $label . ': ' . $response['body']);
            $this->assertSame(
                $disposition . '; filename="HTTP Calendar Feed Org.ics"; filename*=UTF-8\'\'HTTP%20Calendar%20Feed%20Org.ics',
                $response['headers']['content-disposition'] ?? '',
                $label
            );
            $this->assertStringNotContainsString('Restricted Secret Calendar', $response['headers']['content-disposition'] ?? '', $label);
            $this->assertStringNotContainsString('Restricted Secret Headline', $response['headers']['content-disposition'] ?? '', $label);
            $this->assertStringContainsString('HTTP feed sentinel', $response['body'], $label);
        }
    }

    /**
     * Verify a database connection failure during the production bootstrap follows the feed error contract.
     *
     * @testdox Production bootstrap database failures return a generic feed error without caching
     */
    public function testProductionBootstrapDatabaseFailureUsesFeedErrorResponse(): void
    {
        $root = dirname(__DIR__, 3);
        $directory = sys_get_temp_dir() . '/admidio-calendar-feed-bootstrap-' . bin2hex(random_bytes(8));
        $server = null;
        try {
            mkdir($directory . '/modules', 0700, true);
            mkdir($directory . '/system', 0700, true);
            mkdir($directory . '/adm_my_files/logs', 0700, true);
            copy($root . '/modules/events.php', $directory . '/modules/events.php');
            copy($root . '/system/common.php', $directory . '/system/common.php');
            self::copyDirectory($root . '/system/bootstrap', $directory . '/system/bootstrap');
            symlink($root . '/vendor', $directory . '/vendor');

            $engine = $_ENV['TEST_DATABASE_ENGINE'] ?? $_SERVER['TEST_DATABASE_ENGINE'] ?? getenv('TEST_DATABASE_ENGINE');
            $dbType = $engine === 'postgres' ? 'pgsql' : 'mysql';
            file_put_contents($directory . '/adm_my_files/config.php', "<?php\n"
                . '$gDbType = ' . var_export($dbType, true) . ";\n"
                . '$g_tbl_praefix = "adm";' . "\n"
                . '$g_adm_srv = "127.0.0.1";' . "\n"
                . '$g_adm_port = 1;' . "\n"
                . '$g_adm_db = "admidio_test";' . "\n"
                . '$g_adm_usr = "admidio";' . "\n"
                . '$g_adm_pw = "admidio_test";' . "\n"
                . '$g_root_path = "https://admidio.test";' . "\n"
                . '$gTimezone = "UTC";' . "\n");

            [$server, $baseUrl] = self::startServer($directory);

            $feedResponse = $this->requestUrl($baseUrl, array('mode' => 'feed'), array(), $server);
            $this->assertSame(500, $feedResponse['status'], $feedResponse['body']);
            $this->assertSame('text/plain; charset=utf-8', $feedResponse['headers']['content-type'] ?? '');
            $this->assertSame('no-store', $feedResponse['headers']['cache-control'] ?? '');
            $this->assertSame('The calendar feed could not be generated.', $feedResponse['body']);
            $this->assertStringNotContainsString('SQLSTATE', $feedResponse['body']);

            $normalResponse = $this->requestUrl($baseUrl, array('mode' => 'cards'), array(), $server);
            $this->assertSame(200, $normalResponse['status']);
            $this->assertNotSame('The calendar feed could not be generated.', $normalResponse['body']);
            $this->assertNotSame('no-store', $normalResponse['headers']['cache-control'] ?? '');
        } finally {
            if ($server instanceof Process) {
                $server->stop();
            }
            self::removeDirectory($directory);
        }
    }
}
