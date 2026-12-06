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

    /**
     * Every method that has a body sends the form, whatever the case of the method name
     *
     * @param string $method HTTP method as the caller writes it.
     * @dataProvider methodsWithBody
     * @testdox The form is sent as body with method $method
     */
    public function testFormIsSentAsBodyForEveryMethodWithBody(string $method): void
    {
        $form = ['text' => 'Grüße & + = ?', 'filters' => ['first', 'second']];
        $response = (new HttpClient(self::$url))->request('/echo', $form, $method)->json();
        $this->assertSame(strtoupper($method), $response['method']);
        $this->assertSame($form, $response['body']);
    }

    /**
     * Methods that send the form as request body
     *
     * @return array<string,array{string}> Returns the method names, one per data set.
     */
    public static function methodsWithBody(): array
    {
        return ['POST' => ['POST'], 'lowercase post' => ['post'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE']];
    }

    /**
     * HEAD returns at once instead of waiting for a body until the request times out
     *
     * @testdox HEAD returns the headers without a body
     */
    public function testHeadReturnsHeadersWithoutBody(): void
    {
        $start = microtime(true);
        $response = (new HttpClient(self::$url))->request('/echo', [], 'head');
        $this->assertSame(200, $response->status);
        $this->assertSame('first, second', $response->header('X-Test-Value'));
        $this->assertSame('', $response->body);
        $this->assertLessThan(5, microtime(true) - $start, 'HEAD must not wait for a body.');
    }

    /**
     * A form the request cannot carry and an unknown method fail instead of being dropped silently
     *
     * @param array<string,string> $form Form fields of the request.
     * @param string $method HTTP method of the request.
     * @param string $message Part of the expected exception message.
     * @dataProvider rejectedRequests
     * @testdox Requests that would lose data are rejected
     */
    public function testRequestsThatWouldLoseDataAreRejected(array $form, string $method, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new HttpClient(self::$url))->request('/echo', $form, $method);
    }

    /**
     * Requests the client must refuse
     *
     * @return array<string,array{array<string,string>,string,string}> Returns form, method and expected message per data set.
     */
    public static function rejectedRequests(): array
    {
        return [
            'GET with a form' => [['a' => '1'], 'GET', 'take their parameters in the path'],
            'HEAD with a form' => [['a' => '1'], 'HEAD', 'take their parameters in the path'],
            'unknown method' => [[], 'OPTIONS', 'Unsupported HTTP test method'],
        ];
    }

    /**
     * A fragment without a charset declaration is read as UTF-8, so text queries with umlauts match
     *
     * @testdox An HTML fragment is parsed as UTF-8
     */
    public function testHtmlFragmentIsParsedAsUtf8(): void
    {
        $xpath = (new HttpClient(self::$url))->request('/fragment')->xpath();
        $this->assertSame('Grüße aus Österreich', $xpath->query('//p[@class="greeting"]')->item(0)->textContent);
        $this->assertSame(1, $xpath->query('//p[contains(., "Grüße")]')->length);
    }

    /**
     * An empty body fails with a clear message instead of a ValueError from DOMDocument
     *
     * @testdox An empty body is not parsed as HTML
     */
    public function testEmptyBodyIsNotParsedAsHtml(): void
    {
        $response = (new HttpClient(self::$url))->request('/echo', [], 'HEAD');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty body of an HTTP 200 response');
        $response->xpath();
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
