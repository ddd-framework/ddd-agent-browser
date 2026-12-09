<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadWorkService;
use DDD\Tests\Browser\Fakes\Downloads\ScriptedFetch;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadAnswersService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadReportsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use DDD\Infrastructure\Exceptions\ConflictException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The download job end to end on a scripted renderer, rows in memory and a recording sink: folders and names,
 * the manifest, dedupe without a transfer, one failing file never stops the others, time slices, resume at the
 * offset, a new session after SESSION_GONE, BUSY waits, the site's loop guard, stop and resume, no size refusal.
 */
class BrowserDownloadJobTest extends TestCase
{
    protected const string PAGE_URL = 'https://www.example.com/about-us';

    protected const string PAGE_HTML = '<html><head><title>About us</title></head><body><h1>About us</h1><p>We build bikes for everyone.</p></body></html>';

    protected const string STYLESHEET_SHA256 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected WiredBrowserDownloadsService $wiredBrowserDownloadsService;

    protected function setUp(): void
    {
        $this->wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        foreach (glob(rtrim(sys_get_temp_dir(), '/') . '/browser-downloads/file-*.part') ?: [] as $partFile) {
            @unlink($partFile);
        }
    }

    public function testAPageJobStoresItsFilesInThePageFolderAndWritesTheManifest(): void
    {
        $this->scriptPageCapture(static::PAGE_URL, 'cap-1', [
            $this->captureFile('f1', BrowserCaptureFile::ROLE_HTML, 'page.html', null, true),
            $this->captureFile('f2', BrowserCaptureFile::ROLE_SCREENSHOT, 'screenshot-1.png', null, true),
            $this->captureFile('f3', BrowserCaptureFile::ROLE_IMAGE, 'team.jpg', 'https://www.example.com/img/team.jpg'),
            $this->captureFile('f4', BrowserCaptureFile::ROLE_STYLESHEET, 'site.css', 'https://www.example.com/site.css', false, static::STYLESHEET_SHA256),
            $this->captureFile('f5', BrowserCaptureFile::ROLE_IMAGE, 'gone.png', 'https://www.example.com/img/gone.png'),
            $this->captureFile('f6', BrowserCaptureFile::ROLE_LOGO, 'logo.svg', null, true),
        ], [(object)['role' => 'media', 'name' => 'film.mp4', 'sourceUrl' => 'https://www.example.com/film.mp4', 'reason' => 'stream without an end']]);
        $this->scriptFilesPacket(['f1' => static::PAGE_HTML, 'f2' => "\x89PNG\r\n\x1a\nscreen", 'f6' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>']);
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->addFetch('https://www.example.com/img/team.jpg', ScriptedFetch::whole("\xFF\xD8\xFF\xE0team", 'image/jpeg'));
        $scriptedRenderer->addFetch('https://www.example.com/img/gone.png', ScriptedFetch::failed(null, 404));
        $recordingSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;
        $recordingSink->knownPathsBySha256[static::STYLESHEET_SHA256] = 'web/example.com/assets/site-aaaaaaaa.css';

        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]);
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, true, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame([$browserDownload->getPublicKey()], $this->wiredBrowserDownloadsService->endedJobs, 'a job that ends in a worker run tells its conversation');
        $pageFolder = 'web/example.com/pages/about-us';
        foreach (['page.html', 'screenshot-1.png', 'page.md', 'manifest.json'] as $pageFileName) {
            self::assertArrayHasKey($pageFolder . '/' . $pageFileName, $recordingSink->storedBytesByPath, $pageFileName . ' lies in the page folder');
        }
        self::assertArrayHasKey('web/example.com/logo.svg', $recordingSink->storedBytesByPath, 'the logo lies in the site folder');
        $assetPaths = $this->findStoredPathsContaining('web/example.com/assets/');
        self::assertSame(1, count($assetPaths));
        self::assertMatchesRegularExpression('~^web/example\.com/assets/team-[0-9a-f]{8}\.jpg$~', $assetPaths[0], 'a site file carries its hash in the name');
        self::assertSame(static::PAGE_HTML, $recordingSink->storedBytesByPath[$pageFolder . '/page.html'], 'the held bytes arrive unchanged');
        self::assertStringContainsString('We build bikes for everyone.', $recordingSink->storedBytesByPath[$pageFolder . '/page.md']);
        self::assertStringContainsString('Source: ' . static::PAGE_URL, $recordingSink->storedBytesByPath[$pageFolder . '/page.md']);

        self::assertSame(['https://www.example.com/img/team.jpg@0', 'https://www.example.com/img/gone.png@0'], $scriptedRenderer->receivedFetches, 'the file the drive holds is not fetched');
        $statesByName = $this->findFileStatesByName((int)$browserDownload->id);
        self::assertSame(BrowserDownloadFile::STATE_DUPLICATE, $statesByName['site.css']);
        self::assertSame(BrowserDownloadFile::STATE_FAILED, $statesByName['gone.png'], 'the 404 fails only its own file');
        self::assertSame(BrowserDownloadFile::STATE_STORED, $statesByName['team.jpg']);
        self::assertSame(BrowserDownloadFile::STATE_FAILED, $statesByName['film.mp4'], 'a file the renderer left out has a row with its reason');
        self::assertSame(BrowserDownloadFile::STATE_STORED, $statesByName['page.md']);

        $manifest = json_decode($recordingSink->storedBytesByPath[$pageFolder . '/manifest.json'], true);
        self::assertSame(static::PAGE_URL, $manifest['source']['url']);
        self::assertSame('desktop', $manifest['source']['device']);
        self::assertSame('About us', $manifest['page']['title']);
        self::assertSame([['level' => 1, 'text' => 'About us']], $manifest['page']['headings']);
        self::assertTrue($manifest['foreignContent']['value']);
        $manifestStates = array_column($manifest['files'], 'state', 'path');
        self::assertSame(BrowserDownloadFile::STATE_DUPLICATE, $manifestStates['web/example.com/assets/site-aaaaaaaa.css'], 'the manifest points at the drive copy');
        self::assertSame(1, $manifest['totals'][BrowserCaptureFile::ROLE_STYLESHEET]['count']);
        self::assertSame(0, $manifest['totals'][BrowserCaptureFile::ROLE_STYLESHEET]['bytes'], 'a duplicate adds no stored bytes');

        $storedPageHtml = $recordingSink->storedFilesByPath[$pageFolder . '/page.html'];
        self::assertTrue($storedPageHtml->isUntrusted, 'every downloaded file is foreign content');
        self::assertSame('web-download', $storedPageHtml->tag);
        $sessionRequests = $this->describeReceivedRequests(false);
        self::assertSame(['navigate', 'analyse', 'files', 'close'], $sessionRequests, 'one job session: open, capture, held files, close');
        self::assertSame(['f1', 'f2', 'f6'], $scriptedRenderer->receivedRequests[2]->fileIds);
        self::assertSame(1, $browserDownload->failedCount - 1, 'two failed rows: the 404 and the left-out file');
        self::assertGreaterThan(0, $browserDownload->bytesStored);
    }

    public function testTheJobsOwnCopyOfTheSameBytesIsNotStoredTwice(): void
    {
        $this->scriptPageCapture(static::PAGE_URL, 'cap-1', [
            $this->captureFile('f1', BrowserCaptureFile::ROLE_IMAGE, 'a.png', 'https://cdn.example.com/a.png'),
            $this->captureFile('f2', BrowserCaptureFile::ROLE_IMAGE, 'b.png', 'https://cdn.example.com/b.png'),
            $this->captureFile('f3', BrowserCaptureFile::ROLE_BACKGROUND, 'a.png', 'https://cdn.example.com/a.png'),
        ]);
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->addFetch('https://cdn.example.com/a.png', ScriptedFetch::whole("\x89PNG\r\n\x1a\nsame"));
        $scriptedRenderer->addFetch('https://cdn.example.com/b.png', ScriptedFetch::whole("\x89PNG\r\n\x1a\nsame"));
        $scriptedRenderer->addFetch('https://cdn.example.com/a.png', ScriptedFetch::whole("\x89PNG\r\n\x1a\nsame"));

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, true, false);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        $assetPaths = $this->findStoredPathsContaining('/assets/');
        self::assertCount(1, $assetPaths, 'the same bytes under a second URL are a duplicate');
        $files = array_values($this->wiredBrowserDownloadsService->rows->files);
        $storedFile = $files[array_search(BrowserDownloadFile::STATE_STORED, array_column($files, 'state'), true)];
        self::assertContains('https://cdn.example.com/b.png', $storedFile->getSourceUrls(), 'the stored file learns the further URL');
        self::assertSame([], $this->wiredBrowserDownloadsService->endedJobs, 'an inline run reports in its own answer');
    }

    public function testACutStreamContinuesAtItsOffsetInTheNextSlice(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $fileUrl = 'https://www.example.com/files/report.pdf';
        $scriptedRenderer->addFetch($fileUrl, ScriptedFetch::cut('%PDF-1.7 first', 28));
        $scriptedRenderer->addFetch($fileUrl, ScriptedFetch::whole(' and the rest.', 'application/pdf'));

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_FILES, [$fileUrl]), 60, true, true);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([0], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the rest is queued for the worker at once');
        $browserDownloadFile = $this->findOnlyFile();
        self::assertSame(BrowserDownloadFile::STATE_TRANSFERRING, $browserDownloadFile->state);
        self::assertSame(14, $browserDownloadFile->bytesTransferred);

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, true, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame([$fileUrl . '@0', $fileUrl . '@14'], $scriptedRenderer->receivedFetches);
        self::assertSame(['web/example.com/files/report.pdf' => '%PDF-1.7 first and the rest.'], $this->wiredBrowserDownloadsService->recordingDownloadFileSink->storedBytesByPath);
    }

    public function testADroppedTransferResumesAtTheOffsetAfterACrash(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $fileUrl = 'https://www.example.com/big.zip';
        $scriptedRenderer->addFetch($fileUrl, ScriptedFetch::dropped('PK first part'));
        $scriptedRenderer->addFetch($fileUrl, ScriptedFetch::whole('|second part', 'application/zip'));

        $browserDownload = $this->createJob(BrowserDownload::KIND_FILES, [$fileUrl]);
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 5, false, true);
        // the worker died here: a fresh run continues from the row and the local part file
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame([$fileUrl . '@0', $fileUrl . '@13'], $scriptedRenderer->receivedFetches, 'no byte is fetched twice');
        self::assertSame('PK first part|second part', $this->wiredBrowserDownloadsService->recordingDownloadFileSink->storedBytesByPath['web/example.com/files/big.zip']);
    }

    public function testAFileTooLargeToStoreInTheToolCallGoesOnInTheWorker(): void
    {
        $fileUrl = 'https://www.example.com/large.zip';
        $largeBytes = 'PK' . str_repeat('x', 12 * 1000 * 1000);
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->addFetch($fileUrl, ScriptedFetch::whole($largeBytes, 'application/zip'));
        $scriptedRenderer->addFetch($fileUrl, ScriptedFetch::whole($largeBytes, 'application/zip'));
        $recordingSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;

        // the tool call: 5 s of inline budget cannot store 12 MB at the assumed 2 MB/s
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_FILES, [$fileUrl]), 5, true, false);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state, 'the tool call never runs into its own time limit');
        self::assertSame([0], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the worker takes over at once');
        self::assertSame([], $recordingSink->storedBytesByPath, 'nothing is stored inside the tool call');
        $handedFile = $this->findOnlyFile();
        self::assertSame(BrowserDownloadFile::STATE_PENDING, $handedFile->state);
        self::assertSame(0, $handedFile->bytesTransferred, 'the bytes stay on the tool process: the worker fetches from the start');
        self::assertStringStartsWith('left to the worker', (string)$handedFile->reason);

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 5, true, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state, 'the worker stores it whatever the size');
        self::assertSame(BrowserDownloadFile::STATE_STORED, $this->findOnlyFile()->state);
        self::assertNull($this->findOnlyFile()->reason);
        self::assertSame([$fileUrl . '@0', $fileUrl . '@0'], $scriptedRenderer->receivedFetches);
    }

    public function testAFailingFileNeverStopsTheOthersOfAFileJob(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->addFetch('https://www.example.com/a.pdf', ScriptedFetch::failed(null, 500));
        $scriptedRenderer->addFetch('https://www.example.com/b.pdf', ScriptedFetch::whole('%PDF b'));
        $this->wiredBrowserDownloadsService->recordingDownloadFileSink->quarantinedFileNames[] = 'c.pdf';
        $scriptedRenderer->addFetch('https://www.example.com/c.pdf', ScriptedFetch::whole('%PDF c'));

        $browserDownload = $this->wiredBrowserDownloadsService->runJob(
            $this->createJob(BrowserDownload::KIND_FILES, ['https://www.example.com/a.pdf', 'https://www.example.com/b.pdf', 'https://www.example.com/c.pdf']),
            60,
            true,
            true
        );

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        $statesByName = $this->findFileStatesByName((int)$browserDownload->id);
        self::assertSame(['a.pdf' => BrowserDownloadFile::STATE_FAILED, 'b.pdf' => BrowserDownloadFile::STATE_STORED, 'c.pdf' => BrowserDownloadFile::STATE_QUARANTINED], $statesByName);
        self::assertSame(2, $browserDownload->failedCount);
        self::assertStringContainsString('HTTP 500', (string)array_values($this->wiredBrowserDownloadsService->rows->files)[0]->reason);
    }

    public function testNoFileIsRefusedForItsSizeOrType(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $fileUrl = 'https://www.example.com/setup.exe';
        $scriptedFetch = ScriptedFetch::whole("MZ\x90\x00" . str_repeat('x', 1024), 'application/x-msdownload');
        $scriptedFetch->totalSize = 50 * 1024 * 1024 * 1024;
        $scriptedRenderer->addFetch($fileUrl, $scriptedFetch);

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_FILES, [$fileUrl]), 60, false, false);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame(BrowserDownloadFile::STATE_STORED, $this->findOnlyFile()->state, 'stored, never run');
        self::assertTrue($this->wiredBrowserDownloadsService->recordingDownloadFileSink->storedFilesByPath['web/example.com/files/setup.exe']->isUntrusted);
    }

    public function testABusyRendererLetsTheJobWait(): void
    {
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => BrowserRendererContract::REASON_BUSY]);

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, true, true);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([30], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the next run waits the retry seconds');
        self::assertSame(BrowserDownloadPage::STATE_PENDING, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state, 'the page stays open');
    }

    public function testARendererWithoutAFreeSessionLetsTheJobWait(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $fullAnswer = new BrowserSessionAnswer();
        $fullAnswer->action = BrowserRendererContract::SESSION_ACTION_NAVIGATE;
        $fullAnswer->httpStatusCode = 429;
        $fullAnswer->retryAfterSeconds = 60;
        $fullAnswer->error = 'all sessions of this caller are open on every pod; close one or retry later';
        $scriptedRenderer->scriptedAnswers[] = $fullAnswer;

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, true, true);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([30], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the next run waits the retry seconds');
        self::assertSame(BrowserDownloadPage::STATE_PENDING, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state, 'a 429 fails no page');
        self::assertSame(0, $browserDownload->failedCount);
    }

    public function testA429OnTheCaptureLetsTheJobWait(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => '0f1e2d3c4b5a6978.0123456789abcdef0123456789abcdef', 'url' => static::PAGE_URL]);
        $fullAnswer = new BrowserSessionAnswer();
        $fullAnswer->action = BrowserRendererContract::SESSION_ACTION_ANALYSE;
        $fullAnswer->httpStatusCode = 429;
        $fullAnswer->retryAfterSeconds = 60;
        $scriptedRenderer->scriptedAnswers[] = $fullAnswer;

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, true, true);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([30], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
        self::assertSame(BrowserDownloadPage::STATE_PENDING, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state);
        self::assertSame('0f1e2d3c4b5a6978.0123456789abcdef0123456789abcdef', $browserDownload->sessionKey, 'the session key of a pod is kept unchanged');
    }

    public function testA502OnTheNavigationFailsNoPageAndTheJobWaits(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $brokenAnswer = new BrowserSessionAnswer();
        $brokenAnswer->action = BrowserRendererContract::SESSION_ACTION_NAVIGATE;
        $brokenAnswer->httpStatusCode = 502;
        $brokenAnswer->error = 'the pod that holds the session closed the connection';
        $scriptedRenderer->scriptedAnswers[] = $brokenAnswer;

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, true, true);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([30], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the job waits like on an unreachable renderer');
        self::assertSame(BrowserDownloadPage::STATE_PENDING, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state, 'a 502 fails no page');
        self::assertSame(0, $browserDownload->failedCount);
        self::assertSame(BrowserDownloadWorkService::RENDERER_UNREACHABLE_REASON_PREFIX . 'the pod that holds the session closed the connection', $browserDownload->reason);
    }

    public function testA504OnTheCaptureFailsNoPageAndTheNextRunCapturesIt(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $sessionKey = '0f1e2d3c4b5a6978.0123456789abcdef0123456789abcdef';
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => $sessionKey, 'url' => static::PAGE_URL]);
        $silentAnswer = new BrowserSessionAnswer();
        $silentAnswer->action = BrowserRendererContract::SESSION_ACTION_ANALYSE;
        $silentAnswer->httpStatusCode = 504;
        $silentAnswer->error = 'the pod that holds the session did not answer in time';
        $scriptedRenderer->scriptedAnswers[] = $silentAnswer;

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, true, true);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([30], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
        self::assertSame(BrowserDownloadPage::STATE_PENDING, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state, 'a 504 fails no page');
        self::assertSame($sessionKey, $browserDownload->sessionKey, 'the session counts as alive and is kept');
        self::assertStringStartsWith(BrowserDownloadWorkService::RENDERER_UNREACHABLE_REASON_PREFIX, (string)$browserDownload->reason);

        $this->scriptPageCapture(static::PAGE_URL, 'cap-504', [], [], $sessionKey);
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state, 'the holding pod answers again: the page goes through');
        self::assertSame(BrowserDownloadPage::STATE_DONE, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state);
        self::assertNull($browserDownload->reason);
    }

    public function testAnUnreachableRendererFailsNoPageAndTheJobWaits(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $unreachableAnswer = new BrowserSessionAnswer();
        $unreachableAnswer->action = BrowserRendererContract::SESSION_ACTION_NAVIGATE;
        $unreachableAnswer->error = 'cURL error 7: Failed to connect to the renderer';
        $scriptedRenderer->scriptedAnswers[] = $unreachableAnswer;

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, true, true);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([30], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the job waits like on a busy renderer');
        self::assertSame(BrowserDownloadPage::STATE_PENDING, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state, 'no page is failed for the renderer');
        self::assertStringStartsWith(BrowserDownloadWorkService::RENDERER_UNREACHABLE_REASON_PREFIX, (string)$browserDownload->reason);

        $this->scriptPageCapture(static::PAGE_URL, 'cap-1', [], []);
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state, 'the renderer is back: the page goes through');
        self::assertSame(BrowserDownloadPage::STATE_DONE, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state);
        self::assertNull($browserDownload->reason, 'the waiting reason is gone with the progress');
    }

    public function testAnEndedSessionIsReplacedByANewOne(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => 'job-1', 'url' => static::PAGE_URL]);
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_ANALYSE, (object)['reason' => BrowserRendererContract::REASON_SESSION_GONE]);
        $this->scriptPageCapture(static::PAGE_URL, 'cap-2', [], [], 'job-2');

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, false, false);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        $navigateRequests = $this->findReceivedRequests(BrowserRendererContract::SESSION_ACTION_NAVIGATE);
        self::assertCount(2, $navigateRequests);
        self::assertNull($navigateRequests[1]->sessionKey, 'the second navigation opens a new session');
        self::assertSame('desktop', $navigateRequests[1]->device);
        self::assertSame(BrowserDownloadPage::STATE_DONE, array_values($this->wiredBrowserDownloadsService->rows->pages)[0]->state);
    }

    public function testASiteFollowsItsOwnLinksOnceAndStopsAtARepeatedText(): void
    {
        $startUrl = 'https://www.example.com/';
        $this->scriptPageCapture($startUrl, 'cap-1', [$this->captureFile('f1', BrowserCaptureFile::ROLE_HTML, 'page.html', null, true)], [], 'job-1', [
            (object)['url' => 'https://example.com/team', 'internal' => true],
            (object)['url' => 'https://www.example.com/team#top', 'internal' => true],
            (object)['url' => 'https://www.example.com/shop/cart', 'internal' => true],
            (object)['url' => 'https://other.example.org/', 'internal' => false],
            (object)['url' => 'mailto:hello@example.com'],
        ]);
        $this->scriptFilesPacket(['f1' => static::PAGE_HTML]);
        // the team page shows the same text (a calendar or a session id page): saved, its links not followed
        $this->scriptPageCapture('https://example.com/team', 'cap-2', [$this->captureFile('f1', BrowserCaptureFile::ROLE_HTML, 'page.html', null, true)], [], 'job-1', [
            (object)['url' => 'https://www.example.com/team/deeper', 'internal' => true],
        ]);
        $this->scriptFilesPacket(['f1' => static::PAGE_HTML]);
        $browserDownloadParameters = new BrowserDownloadParameters();
        $browserDownloadParameters->pathPrefix = '/';
        $browserDownloadParameters->maxPages = 2;

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_SITE, [$startUrl], $browserDownloadParameters), 60, false, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        $pageStates = [];
        foreach ($this->wiredBrowserDownloadsService->rows->pages as $browserDownloadPage) {
            $pageStates[(string)$browserDownloadPage->url] = $browserDownloadPage->state;
        }
        self::assertSame(['https://www.example.com/' => BrowserDownloadPage::STATE_DONE, 'https://example.com/team' => BrowserDownloadPage::STATE_REPEATED], $pageStates, 'one row per URL, the page limit holds, the repeated text stops the walk');
        $siteList = json_decode($this->wiredBrowserDownloadsService->recordingDownloadFileSink->storedBytesByPath['web/example.com/site.json'], true);
        self::assertCount(2, $siteList['pages']);
        self::assertSame($startUrl, $siteList['startUrl']);
        self::assertSame(2, $siteList['parameters']['maxPages']);
    }

    public function testASiteInANamedFolderKeepsPagesAssetsLogoAndSiteListInThatFolder(): void
    {
        $startUrl = 'https://www.example.com/';
        $this->scriptPageCapture($startUrl, 'cap-1', [
            $this->captureFile('f1', BrowserCaptureFile::ROLE_HTML, 'page.html', null, true),
            $this->captureFile('f2', BrowserCaptureFile::ROLE_IMAGE, 'team.jpg', 'https://www.example.com/img/team.jpg'),
            $this->captureFile('f3', BrowserCaptureFile::ROLE_LOGO, 'logo.svg', null, true),
        ], [], 'job-1', []);
        $this->scriptFilesPacket(['f1' => static::PAGE_HTML, 'f3' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>']);
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/img/team.jpg', ScriptedFetch::whole("\xFF\xD8\xFF\xE0team", 'image/jpeg'));

        $browserDownload = $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_SITE, $this->sinkContext(), [$startUrl], new BrowserDownloadParameters(), null, null, 'research/sponsors');
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame('research/sponsors', $browserDownload->folderPath);
        $storedPaths = array_keys($this->wiredBrowserDownloadsService->recordingDownloadFileSink->storedBytesByPath);
        foreach (['research/sponsors/pages/index/page.html', 'research/sponsors/pages/index/manifest.json', 'research/sponsors/logo.svg', 'research/sponsors/site.json'] as $expectedPath) {
            self::assertContains($expectedPath, $storedPaths);
        }
        self::assertCount(1, $this->findStoredPathsContaining('research/sponsors/assets/team-'), 'the site files lie in the named folder');
        self::assertSame([], $this->findStoredPathsContaining('web/'), 'nothing lands in web/<domain>');
    }

    public function testAStoppedJobKeepsItsFilesAndResumesWhereItStood(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->addFetch('https://www.example.com/a.pdf', ScriptedFetch::cut('%PDF a1', 14));
        $scriptedRenderer->addFetch('https://www.example.com/a.pdf', ScriptedFetch::whole(' a2 a3'));
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_FILES, ['https://www.example.com/a.pdf']), 60, false, false);

        $browserDownload = $this->wiredBrowserDownloadsService->stopJob($browserDownload);
        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);
        self::assertSame(['https://www.example.com/a.pdf@0'], $scriptedRenderer->receivedFetches, 'a stopped job does not work');

        self::assertTrue($this->wiredBrowserDownloadsService->resumeJob($browserDownload));
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame(['https://www.example.com/a.pdf@0', 'https://www.example.com/a.pdf@7'], $scriptedRenderer->receivedFetches);
        self::assertSame('%PDF a1 a2 a3', $this->wiredBrowserDownloadsService->recordingDownloadFileSink->storedBytesByPath['web/example.com/files/a.pdf']);
    }

    public function testAJobOnTheConversationsSessionNeverClosesIt(): void
    {
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->scriptedAnswers[] = $this->captureAnswer(static::PAGE_URL, 'cap-1', [], [], null, []);
        $recordingDownloadSessionsService = $this->wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->recordingDownloadSessionsService;
        $recordingDownloadSessionsService->openSessionKey = 'conversation-session';
        $browserFileSinkContext = $this->sinkContext();
        $browserDownload = $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_PAGE, $browserFileSinkContext, [], new BrowserDownloadParameters(), 'conversation-session', static::PAGE_URL);

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);

        self::assertSame(BrowserDownload::VIA_SESSION, $browserDownload->via);
        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        $sessionRequests = $this->describeReceivedRequests(true);
        self::assertSame(['analyse:conversation-session'], $sessionRequests, 'no navigation and no close on the conversation\'s session');
        self::assertSame(['PAGE_SAVED ' . static::PAGE_URL], $recordingDownloadSessionsService->recordedEvents, 'the session log shows the saved page');
    }

    /**
     * A job saved from the conversation's session whose session has ended keeps no renderer state: a resume is refused
     * with what to do instead (no page fails, nothing runs); while the same session shows the page it resumes. A job
     * saved by address opens a session of its own and resumes without one (such a STALLED download must stay resumable).
     */
    public function testAResumeOfAJobOnAnEndedSessionIsRefusedWithWhatToDoInstead(): void
    {
        $recordingDownloadSessionsService = $this->wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->recordingDownloadSessionsService;
        $recordingDownloadSessionsService->openSessionKey = 'conversation-session';
        $browserDownload = $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_PAGE, $this->sinkContext(), [], new BrowserDownloadParameters(), 'conversation-session', static::PAGE_URL);
        $browserDownload = $this->wiredBrowserDownloadsService->stopJob($browserDownload);
        self::assertNull($this->wiredBrowserDownloadsService->findResumeRefusal($browserDownload), 'the same session is open: resumable');

        $recordingDownloadSessionsService->openSessionKey = null;
        $resumeRefusal = $this->wiredBrowserDownloadsService->findResumeRefusal($browserDownload);

        self::assertNotNull($resumeRefusal);
        self::assertStringStartsWith('Download ' . $browserDownload->getPublicKey() . ' cannot be resumed', $resumeRefusal);
        self::assertStringContainsString('saveWebPage with url ' . static::PAGE_URL, $resumeRefusal);
        $recordingDownloadSessionsService->openSessionKey = 'another-session';
        self::assertNotNull($this->wiredBrowserDownloadsService->findResumeRefusal($browserDownload), 'another session does not hold the page');
        try {
            $this->wiredBrowserDownloadsService->resumeJobByAdministrator($browserDownload);
            self::fail('the admin\'s resume is refused as well');
        } catch (ConflictException $conflictException) {
            self::assertSame($resumeRefusal, $conflictException->getMessage());
        }
        self::assertSame(BrowserDownload::STATE_STOPPED, $this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id)->state, 'nothing was resumed');
        self::assertSame([], $this->describeReceivedRequests(true), 'no renderer call');

        $browserDownloadByAddress = $this->createJob(BrowserDownload::KIND_SITE, [static::PAGE_URL]);
        $browserDownloadByAddress->state = BrowserDownload::STATE_STALLED;
        $browserDownloadByAddress->sessionKey = null;
        self::assertNull($this->wiredBrowserDownloadsService->findResumeRefusal($browserDownloadByAddress), 'a job by address opens a session of its own');
    }

    public function testAFileWhoseScanIsPendingIsLockedUntilTheDriveDecides(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->addFetch('https://www.example.com/a.pdf', ScriptedFetch::whole('%PDF a'));
        $scriptedRenderer->addFetch('https://www.example.com/b.pdf', ScriptedFetch::whole('%PDF b'));
        $recordingSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;
        $recordingSink->scanPendingFileNames = ['a.pdf', 'b.pdf'];

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_FILES, ['https://www.example.com/a.pdf', 'https://www.example.com/b.pdf']), 60, false, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame(['a.pdf' => BrowserDownloadFile::STATE_SCAN_PENDING, 'b.pdf' => BrowserDownloadFile::STATE_SCAN_PENDING], $this->findFileStatesByName((int)$browserDownload->id), 'never "stored" while the scan runs');
        self::assertSame(2, $browserDownload->filesDone, 'transferred: the job is done');
        self::assertSame(0, $browserDownload->failedCount);
        $answersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
        self::assertStringContainsString('the malware scan is still running', $answersService->buildFilesAnswer($browserDownload));
        self::assertStringContainsString(sprintf(BrowserDownloadAnswersService::SCAN_PENDING_SENTENCE, 2, $browserDownload->getPublicKey()), $answersService->buildFilesAnswer($browserDownload), 'a job done within the call names its key for the later look');
        $reportText = (new WiredBrowserDownloadReportsService($this->wiredBrowserDownloadsService))->buildReportText($browserDownload);
        self::assertStringContainsString(sprintf(BrowserDownloadAnswersService::SCAN_PENDING_SENTENCE, 2, $browserDownload->getPublicKey()), $reportText, 'the end report says the same');

        // later the drive decided: a released and a virus find
        $recordingSink->laterStatesByPath = ['web/example.com/files/a.pdf' => BrowserStoredFile::STATE_STORED, 'web/example.com/files/b.pdf' => BrowserStoredFile::STATE_QUARANTINED];
        $browserDownload = $this->wiredBrowserDownloadsService->refreshScanStates($browserDownload);

        self::assertSame(['a.pdf' => BrowserDownloadFile::STATE_STORED, 'b.pdf' => BrowserDownloadFile::STATE_QUARANTINED], $this->findFileStatesByName((int)$browserDownload->id));
        self::assertSame(1, $browserDownload->failedCount);
        $browserDownloadFiles = array_values($this->wiredBrowserDownloadsService->rows->files);
        self::assertSame('web/example.com/files/b.pdf', $browserDownloadFiles[1]->drivePath, 'the quarantined row keeps its path');
        self::assertStringContainsString('Eicar', (string)$browserDownloadFiles[1]->reason);
        self::assertStringNotContainsString('still running', $answersService->buildFilesAnswer($browserDownload));
    }

    public function testAFileTooLargeForTheScanCountsAsStoredAndLockedNotAsFailed(): void
    {
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/large.dat', ScriptedFetch::whole('0123456789'));
        $recordingSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;
        $recordingSink->scanPendingFileNames = ['large.dat'];
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_FILES, ['https://www.example.com/large.dat']), 60, false, true);

        // the drive's scanner refused the size: stored, locked, nothing found
        $recordingSink->laterStatesByPath = ['web/example.com/files/large.dat' => BrowserStoredFile::STATE_LOCKED];
        $browserDownload = $this->wiredBrowserDownloadsService->refreshScanStates($browserDownload);

        self::assertSame(['large.dat' => BrowserDownloadFile::STATE_LOCKED], $this->findFileStatesByName((int)$browserDownload->id));
        self::assertSame(1, $browserDownload->filesDone);
        self::assertSame(0, $browserDownload->failedCount, 'a locked file is not a failure');
        self::assertSame(10, $browserDownload->bytesStored, 'its bytes count as stored');
        $answersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
        $stateAnswer = $answersService->buildProgressAnswer($browserDownload);
        self::assertStringContainsString('files 1 of 1, 0 failed, 1 locked, 10 B stored', $stateAnswer);
        self::assertStringNotContainsString('Not saved', $stateAnswer);
        self::assertStringContainsString(BrowserDownloadAnswersService::LOCKED_HEADING . "\n- large.dat: web/example.com/files/large.dat (stored, locked) · ", $stateAnswer);
        self::assertStringContainsString('(limit 256 MB, file 1 GB)', $stateAnswer, 'the line and the reason use the drive\'s units');
        self::assertStringNotContainsString('found', $stateAnswer, 'no finding is claimed');
        self::assertStringContainsString('large.dat: web/example.com/files/large.dat (stored, locked)', $answersService->buildFilesAnswer($browserDownload));
        $reportText = (new WiredBrowserDownloadReportsService($this->wiredBrowserDownloadsService))->buildReportText($browserDownload);
        self::assertStringContainsString('0 failed, 1 locked, 10 B stored', $reportText, 'the end report counts the same');
    }

    public function testAnOldQuarantinedRowOfAFileTooLargeForTheScanHealsToLockedOnTheNextLook(): void
    {
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/large.dat', ScriptedFetch::whole('0123456789'));
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/virus.exe', ScriptedFetch::whole('X5O!P%@AP'));
        $recordingSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;
        $recordingSink->scanPendingFileNames = ['large.dat', 'virus.exe'];
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_FILES, ['https://www.example.com/large.dat', 'https://www.example.com/virus.exe']), 60, false, true);
        // both rows were settled as quarantined before the state locked existed
        $recordingSink->laterStatesByPath = ['web/example.com/files/large.dat' => BrowserStoredFile::STATE_QUARANTINED, 'web/example.com/files/virus.exe' => BrowserStoredFile::STATE_QUARANTINED];
        $browserDownload = $this->wiredBrowserDownloadsService->refreshScanStates($browserDownload);
        self::assertSame(2, $browserDownload->failedCount);

        // the drive now names the size: the next look corrects the row, the virus find stays and is not written again
        $recordingSink->laterStatesByPath['web/example.com/files/large.dat'] = BrowserStoredFile::STATE_LOCKED;
        $browserDownload = $this->wiredBrowserDownloadsService->refreshScanStates($browserDownload);

        self::assertSame(['large.dat' => BrowserDownloadFile::STATE_LOCKED, 'virus.exe' => BrowserDownloadFile::STATE_QUARANTINED], $this->findFileStatesByName((int)$browserDownload->id));
        self::assertSame(1, $browserDownload->failedCount);
        self::assertSame(10, $browserDownload->bytesStored);
        $browserDownloadFiles = array_values($this->wiredBrowserDownloadsService->rows->files);
        self::assertStringStartsWith('stored but locked', (string)$browserDownloadFiles[0]->reason, 'the row takes the drive\'s current reason');
        self::assertStringContainsString('Eicar', (string)$browserDownloadFiles[1]->reason);
    }

    public function testThePageManifestNotesAPendingScan(): void
    {
        $this->scriptPageCapture(static::PAGE_URL, 'cap-1', [$this->captureFile('f1', BrowserCaptureFile::ROLE_IMAGE, 'team.jpg', 'https://www.example.com/img/team.jpg')]);
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/img/team.jpg', ScriptedFetch::whole("\xFF\xD8\xFF\xE0team"));
        $recordingSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;
        $recordingSink->scanPendingFileNames = [];
        $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, false, false);
        $manifest = json_decode($recordingSink->storedBytesByPath['web/example.com/pages/about-us/manifest.json'], true);
        self::assertFalse($manifest['scanPending']['value']);

        $this->setUp();
        $this->scriptPageCapture(static::PAGE_URL, 'cap-1', [$this->captureFile('f1', BrowserCaptureFile::ROLE_IMAGE, 'team.jpg', 'https://www.example.com/img/team.jpg')]);
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/img/team.jpg', ScriptedFetch::whole("\xFF\xD8\xFF\xE0team"));
        $recordingSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;
        $recordingSink->scanPendingFileNames = [$this->findAssetName("\xFF\xD8\xFF\xE0team", 'team', '.jpg')];
        $this->wiredBrowserDownloadsService->runJob($this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL]), 60, false, false);
        $manifest = json_decode($recordingSink->storedBytesByPath['web/example.com/pages/about-us/manifest.json'], true);
        self::assertTrue($manifest['scanPending']['value']);
        self::assertSame(BrowserDownloadWorkService::SCAN_PENDING_NOTE, $manifest['scanPending']['note']);
        self::assertContains(BrowserDownloadFile::STATE_SCAN_PENDING, array_column($manifest['files'], 'state'));
    }

    public function testAFailingWorkerRunIsTriedAgainThreeTimesThenTheJobFails(): void
    {
        $browserDownload = $this->createJob(BrowserDownload::KIND_FILES, ['https://www.example.com/a.pdf']);
        $runtimeException = new RuntimeException('connection to the database lost');

        foreach ([0, 1, 2] as $failedSliceCount) {
            $browserDownload = $this->wiredBrowserDownloadsService->handleFailedSlice($browserDownload, $failedSliceCount, $runtimeException);
            self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
            self::assertStringContainsString('worker run ' . ($failedSliceCount + 1) . ' failed (RuntimeException: connection to the database lost)', (string)$browserDownload->reason);
        }
        self::assertSame([60, 300, 900], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
        self::assertSame([1, 2, 3], $this->wiredBrowserDownloadsService->queuedFailedSliceCounts);
        self::assertSame([], $this->wiredBrowserDownloadsService->endedJobs);

        $browserDownload = $this->wiredBrowserDownloadsService->handleFailedSlice($browserDownload, 3, $runtimeException);

        self::assertSame(BrowserDownload::STATE_FAILED, $browserDownload->state);
        self::assertStringContainsString('4 worker runs in a row failed, the last with RuntimeException: connection to the database lost', (string)$browserDownload->reason);
        self::assertSame([60, 300, 900], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'no fourth retry');
        self::assertSame([$browserDownload->getPublicKey()], $this->wiredBrowserDownloadsService->endedJobs, 'the conversation is told');
        self::assertNotNull($browserDownload->finishedAt);
    }

    public function testAFailedRunOfAStoppedJobChangesNothing(): void
    {
        $browserDownload = $this->wiredBrowserDownloadsService->stopJob($this->createJob(BrowserDownload::KIND_FILES, ['https://www.example.com/a.pdf']));

        $browserDownload = $this->wiredBrowserDownloadsService->handleFailedSlice($browserDownload, 0, new RuntimeException('x'));

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame([], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
    }

    public function testAnUnsureLogoIsNotSavedAndTheAnswerNamesTheJobAndTheCandidates(): void
    {
        $this->scriptPageCapture(static::PAGE_URL, 'cap-1', [
            $this->captureFile('f1', BrowserCaptureFile::ROLE_HTML, 'page.html', null, true),
        ], [(object)['kind' => 'logo', 'reason' => 'UNSURE', 'candidates' => [
            (object)['candidate' => 1, 'source' => 'homeLink', 'type' => 'background', 'width' => 210, 'height' => 35, 'confidence' => 0.55, 'url' => 'https://www.example.com/logo.svg'],
            (object)['candidate' => 2, 'source' => 'topLogo', 'type' => 'img', 'width' => 64, 'height' => 64, 'confidence' => 0.45, 'url' => 'https://www.example.com/icon-ai.gif'],
        ]]]);
        $this->scriptFilesPacket(['f1' => static::PAGE_HTML]);
        $browserDownloadParameters = new BrowserDownloadParameters();
        $browserDownloadParameters->parts = ['html', 'logo'];
        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE, [static::PAGE_URL], $browserDownloadParameters);
        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, false);

        $browserDownloadAnswersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
        $answerText = $browserDownloadAnswersService->buildPagesAnswer($browserDownload);
        self::assertStringStartsWith('Download ' . $browserDownload->getPublicKey() . ': done.', $answerText, 'a finished job names its id first');
        self::assertStringContainsString('UNSURE — no candidate is clearly ahead; candidates: 1. homeLink background 210×35 px · confidence 0.55', $answerText);
        self::assertSame([], $this->findStoredPathsContaining('logo'), 'no guessed logo is stored');
        self::assertContains(BrowserDownloadAnswersService::LOGO_UNSURE_GUIDANCE, $browserDownloadAnswersService->buildGuidanceLines($browserDownload));
    }

    protected function findAssetName(string $bytes, string $stem, string $extension): string
    {
        return $stem . '-' . substr(hash('sha256', $bytes), 0, 8) . $extension;
    }

    /**
     * @param object[] $files
     * @param object[] $skipped
     * @param object[] $links
     */
    protected function scriptPageCapture(string $url, string $captureId, array $files, array $skipped = [], string $sessionKey = 'job-1', array $links = []): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => $sessionKey, 'url' => $url]);
        $scriptedRenderer->scriptedAnswers[] = $this->captureAnswer($url, $captureId, $files, $skipped, $sessionKey, $links);
    }

    /**
     * @param object[] $files
     * @param object[] $skipped
     * @param object[] $links
     */
    protected function captureAnswer(string $url, string $captureId, array $files, array $skipped, ?string $sessionKey, array $links): BrowserSessionAnswer
    {
        return $this->answer(BrowserRendererContract::SESSION_ACTION_ANALYSE, (object)[
            'reason' => 'OK',
            'sessionKey' => $sessionKey,
            'captureId' => $captureId,
            'page' => (object)['url' => $url, 'statusCode' => 200, 'title' => 'About us', 'headings' => [(object)['level' => 1, 'text' => 'About us']], 'links' => $links],
            'files' => $files,
            'skipped' => $skipped,
        ]);
    }

    /** @param array<string, string> $bytesByFileId */
    protected function scriptFilesPacket(array $bytesByFileId): void
    {
        $packetFiles = [];
        foreach ($bytesByFileId as $fileId => $bytes) {
            $packetFiles[] = (object)['fileId' => $fileId, 'size' => strlen($bytes), 'content' => base64_encode($bytes)];
        }
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_FILES, (object)['reason' => 'OK', 'files' => $packetFiles]);
    }

    protected function captureFile(string $fileId, string $role, string $name, ?string $sourceUrl, bool $isHeld = false, ?string $sha256 = null): object
    {
        return (object)['fileId' => $fileId, 'role' => $role, 'name' => $name, 'sourceUrl' => $sourceUrl, 'held' => $isHeld, 'sha256' => $sha256];
    }

    protected function answer(string $action, object $data): BrowserSessionAnswer
    {
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->action = $action;
        $browserSessionAnswer->fillFromRendererData($data);
        return $browserSessionAnswer;
    }

    /** @param string[] $urls */
    protected function createJob(string $kind, array $urls, ?BrowserDownloadParameters $browserDownloadParameters = null): BrowserDownload
    {
        return $this->wiredBrowserDownloadsService->createJob($kind, $this->sinkContext(), $urls, $browserDownloadParameters ?? new BrowserDownloadParameters());
    }

    protected function sinkContext(): BrowserFileSinkContext
    {
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->conversationId = 7;
        $browserFileSinkContext->accountId = 3;
        $browserFileSinkContext->toolName = 'saveWebPage';
        return $browserFileSinkContext;
    }

    /** @return array<string, string> file name => state */
    protected function findFileStatesByName(int $browserDownloadId): array
    {
        $statesByName = [];
        foreach ($this->wiredBrowserDownloadsService->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId) {
                $statesByName[(string)$browserDownloadFile->name] = (string)$browserDownloadFile->state;
            }
        }
        return $statesByName;
    }

    /** @return string[] the stored paths that contain the text */
    protected function findStoredPathsContaining(string $text): array
    {
        $storedPaths = [];
        foreach (array_keys($this->wiredBrowserDownloadsService->recordingDownloadFileSink->storedBytesByPath) as $storedPath) {
            if (str_contains((string)$storedPath, $text)) {
                $storedPaths[] = (string)$storedPath;
            }
        }
        return $storedPaths;
    }

    /** @return string[] the renderer's session calls as `action` or `action:sessionKey` */
    protected function describeReceivedRequests(bool $withSessionKey): array
    {
        $descriptions = [];
        foreach ($this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedRequests as $browserSessionRequest) {
            $descriptions[] = (string)$browserSessionRequest->action . ($withSessionKey ? ':' . $browserSessionRequest->sessionKey : '');
        }
        return $descriptions;
    }

    /** @return BrowserSessionRequest[] the renderer's session calls of one action */
    protected function findReceivedRequests(string $action): array
    {
        $browserSessionRequests = [];
        foreach ($this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedRequests as $browserSessionRequest) {
            if ($browserSessionRequest->action === $action) {
                $browserSessionRequests[] = $browserSessionRequest;
            }
        }
        return $browserSessionRequests;
    }

    protected function findOnlyFile(): BrowserDownloadFile
    {
        $files = array_values($this->wiredBrowserDownloadsService->rows->files);
        self::assertCount(1, $files);
        return $files[0];
    }
}
