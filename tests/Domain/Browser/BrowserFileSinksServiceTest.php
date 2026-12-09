<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Tests\Browser\Fakes\Downloads\RecordingDownloadFileSink;
use DDD\Tests\Browser\Fakes\ThrowingBrowserFileSink;
use PHPUnit\Framework\TestCase;

/** The type of foreign bytes comes from the bytes; without a sink nothing is stored */
class BrowserFileSinksServiceTest extends TestCase
{
    public function testTheTypeIsReadFromTheBytesNeverFromTheClaim(): void
    {
        $browserFileSinksService = new BrowserFileSinksService();
        $pngBytes = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAC0lEQVR4nGNgwAQAABQAAX3+Hu4AAAAASUVORK5CYII=', true);
        self::assertSame('image/png', $browserFileSinksService->detectContentType($pngBytes, 'text/html'));
        self::assertSame('image/svg+xml', $browserFileSinksService->detectContentType('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>', 'image/png'));
        self::assertSame('font/woff2', $browserFileSinksService->detectContentType('wOF2' . str_repeat("\x00", 40), null));
        self::assertSame('text/css', $browserFileSinksService->detectContentType('body { color: #005e3f; }', 'text/css; charset=utf-8'));
        self::assertNotSame('text/css', $browserFileSinksService->detectContentType('<html><script>alert(1)</script></html>', 'text/css'), 'HTML is never a stylesheet because a server said so');
    }

    public function testAFileNameKeepsOnlySafeCharacters(): void
    {
        $browserFileSinksService = new BrowserFileSinksService();
        self::assertSame('logo.svg', $browserFileSinksService->sanitizeFileName('../../etc/logo.svg', 'asset'));
        self::assertSame('Brand-Logo-2026.png', $browserFileSinksService->sanitizeFileName('Brand Logo 2026.png', 'asset'));
        self::assertSame('asset-1', $browserFileSinksService->sanitizeFileName('..', 'asset-1'));
    }

    public function testWithoutASinkTheFileIsRefused(): void
    {
        $browserFileSinksService = new BrowserFileSinksService();
        $browserFileSinksService->setFileSinks([]);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setBytes('{}');
        $browserStoredFile = $browserFileSinksService->storeFile($browserFileToStore, new BrowserFileSinkContext());
        self::assertFalse($browserStoredFile->isStored());
        self::assertSame('no file sink is set up', $browserStoredFile->refusalReason);
    }

    public function testASinkThatThrowsRefusesTheFileInsteadOfFailing(): void
    {
        $browserFileSinksService = new BrowserFileSinksService();
        $browserFileSinksService->setFileSinks([new ThrowingBrowserFileSink()]);
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->setBytes('{}');
        $errorLogBefore = ini_set('error_log', '/dev/null');
        try {
            $browserStoredFile = $browserFileSinksService->storeFile($browserFileToStore, new BrowserFileSinkContext());
        } finally {
            ini_set('error_log', (string)$errorLogBefore);
        }
        self::assertFalse($browserStoredFile->isStored());
        self::assertSame('the file could not be stored', $browserStoredFile->refusalReason);
    }

    public function testAForeignSvgReachesTheSinkOnlyAsTheSanitisersCleanCopy(): void
    {
        $recordingDownloadFileSink = new RecordingDownloadFileSink();
        $browserFileSinksService = new BrowserFileSinksService();
        $browserFileSinksService->setFileSinks([$recordingDownloadFileSink]);
        $rawSvg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><rect width="4" height="4" fill="#005e3f"/></svg>';
        $browserFileToStore = $this->buildFileToStore('logo.svg', $rawSvg, 'image/svg+xml');
        $rawSha256 = $browserFileToStore->getOrComputeSha256();

        $browserStoredFile = $browserFileSinksService->storeFile($browserFileToStore, new BrowserFileSinkContext());

        self::assertTrue($browserStoredFile->isStored());
        $storedSvg = $recordingDownloadFileSink->storedBytesByPath['web/example.com/assets/logo.svg'];
        self::assertStringContainsString('<rect', $storedSvg);
        self::assertStringNotContainsString('<script', $storedSvg);
        self::assertStringNotContainsString('onload', $storedSvg);
        self::assertNotSame($rawSha256, $browserStoredFile->sha256, 'the hash is the clean copy\'s');
    }

    public function testAnSvgWithEntitiesIsRefusedAndNothingIsStored(): void
    {
        $recordingDownloadFileSink = new RecordingDownloadFileSink();
        $browserFileSinksService = new BrowserFileSinksService();
        $browserFileSinksService->setFileSinks([$recordingDownloadFileSink]);
        $entitySvg = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "aaaaaaaa">]><svg xmlns="http://www.w3.org/2000/svg"><text>&a;</text></svg>';

        $browserStoredFile = $browserFileSinksService->storeFile($this->buildFileToStore('bomb.svg', $entitySvg, 'image/svg+xml'), new BrowserFileSinkContext());

        self::assertFalse($browserStoredFile->isStored());
        self::assertStringStartsWith('the SVG was refused by the SVG sanitiser', (string)$browserStoredFile->refusalReason);
        self::assertSame([], $recordingDownloadFileSink->storedBytesByPath);
    }

    public function testOtherFilesAndOwnSvgsKeepTheirBytes(): void
    {
        $recordingDownloadFileSink = new RecordingDownloadFileSink();
        $browserFileSinksService = new BrowserFileSinksService();
        $browserFileSinksService->setFileSinks([$recordingDownloadFileSink]);
        $pageHtml = '<html><script>x()</script></html>';
        $browserFileSinksService->storeFile($this->buildFileToStore('page.html', $pageHtml, 'text/html'), new BrowserFileSinkContext());
        $ownSvg = '<svg xmlns="http://www.w3.org/2000/svg"><script>own()</script></svg>';
        $ownFileToStore = $this->buildFileToStore('own.svg', $ownSvg, 'image/svg+xml');
        $ownFileToStore->isUntrusted = false;
        $browserFileSinksService->storeFile($ownFileToStore, new BrowserFileSinkContext());

        self::assertSame($pageHtml, $recordingDownloadFileSink->storedBytesByPath['web/example.com/assets/page.html'], 'HTML is stored untrusted, not executed');
        self::assertSame($ownSvg, $recordingDownloadFileSink->storedBytesByPath['web/example.com/assets/own.svg']);
    }

    protected function buildFileToStore(string $fileName, string $bytes, string $contentType): BrowserFileToStore
    {
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->targetFolder = 'web/example.com/assets';
        $browserFileToStore->fileName = $fileName;
        $browserFileToStore->contentType = $contentType;
        $browserFileToStore->setBytes($bytes);
        return $browserFileToStore;
    }
}
