<?php

namespace Admidio\Tests\Unit\Documents;

use Admidio\Documents\Entity\File;
use Admidio\Documents\Service\DocumentsService;
use Admidio\Tests\Support\AdmidioTestCase;

class DocumentsDownloadTest extends AdmidioTestCase
{
    /**
     * Exercise the download method with the real MIME type and viewability lookup.
     * Only database access and header emission are replaced.
     *
     * @dataProvider downloadTypes
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDownloadHeaders(string $filename, bool $inline, string $disposition, string $mimeType, ?string $contentDisposition = null): void
    {
        require __DIR__ . '/Support/download-headers.php';
        $GLOBALS['documentDownloadHeaders'] = array();

        $contents = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.domain)</script></svg>';
        $path = tempnam(sys_get_temp_dir(), 'admidio-download-');

        try {
            file_put_contents($path, $contents);

            $file = $this->getMockBuilder(File::class)
                ->disableOriginalConstructor()
                ->onlyMethods(array('getFullFilePath', 'getValue'))
                ->getMock();
            $file->method('getFullFilePath')->willReturn($path);
            $file->method('getValue')->willReturnCallback(function (string $column) use ($filename) {
                $this->assertSame('fil_name', $column);
                return $filename;
            });

            $service = $this->getMockBuilder(DocumentsService::class)
                ->disableOriginalConstructor()
                ->onlyMethods(array('prepareFileDownload'))
                ->getMock();
            $service->expects($this->once())->method('prepareFileDownload')->with('file-uuid')->willReturn($file);

            ob_start();
            try {
                $service->downloadFile('file-uuid', $inline);
                $body = ob_get_contents();
            } finally {
                ob_end_clean();
            }

            $headers = $GLOBALS['documentDownloadHeaders'];
            // The name is sent as ASCII fallback (filename) and as UTF-8 (filename*, RFC 6266)
            $expectedDisposition = $contentDisposition ?? 'Content-Disposition: ' . $disposition
                . '; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
            $this->assertContains($expectedDisposition, $headers);
            $this->assertContains('Content-Type: ' . $mimeType, $headers);
            $this->assertContains('X-Content-Type-Options: nosniff', $headers);
            $this->assertContains('Content-Length: ' . strlen($contents), $headers);
            $this->assertContains('Accept-Ranges: bytes', $headers);
            $this->assertSame($contents, $body);
        } finally {
            unlink($path);
        }
    }

    /**
     * A media player requests parts of a file (HTTP range requests). Only the requested part should be sent,
     * unknown or multiple ranges get the whole file and ranges outside the file the status 416.
     *
     * @dataProvider rangeRequests
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRangeRequests(string $range, int $status, string $expectedBody, ?string $contentRange, string $contents = '0123456789abcdefghij', string $method = 'GET', ?string $ifRange = null): void
    {
        require __DIR__ . '/Support/download-headers.php';
        $GLOBALS['documentDownloadHeaders'] = array();
        $GLOBALS['documentDownloadStatus'] = null;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_RANGE'] = $range;
        if ($ifRange !== null) {
            $_SERVER['HTTP_IF_RANGE'] = $ifRange;
        }

        $path = tempnam(sys_get_temp_dir(), 'admidio-download-');

        try {
            file_put_contents($path, $contents);

            $file = $this->getMockBuilder(File::class)
                ->disableOriginalConstructor()
                ->onlyMethods(array('getFullFilePath', 'getValue'))
                ->getMock();
            $file->method('getFullFilePath')->willReturn($path);
            $file->method('getValue')->willReturn('video.mp4');

            $service = $this->getMockBuilder(DocumentsService::class)
                ->disableOriginalConstructor()
                ->onlyMethods(array('prepareFileDownload'))
                ->getMock();
            $service->expects($this->once())->method('prepareFileDownload')->with('file-uuid')->willReturn($file);

            ob_start();
            try {
                $service->downloadFile('file-uuid', true);
                $body = ob_get_contents();
            } finally {
                ob_end_clean();
            }

            $headers = $GLOBALS['documentDownloadHeaders'];
            $this->assertSame($status, $GLOBALS['documentDownloadStatus'] ?? 200);
            $this->assertContains('Accept-Ranges: bytes', $headers);
            $this->assertSame($expectedBody, $body);
            if ($status === 416) {
                $this->assertContains('Content-Range: bytes */' . strlen($contents), $headers);
            } else {
                $this->assertContains('Content-Length: ' . strlen($expectedBody), $headers);
            }
            if ($contentRange !== null) {
                $this->assertContains('Content-Range: ' . $contentRange, $headers);
            }
        } finally {
            unset($_SERVER['HTTP_RANGE']);
            unlink($path);
        }
    }

    /**
     * Parts larger than 10 MB are sent chunk by chunk. The chunks must be sent in the right order
     * and the part must end exactly at the requested byte.
     *
     * @dataProvider largeFileRanges
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testLargeFileIsSentInChunks(string $range, int $start, int $length): void
    {
        require __DIR__ . '/Support/download-headers.php';
        $GLOBALS['documentDownloadHeaders'] = array();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_RANGE'] = $range;

        // 11 MB with a different byte at every position of a chunk, so a wrong order would be noticed
        $contents = '';
        for ($i = 0; $i < 11 * 4; $i++) {
            $contents .= str_repeat(chr(65 + $i % 26), 256 * 1024 - 1) . chr(48 + $i % 10);
        }
        $path = tempnam(sys_get_temp_dir(), 'admidio-download-');

        try {
            file_put_contents($path, $contents);

            $file = $this->getMockBuilder(File::class)
                ->disableOriginalConstructor()
                ->onlyMethods(array('getFullFilePath', 'getValue'))
                ->getMock();
            $file->method('getFullFilePath')->willReturn($path);
            $file->method('getValue')->willReturn('video.mp4');

            $service = $this->getMockBuilder(DocumentsService::class)
                ->disableOriginalConstructor()
                ->onlyMethods(array('prepareFileDownload'))
                ->getMock();
            $service->method('prepareFileDownload')->willReturn($file);

            // the chunks are flushed from the inner buffer into the outer one
            ob_start();
            ob_start();
            try {
                $service->downloadFile('file-uuid', true);
            } finally {
                ob_end_flush();
                $body = ob_get_clean();
            }

            $this->assertSame(strlen(substr($contents, $start, $length)), strlen($body));
            $this->assertSame(md5(substr($contents, $start, $length)), md5($body));
            $this->assertContains('Content-Length: ' . $length, $GLOBALS['documentDownloadHeaders']);
        } finally {
            unset($_SERVER['HTTP_RANGE'], $_SERVER['REQUEST_METHOD']);
            unlink($path);
        }
    }

    /**
     * A file that was renamed or deleted after the access check must lead to an exception before any header
     * is sent, so the user gets an error message instead of a broken download.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMissingFileThrowsBeforeHeaders(): void
    {
        require __DIR__ . '/Support/download-headers.php';
        $GLOBALS['documentDownloadHeaders'] = array();
        $GLOBALS['documentDownloadStatus'] = null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_RANGE'] = 'bytes=0-4';
        // the exception translates its message, the test only needs the translation id
        $GLOBALS['gL10n'] = new class {
            public function get(string $textId, array $params = array()): string
            {
                return $textId;
            }
        };
        if (!isset($GLOBALS['gLogger'])) {
            $GLOBALS['gLogger'] = new \Psr\Log\NullLogger();
        }

        $file = $this->getMockBuilder(File::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array('getFullFilePath', 'getValue'))
            ->getMock();
        $file->method('getFullFilePath')->willReturn(sys_get_temp_dir() . '/admidio-download-renamed-' . uniqid());
        $file->method('getValue')->willReturn('video.mp4');

        $service = $this->getMockBuilder(DocumentsService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array('prepareFileDownload'))
            ->getMock();
        $service->method('prepareFileDownload')->willReturn($file);

        ob_start();
        try {
            $service->downloadFile('file-uuid', true);
            $this->fail('An exception was expected.');
        } catch (\Admidio\Infrastructure\Exception $exception) {
            $this->assertSame('SYS_FILE_NOT_EXIST', $exception->getTranslationId());
        } finally {
            $body = ob_get_clean();
            unset($_SERVER['HTTP_RANGE'], $_SERVER['REQUEST_METHOD']);
        }

        $this->assertSame(array(), $GLOBALS['documentDownloadHeaders']);
        $this->assertNull($GLOBALS['documentDownloadStatus']);
        $this->assertSame('', $body);
    }

    public static function largeFileRanges(): array
    {
        $size = 11 * 1024 * 1024;
        return array(
            'whole file' => array('', 0, $size),
            'from the middle of a chunk to the end' => array('bytes=100000-', 100000, $size - 100000),
            'part over chunk borders that ends within a chunk' => array('bytes=5-10485765', 5, 10485761),
        );
    }

    public static function rangeRequests(): array
    {
        return array(
            'no range' => array('', 200, '0123456789abcdefghij', null),
            'first bytes' => array('bytes=0-4', 206, '01234', 'bytes 0-4/20'),
            'part in the middle' => array('bytes=10-14', 206, 'abcde', 'bytes 10-14/20'),
            'open end' => array('bytes=15-', 206, 'fghij', 'bytes 15-19/20'),
            'end after the file end' => array('bytes=18-100', 206, 'ij', 'bytes 18-19/20'),
            'last bytes' => array('bytes=-3', 206, 'hij', 'bytes 17-19/20'),
            'more last bytes than the file has' => array('bytes=-50', 206, '0123456789abcdefghij', 'bytes 0-19/20'),
            'whole file as range' => array('bytes=0-', 206, '0123456789abcdefghij', 'bytes 0-19/20'),
            'start after the file end' => array('bytes=20-', 416, '', null),
            'start after the end' => array('bytes=5-2', 416, '', null),
            'zero last bytes' => array('bytes=-0', 416, '', null),
            'multiple ranges get the whole file' => array('bytes=0-1,5-6', 200, '0123456789abcdefghij', null),
            'other unit gets the whole file' => array('items=0-4', 200, '0123456789abcdefghij', null),
            'invalid range gets the whole file' => array('bytes=a-b', 200, '0123456789abcdefghij', null),
            'empty file' => array('', 200, '', null, ''),
            'range of an empty file' => array('bytes=0-', 416, '', null, ''),
            'unit in upper case' => array('BYTES=0-4', 206, '01234', 'bytes 0-4/20'),
            'unit in mixed case' => array('Bytes=10-14', 206, 'abcde', 'bytes 10-14/20'),
            // without a validator the If-Range condition can't be checked, so the whole file is sent
            'If-Range with an entity tag' => array('bytes=0-4', 200, '0123456789abcdefghij', null, '0123456789abcdefghij', 'GET', '"abc"'),
            'If-Range with a date' => array('bytes=0-4', 200, '0123456789abcdefghij', null, '0123456789abcdefghij', 'GET', 'Wed, 21 Oct 2026 07:28:00 GMT'),
            // only GET requests get a part of the file
            'HEAD with range' => array('bytes=0-4', 200, '0123456789abcdefghij', null, '0123456789abcdefghij', 'HEAD'),
            'POST with range' => array('bytes=0-4', 200, '0123456789abcdefghij', null, '0123456789abcdefghij', 'POST'),
            'HEAD with range after the file end' => array('bytes=50-', 200, '0123456789abcdefghij', null, '0123456789abcdefghij', 'HEAD'),
        );
    }

    public static function downloadTypes(): array
    {
        return array(
            // SVG uploads are blocked. Existing files must still be served as generic attachments.
            'existing SVG view request' => array('payload.svg', true, 'attachment', 'application/octet-stream'),
            'existing uppercase SVG view request' => array('payload.SVG', true, 'attachment', 'application/octet-stream'),
            'existing SVG download' => array('payload.svg', false, 'attachment', 'application/octet-stream'),
            'PNG preview' => array('image.png', true, 'inline', 'image/png'),
            'PNG download' => array('image.png', false, 'attachment', 'image/png'),
            'PDF preview' => array('document.pdf', true, 'inline', 'application/pdf'),
            'text preview with active markup' => array('document.txt', true, 'inline', 'text/plain'),
            'archive view request' => array('archive.zip', true, 'attachment', 'application/zip'),
            'unknown file type' => array('document.unknown', true, 'attachment', 'application/octet-stream'),
            // Umlauts: ASCII fallback with ae/oe/ue/ss, the real name in filename*
            'umlauts in the file name' => array(
                'Müller Übung.pdf',
                false,
                'attachment',
                'application/pdf',
                'Content-Disposition: attachment; filename="Mueller Uebung.pdf"; filename*=UTF-8\'\'M%C3%BCller%20%C3%9Cbung.pdf'
            ),
            'umlauts in the file name, preview' => array(
                'Sind die Lichter angezündet.pdf',
                true,
                'inline',
                'application/pdf',
                'Content-Disposition: inline; filename="Sind die Lichter angezuendet.pdf"; filename*=UTF-8\'\'Sind%20die%20Lichter%20angez%C3%BCndet.pdf'
            ),
            // quotes, percent signs and backslashes must not break the header of the fallback name
            'quotes, percent sign and backslash in the file name' => array(
                'A "b" 50% \\c.pdf',
                false,
                'attachment',
                'application/pdf',
                'Content-Disposition: attachment; filename="A _b_ 50_ _c.pdf"; filename*=UTF-8\'\'A%20%22b%22%2050%25%20%5Cc.pdf'
            ),
        );
    }
}
