<?php

namespace Admidio\Tests\Support;

use RuntimeException;
use Throwable;

/**
 * PHP's built-in web server on a temporary loopback port
 *
 * The server writes its request log into a file instead of a pipe, so a long test run can never
 * block it on a full pipe buffer. A port is only accepted after the server answers a random probe
 * token, so the tests never talk to another process that took the port first.
 */
final class LoopbackServer
{
    /** Path the router scripts answer with the probe token, see tests/Http/probe.php. */
    public const PROBE_PATH = '/.admidio-http-probe';

    /** @var resource|null */
    private $process;

    /**
     * Keep the state of a server that answered its probe
     *
     * @param resource $process The proc_open() handle of the running server.
     * @param string $url Base URL of the server, without a trailing slash.
     * @param string $logFile File that receives the server's stdout and stderr.
     */
    private function __construct($process, public readonly string $url, public readonly string $logFile)
    {
        $this->process = $process;
    }

    /**
     * Start a server and wait until it answers on its port
     *
     * A server that cannot bind its port exits at once; it is then started again on a new port.
     *
     * @param string $router Router script that requires tests/Http/probe.php before anything else.
     * @param string $documentRoot Document root and working directory of the server.
     * @param string $logFile File that receives the server's output; it is created or appended to.
     * @param array<string,string> $ini Additional php.ini settings for the server process.
     * @param int $attempts How many ports to try before giving up.
     * @return self Returns the running server.
     */
    public static function start(string $router, string $documentRoot, string $logFile, array $ini = [], int $attempts = 5): self
    {
        $token = bin2hex(random_bytes(16));
        $environment = getenv();
        $environment['ADMIDIO_HTTP_PROBE'] = $token;
        $command = [PHP_BINARY];
        foreach ($ini as $name => $value) {
            array_push($command, '-d', $name . '=' . $value);
        }

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $address = self::freeAddress();
            // One handle for both streams, so their output cannot overwrite each other.
            $log = fopen($logFile, 'a');
            if ($log === false) {
                throw new RuntimeException('Cannot open the web server log: ' . $logFile);
            }
            $process = proc_open(
                array_merge($command, ['-S', $address, '-t', $documentRoot, $router]),
                [0 => ['pipe', 'r'], 1 => $log, 2 => $log],
                $pipes,
                $documentRoot,
                $environment
            );
            fclose($log);
            if ($process === false) {
                throw new RuntimeException('Cannot start the PHP built-in web server.');
            }
            fclose($pipes[0]);
            $server = new self($process, 'http://' . $address, $logFile);
            try {
                $ready = $server->waitUntilReady($token);
            } catch (Throwable $exception) {
                $server->stop();
                throw $exception;
            }
            if ($ready) {
                return $server;
            }
            $server->stop();
        }
        throw new RuntimeException('The PHP built-in web server did not start: ' . self::tail($logFile));
    }

    /**
     * Find a loopback address with a currently unused port
     *
     * The port is released again before the server binds it. Another process can take it in
     * between; start() detects that and retries.
     *
     * @return string Returns host and port, e.g. 127.0.0.1:41234.
     */
    private static function freeAddress(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $error);
        if ($socket === false) {
            throw new RuntimeException('Cannot reserve a loopback port: ' . $error);
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        return $address;
    }

    /**
     * Wait until this server, and not a foreign one, answers the probe
     *
     * @param string $token Random token the server's router must return for the probe path.
     * @return bool Returns false if the server exited, e.g. because the port was taken.
     */
    private function waitUntilReady(string $token): bool
    {
        // curl, like HttpClient, so the probe does not depend on allow_url_fopen.
        $probe = curl_init($this->url . self::PROBE_PATH);
        curl_setopt_array($probe, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 1,
        ]);
        $deadline = microtime(true) + 10;
        do {
            if (!$this->isRunning()) {
                return false;
            }
            if (curl_exec($probe) === $token) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('The PHP built-in web server did not become ready: ' . self::tail($this->logFile));
    }

    /**
     * Tell whether the server process is still running
     *
     * @return bool Returns true while the process has not exited.
     */
    public function isRunning(): bool
    {
        return $this->process !== null && proc_get_status($this->process)['running'];
    }

    /**
     * Read the complete output the server has written so far
     *
     * @return string Returns the log, or an empty string if it is missing.
     */
    public function log(): string
    {
        return is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
    }

    /**
     * Stop the server and release its process handle; calling it again is harmless
     *
     * A server that does not end within five seconds of SIGTERM, e.g. in a long request, is killed.
     */
    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }
        if ($this->isRunning()) {
            proc_terminate($this->process);
            $deadline = microtime(true) + 5;
            while ($this->isRunning() && microtime(true) < $deadline) {
                usleep(20000);
            }
            if ($this->isRunning()) {
                proc_terminate($this->process, 9);
            }
        }
        proc_close($this->process);
        $this->process = null;
    }

    /**
     * Stop a server that was not stopped explicitly, e.g. after exit() in a test
     */
    public function __destruct()
    {
        $this->stop();
    }

    /**
     * Return the end of a log file for an error message
     *
     * @param string $logFile The server's log file.
     * @return string Returns at most the last 2000 bytes.
     */
    private static function tail(string $logFile): string
    {
        $log = is_file($logFile) ? (string) file_get_contents($logFile) : '';
        return substr($log, -2000);
    }
}
