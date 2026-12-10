<?php

namespace Admidio\Documents\Service;

// Loaded only in the isolated download test process: CLI PHP does not retain headers.
function header(string $header): void
{
    $GLOBALS['documentDownloadHeaders'][] = $header;
}

// CLI PHP doesn't send a status code, so the test records it.
function http_response_code(int $responseCode = 0): int|bool
{
    if ($responseCode > 0) {
        $GLOBALS['documentDownloadStatus'] = $responseCode;
    }
    return $GLOBALS['documentDownloadStatus'] ?? 200;
}
