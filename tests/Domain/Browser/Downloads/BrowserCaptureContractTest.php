<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Repo\Argus\Browser\Renderer\ArgusBrowserRendererHealth;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use PHPUnit\Framework\TestCase;

/** The contract additions of the page download: capture, files packets, the request fields, timeouts, health features */
class BrowserCaptureContractTest extends TestCase
{
    public function testACaptureAnswerGivesThePageFactsAndTheFileList(): void
    {
        $browserSessionAnswer = $this->answer(BrowserRendererContract::SESSION_ACTION_ANALYSE, (object)[
            'reason' => 'OK',
            'captureId' => 'cap-9',
            'heldBytes' => 2048,
            'page' => (object)[
                'url' => 'https://www.example.com/a',
                'statusCode' => 200,
                'title' => 'A',
                'language' => 'de',
                'canonical' => 'https://www.example.com/a',
                'wordCount' => 321,
                'jsonLdTypes' => ['Organization'],
                'headings' => [(object)['level' => 2, 'text' => 'Sponsors']],
                'openGraph' => (object)['og:image' => 'https://www.example.com/og.png', 'bad' => ['x']],
                'links' => [(object)['url' => 'https://www.example.com/b', 'text' => 'B', 'internal' => true], (object)['text' => 'no url']],
            ],
            'files' => [
                (object)['fileId' => 'f1', 'role' => 'logo', 'name' => 'logo.svg', 'held' => true, 'sha256' => str_repeat('b', 64), 'usedAs' => ['logo', 'icon'], 'renderedWidth' => 120, 'alt' => ''],
                (object)['role' => 'image', 'name' => 'without id'],
            ],
            'skipped' => [(object)['kind' => 'media', 'name' => 'film.mp4', 'reason' => 'endless stream']],
            'note' => 'two files were left out',
        ]);

        $browserCapture = $browserSessionAnswer->capture;
        self::assertSame('cap-9', $browserCapture->captureId);
        self::assertSame(2048, $browserCapture->heldBytes);
        self::assertSame('de', $browserCapture->page->language);
        self::assertSame(['Organization'], $browserCapture->page->jsonLdTypes);
        self::assertSame(1, $browserCapture->page->openGraphTags->count(), 'a tag that is no scalar is left out');
        self::assertSame(1, $browserCapture->page->links->count(), 'a link without a URL is left out');
        self::assertTrue($browserCapture->page->links->first()->isInternal);
        self::assertSame(1, $browserCapture->files->count(), 'a file without an id is left out');
        $browserCaptureFile = $browserCapture->files->first();
        self::assertTrue($browserCaptureFile->isHeld);
        self::assertTrue($browserCaptureFile->hasKnownHash());
        self::assertTrue($browserCaptureFile->isMadeByRenderer());
        self::assertSame(['logo', 'icon'], $browserCaptureFile->usedAs);
        self::assertSame('', $browserCaptureFile->alt, 'an empty alt is kept (a decorative picture)');
        self::assertSame('media', $browserCapture->skippedFiles->first()->role, 'the renderer\'s kind is read as role');
        self::assertSame('two files were left out', $browserSessionAnswer->analysisNote);
        self::assertNull($browserSessionAnswer->assetFiles ?? null, 'a capture is no asset export');
    }

    public function testAFilesPacketGivesTheBytesAndTheOpenIds(): void
    {
        $browserSessionAnswer = $this->answer(BrowserRendererContract::SESSION_ACTION_FILES, (object)[
            'reason' => 'OK',
            'files' => [(object)['fileId' => 'f1', 'size' => 3, 'content' => base64_encode('abc')], (object)['fileId' => 'f2', 'content' => '%%%']],
            'remaining' => ['f3'],
            'missing' => ['f4'],
        ]);

        self::assertSame(2, $browserSessionAnswer->packetFiles->count());
        self::assertSame('abc', $browserSessionAnswer->packetFiles->first()->decodeBytes());
        self::assertNull($browserSessionAnswer->packetFiles->getElements()[1]->decodeBytes(), 'unreadable bytes are null, never garbage');
        self::assertSame(['f3'], $browserSessionAnswer->remainingFileIds);
        self::assertSame(['f4'], $browserSessionAnswer->missingFileIds);
        self::assertNull($browserSessionAnswer->capture ?? null);
    }

    public function testTheRequestCarriesTheCaptureFields(): void
    {
        $captureRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ANALYSE, 'k');
        $captureRequest->analysisName = BrowserRendererContract::ANALYSIS_CAPTURE;
        $captureRequest->parts = ['html', 'screenshot'];
        $captureRequest->images = 'all';
        $rendererBody = $captureRequest->toRendererBody();
        self::assertSame('capture', $rendererBody['name']);
        self::assertSame(['html', 'screenshot'], $rendererBody['parts']);
        self::assertSame('all', $rendererBody['images']);

        $filesRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_FILES, 'k');
        $filesRequest->captureId = 'cap-9';
        $filesRequest->fileIds = ['f1', 'f2'];
        $rendererBody = $filesRequest->toRendererBody();
        self::assertSame('cap-9', $rendererBody['captureId']);
        self::assertSame(['f1', 'f2'], $rendererBody['fileIds']);
        self::assertContains(BrowserRendererContract::SESSION_ACTION_FILES, BrowserRendererContract::SESSION_ACTIONS);

        $navigateRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_NAVIGATE, null);
        $navigateRequest->device = 'mobile';
        self::assertSame('mobile', $navigateRequest->toRendererBody()['device']);
    }

    public function testCaptureAndFilesWaitLongerThanTheRenderer(): void
    {
        $browserRendererService = new BrowserRendererService();
        $captureRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ANALYSE, 'k');
        $captureRequest->analysisName = BrowserRendererContract::ANALYSIS_CAPTURE;
        self::assertGreaterThanOrEqual(BrowserRendererService::CAPTURE_TIMEOUT_SECONDS, $browserRendererService->findSessionActionTimeoutSeconds($captureRequest));
        $filesRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_FILES, 'k');
        self::assertGreaterThanOrEqual(BrowserRendererService::FILES_TIMEOUT_SECONDS, $browserRendererService->findSessionActionTimeoutSeconds($filesRequest));
        $snapshotRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_SNAPSHOT, 'k');
        self::assertLessThan(BrowserRendererService::FILES_TIMEOUT_SECONDS, $browserRendererService->findSessionActionTimeoutSeconds($snapshotRequest));
    }

    public function testTheHealthAnswerNamesTheFeatures(): void
    {
        $argusBrowserRendererHealth = new ArgusBrowserRendererHealth();
        $callResponseData = (object)['status' => 'ready', 'contractVersion' => '1.4.0', 'role' => 'all', 'features' => [BrowserRendererContract::FEATURE_PAGE_CAPTURE, BrowserRendererContract::FEATURE_FILE_FETCH, 7, '']];
        $argusBrowserRendererHealth->handleLoadResponse($callResponseData);

        self::assertSame([BrowserRendererContract::FEATURE_PAGE_CAPTURE, BrowserRendererContract::FEATURE_FILE_FETCH], $argusBrowserRendererHealth->features);
        self::assertTrue($argusBrowserRendererHealth->hasFeature(BrowserRendererContract::FEATURE_PAGE_CAPTURE));
        self::assertFalse($argusBrowserRendererHealth->hasFeature('somethingElse'));
    }

    public function testThePictureRolesAreTheImageRoles(): void
    {
        self::assertContains(BrowserCaptureFile::ROLE_LOGO, BrowserCaptureFile::PICTURE_ROLES);
        self::assertNotContains(BrowserCaptureFile::ROLE_STYLESHEET, BrowserCaptureFile::PICTURE_ROLES);
    }

    protected function answer(string $action, object $data): BrowserSessionAnswer
    {
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->action = $action;
        $browserSessionAnswer->fillFromRendererData($data);
        return $browserSessionAnswer;
    }
}
