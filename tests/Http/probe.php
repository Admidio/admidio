<?php

// Answer the readiness probe of tests/Support/LoopbackServer.php with this server's random token,
// so the tests can tell their own server from another process that took the same port.
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/.admidio-http-probe') {
    header('Content-Type: text/plain');
    echo (string) getenv('ADMIDIO_HTTP_PROBE');
    exit;
}
