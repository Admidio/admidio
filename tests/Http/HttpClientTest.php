<?php

namespace Admidio\Tests\Http;

use Admidio\Tests\Support\AdmidioTestCase;
use Admidio\Tests\Support\HttpClient;
use Admidio\Tests\Support\LoopbackServer;
use RuntimeException;

/**
 * The HTTP client against a small transport fixture on its own loopback server, without Admidio
 */
class HttpClientTest extends AdmidioTestCase
{
    private static ?LoopbackServer $server = null;
    private static string $url;

    /**
     * Start the transport fixture on its own loopback server, without an Admidio installation
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $log = tempnam(sys_get_temp_dir(), 'admidio-http-transport-');
        try {
            self::$server = LoopbackServer::start(__DIR__ . '/fixtures/transport.php', __DIR__ . '/fixtures', $log);
        } catch (\Throwable $exception) {
            unlink($log);
            throw $exception;
        }
        self::$url = self::$server->url;
    }

    /**
     * Stop the transport server and remove its log
     */
    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            self::$server->stop();
            unlink(self::$server->logFile);
            self::$server = null;
        }
        parent::tearDownAfterClass();
    }

    public function testRedirectIsReturnedWithoutFollowingIt(): void
    {
        $response = (new HttpClient(self::$url))->request('/redirect');
        $this->assertSame(303, $response->status);
        $this->assertSame('/echo', $response->header('Location'));
        $this->assertSame('Redirect response', $response->body);
    }

    /**
     * The server writes its output into a file, so more output than a pipe buffer holds never blocks it
     *
     * @testdox The server keeps answering after its output exceeds a pipe buffer
     */
    public function testServerKeepsAnsweringAfterItsOutputExceedsAPipeBuffer(): void
    {
        $browser = new HttpClient(self::$url);
        for ($request = 1; $request <= 20; $request++) {
            $this->assertSame('noise', $browser->request('/noise')->body, 'Request ' . $request);
        }
        $this->assertGreaterThan(128 * 1024, strlen(self::$server->log()));
    }

    public function testCookiesPersistOnlyWithinTheirBrowser(): void
    {
        $browser = new HttpClient(self::$url);
        $this->assertStringContainsString('HttpOnly', $browser->request('/cookie')->header('Set-Cookie'));
        $this->assertSame('browser-state', $browser->request('/echo')->json()['cookie']);
        $this->assertNull((new HttpClient(self::$url))->request('/echo')->json()['cookie']);
    }

    public function testFormEncodingAndMethodResetBetweenRequests(): void
    {
        $browser = new HttpClient(self::$url);
        $form = ['text' => 'Grüße & + = ?', 'filters' => ['first', 'second']];
        $response = $browser->request('/echo', $form, 'POST')->json();
        $this->assertSame('POST', $response['method']);
        $this->assertSame($form, $response['form']);
        $this->assertSame('DELETE', $browser->request('/echo', [], 'DELETE')->json()['method']);
        $response = $browser->request('/echo')->json();
        $this->assertSame('GET', $response['method']);
        $this->assertSame([], $response['form']);
    }

    public function testHeadersAreCaseInsensitiveAndDoNotLeakBetweenRequests(): void
    {
        $browser = new HttpClient(self::$url);
        $response = $browser->request('/echo');
        $this->assertSame('first, second', $response->header('x-TEST-value'));
        $this->assertSame('', $response->header('missing'));
        $this->assertSame('', $browser->request('/redirect')->header('X-Test-Value'));
    }

    /** @dataProvider invalidPaths */
    public function testExternalUrlsAreRejected(string $path): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('only paths within the test installation');
        (new HttpClient(self::$url))->request($path);
    }

    public static function invalidPaths(): array
    {
        return [
            'absolute URL' => ['http://example.invalid/'],
            'protocol-relative URL' => ['//example.invalid/'],
            'relative path' => ['system/login.php'],
        ];
    }
}
