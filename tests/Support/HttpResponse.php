<?php

namespace Admidio\Tests\Support;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * Status, headers and body of one response of the HTTP test client
 */
final class HttpResponse
{
    /** @param array<string,list<string>> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): string
    {
        return implode(', ', $this->headers[strtolower($name)] ?? []);
    }

    public function json(): array
    {
        return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Parse the body as HTML for XPath queries
     *
     * The body is read as UTF-8 even without a charset declaration, as Admidio sends it; libxml
     * would otherwise read a fragment as ISO-8859-1.
     *
     * @return DOMXPath Returns the XPath object of the parsed document.
     */
    public function xpath(): DOMXPath
    {
        if ($this->body === '') {
            throw new RuntimeException('Cannot parse the empty body of an HTTP ' . $this->status . ' response as HTML.');
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">' . $this->body);
            return new DOMXPath($document);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
