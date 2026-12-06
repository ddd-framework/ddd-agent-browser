<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolResponsePlatformNoteProvider;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadMcpResponseDto;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadWorkService;
use DDD\Tests\Browser\Fakes\Downloads\RecordingDownloadFileSink;
use DDD\Tests\Browser\Fakes\Downloads\ScriptedFetch;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadAnswersService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadReportsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use PHPUnit\Framework\TestCase;

/** What the model reads of a download: page lines, the largest pictures marked foreign, failures, progress, the cap */
class BrowserDownloadAnswersTest extends TestCase
{
    public function testThePageAnswerNamesTheFolderThePicturesAsForeignAndTheFailures(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $scriptedRenderer = $wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => 'job-1']);
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_ANALYSE, (object)[
            'reason' => 'OK',
            'captureId' => 'cap-1',
            'page' => (object)['url' => 'https://club.example.com/sponsoren', 'statusCode' => 200, 'title' => 'Unsere Sponsoren'],
            'files' => [
                (object)['fileId' => 'f1', 'role' => BrowserCaptureFile::ROLE_IMAGE, 'name' => 'bank.png', 'sourceUrl' => 'https://club.example.com/s/bank.png', 'width' => 400, 'height' => 200, 'alt' => 'Sparkasse'],
                (object)['fileId' => 'f2', 'role' => BrowserCaptureFile::ROLE_IMAGE, 'name' => 'deco.png', 'sourceUrl' => 'https://club.example.com/s/deco.png', 'width' => 40, 'height' => 20, 'alt' => ''],
                (object)['fileId' => 'f3', 'role' => BrowserCaptureFile::ROLE_IMAGE, 'name' => 'gone.png', 'sourceUrl' => 'https://club.example.com/s/gone.png'],
            ],
        ]);
        $scriptedRenderer->addFetch('https://club.example.com/s/bank.png', ScriptedFetch::whole("\x89PNG\r\n\x1a\nbank"));
        $scriptedRenderer->addFetch('https://club.example.com/s/deco.png', ScriptedFetch::whole("\x89PNG\r\n\x1a\ndeco"));
        $scriptedRenderer->addFetch('https://club.example.com/s/gone.png', ScriptedFetch::failed(null, 403));
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->conversationId = 7;
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_PAGE, $browserFileSinkContext, ['https://club.example.com/sponsoren'], new BrowserDownloadParameters());
        $browserDownload = $wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);

        $pagesAnswer = (new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService))->buildPagesAnswer($browserDownload);

        self::assertStringContainsString('Folder: web/club.example.com/pages/sponsoren', $pagesAnswer);
        self::assertStringContainsString('Unsere Sponsoren', $pagesAnswer);
        self::assertMatchesRegularExpression('~- web/club\.example\.com/assets/bank-[0-9a-f]{8}\.png · 400×200 · alt: .*Sparkasse.* · foreign, from https://club\.example\.com/s/bank\.png~', $pagesAnswer);
        self::assertStringContainsString('alt: (empty, decorative)', $pagesAnswer);
        self::assertLessThan(strpos($pagesAnswer, 'deco-'), strpos($pagesAnswer, 'bank-'), 'the larger picture first');
        self::assertStringContainsString('- gone.png: failed', $pagesAnswer);
        self::assertStringContainsString('HTTP 403', $pagesAnswer);
        self::assertStringNotContainsString(BrowserDownloadAnswersService::FOREIGN_NOTE, $pagesAnswer, 'guidance stays out of the screened result');
        self::assertContains(BrowserDownloadAnswersService::FOREIGN_NOTE, (new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService))->buildGuidanceLines($browserDownload), 'ask before the media library: in the platform note');

        $reportText = (new WiredBrowserDownloadReportsService($wiredBrowserDownloadsService))->buildReportText($browserDownload);
        self::assertStringContainsString('): done.', $reportText);
        self::assertStringNotContainsString('Tell the operator', $reportText, 'facts only: the notification of ddd-agents asks for nothing');
        self::assertStringNotContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $reportText, 'a done job is not resumed');
        self::assertStringContainsString('1 failed', $reportText);
        self::assertStringNotContainsString('getWebDownload', $reportText, 'the outcome has no platform note: no tool call in it');
    }

    public function testARunningJobAnswersItsProgress(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/big.zip', ScriptedFetch::cut('PK', 100));
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, new BrowserFileSinkContext(), ['https://www.example.com/big.zip'], new BrowserDownloadParameters());
        $browserDownload = $wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);

        $filesAnswer = (new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService))->buildFilesAnswer($browserDownload);

        self::assertStringContainsString('files 0 of 1', $filesAnswer);
        self::assertStringContainsString(': running.', $filesAnswer);
        self::assertStringContainsString('runs on in the background', $filesAnswer);
    }

    /**
     * A small file saved within the call: the answer names its path in the own drive and how the shell reaches it (the
     * shell starts in work/<conversation>/; a bare `web/…` there is not found).
     */
    public function testASavedFileNamesItsDrivePathAndItsPathInTheShell(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.rfc-editor.org/rfc/rfc2606.txt', ScriptedFetch::whole('Network Working Group', 'text/plain'));
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, new BrowserFileSinkContext(), ['https://www.rfc-editor.org/rfc/rfc2606.txt'], new BrowserDownloadParameters());
        $browserDownload = $wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);
        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);

        $filesAnswer = (new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService))->buildFilesAnswer($browserDownload);

        self::assertStringContainsString('- rfc2606.txt: web/rfc-editor.org/files/rfc2606.txt', $filesAnswer);
        self::assertStringContainsString(BrowserDownloadAnswersService::SAVED_FILES_HEADING, $filesAnswer);
        self::assertStringNotContainsString('never run', $filesAnswer, 'the warning on the bytes is guidance');
        self::assertStringNotContainsString(BrowserDownloadAnswersService::PATHS_SENTENCE, $filesAnswer, 'guidance stays out of the screened result');
        $guidanceLines = (new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService))->buildGuidanceLines($browserDownload);
        self::assertSame([BrowserDownloadAnswersService::PATHS_SENTENCE, BrowserDownloadAnswersService::FILES_FOREIGN_NOTE], $guidanceLines, 'a file job: where the paths are, the bytes are foreign, nothing on page folders');
        self::assertStringContainsString('in the shell write /workspace/<path>', $guidanceLines[0]);
    }

    /**
     * A page under /de-de/funktionen is saved in pages/de-de-funktionen/: the answer, the end report and the state of the
     * job name the folder and its manifest exactly, so the model never builds `pages/funktionen/manifest.json` itself.
     */
    public function testASavedPageNamesItsExactFolderAndManifestEverywhere(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $browserDownload = $this->runSavedPageJob($wiredBrowserDownloadsService, 'https://www.example.com/de-de/funktionen');
        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        $answersService = new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService);

        $pagesAnswer = $answersService->buildPagesAnswer($browserDownload);
        self::assertStringContainsString('Folder: web/example.com/pages/de-de-funktionen/', $pagesAnswer);
        self::assertStringContainsString('Manifest: web/example.com/pages/de-de-funktionen/manifest.json', $pagesAnswer);
        self::assertStringNotContainsString(BrowserDownloadAnswersService::EXACT_PATHS_SENTENCE, $pagesAnswer, 'guidance goes into the platform note');

        self::assertSame(['web/example.com/pages/de-de-funktionen'], $answersService->findListedSavedPages($browserDownload)->getFolderPaths());
        self::assertSame(['web/example.com/pages/de-de-funktionen/manifest.json'], $answersService->findListedSavedPages($browserDownload)->getManifestPaths());
        self::assertContains(BrowserDownloadAnswersService::EXACT_PATHS_SENTENCE, $answersService->buildGuidanceLines($browserDownload));

        $progressAnswer = $answersService->buildProgressAnswer($browserDownload);
        self::assertStringContainsString('Saved pages:', $progressAnswer, 'getWebDownload names the saved pages of a job that ran on in the worker');
        self::assertStringContainsString('https://www.example.com/de-de/funktionen: folder web/example.com/pages/de-de-funktionen/, manifest web/example.com/pages/de-de-funktionen/manifest.json', $progressAnswer);

        $reportText = (new WiredBrowserDownloadReportsService($wiredBrowserDownloadsService))->buildReportText($browserDownload);
        self::assertStringContainsString('Saved pages (manifest of each): web/example.com/pages/de-de-funktionen/manifest.json.', $reportText, 'the end notification names the manifest');
    }

    /** The folder of a page is the one the drive answered for its files, even where the sink stored them elsewhere */
    public function testThePageFolderFollowsThePathTheDriveAnswered(): void
    {
        $answersService = new BrowserDownloadAnswersService();
        $browserDownloadPage = BrowserDownloadPage::newInstance();
        $browserDownloadPage->folderPath = 'web/example.com/pages/funktionen';
        $browserDownloadFiles = new BrowserDownloadFiles();
        $pageHtmlFile = BrowserDownloadFile::newInstance();
        $pageHtmlFile->role = BrowserCaptureFile::ROLE_HTML;
        $pageHtmlFile->name = 'page.html';
        $pageHtmlFile->state = BrowserDownloadFile::STATE_STORED;
        $pageHtmlFile->drivePath = 'web/example.com/pages/funktionen-2/page.html';
        $browserDownloadFiles->add($pageHtmlFile);

        self::assertSame('web/example.com/pages/funktionen-2', $answersService->findPageFolderPath($browserDownloadPage, $browserDownloadFiles));
        self::assertSame('web/example.com/pages/funktionen', $answersService->findPageFolderPath($browserDownloadPage, new BrowserDownloadFiles()), 'no stored file: the folder the job asked for');
        self::assertSame('web/example.com/pages/funktionen-2/manifest.json', BrowserDownloadAnswersService::buildManifestPathOfFolder('web/example.com/pages/funktionen-2/'));
    }

    /** The response of the download tools: facts in the result, the guidance only in the platform note */
    public function testTheDownloadResponseKeepsTheGuidanceOutOfTheResult(): void
    {
        $webDownloadMcpResponseDto = WebDownloadMcpResponseDto::withText('Folder: web/example.com/pages/de-de-funktionen/');
        $webDownloadMcpResponseDto->addGuidanceLine(BrowserDownloadAnswersService::EXACT_PATHS_SENTENCE);
        $webDownloadMcpResponseDto->addGuidanceLine('  ');

        self::assertInstanceOf(MCPToolResponsePlatformNoteProvider::class, $webDownloadMcpResponseDto);
        self::assertSame('Folder: web/example.com/pages/de-de-funktionen/', $webDownloadMcpResponseDto->toLlmMarkdown());
        self::assertSame(BrowserDownloadAnswersService::EXACT_PATHS_SENTENCE, $webDownloadMcpResponseDto->buildPlatformNoteForModel());
        self::assertNull(WebDownloadMcpResponseDto::withText('x')->buildPlatformNoteForModel());
    }

    /** The manifest path is the one the drive answered for it, not one built from the folder */
    public function testTheManifestPathIsThePathTheDriveAnswered(): void
    {
        $recordingDownloadFileSink = new RecordingDownloadFileSink();
        $recordingDownloadFileSink->renamedFileNames[BrowserDownloadWorkService::MANIFEST_FILE_NAME] = 'manifest-2.json';
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService($recordingDownloadFileSink);
        $browserDownload = $this->runSavedPageJob($wiredBrowserDownloadsService, 'https://www.example.com/de-de/funktionen');
        $answersService = new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService);

        $manifestRows = array_values(array_filter(
            $wiredBrowserDownloadsService->rows->files,
            static fn (BrowserDownloadFile $browserDownloadFile): bool => $browserDownloadFile->role === BrowserDownloadFile::ROLE_MANIFEST
        ));
        self::assertCount(1, $manifestRows, 'the manifest has a row of its own');
        self::assertSame('web/example.com/pages/de-de-funktionen/manifest-2.json', $manifestRows[0]->drivePath);

        $pagesAnswer = $answersService->buildPagesAnswer($browserDownload);
        self::assertStringContainsString('Manifest: web/example.com/pages/de-de-funktionen/manifest-2.json', $pagesAnswer);
        self::assertStringNotContainsString('manifest 1', $pagesAnswer, 'the manifest is not counted among the page files');
        self::assertStringContainsString('manifest web/example.com/pages/de-de-funktionen/manifest-2.json', $answersService->buildProgressAnswer($browserDownload));
        self::assertSame(['web/example.com/pages/de-de-funktionen/manifest-2.json'], $answersService->findListedSavedPages($browserDownload)->getManifestPaths());
        $reportText = (new WiredBrowserDownloadReportsService($wiredBrowserDownloadsService))->buildReportText($browserDownload);
        self::assertStringContainsString('Saved pages (manifest of each): web/example.com/pages/de-de-funktionen/manifest-2.json.', $reportText);
    }

    /** A page done before the manifest got a row: the answers name `<folder>/manifest.json` */
    public function testAPageWithoutAManifestRowFallsBackToTheFolder(): void
    {
        $answersService = new BrowserDownloadAnswersService();
        $pageHtmlFile = BrowserDownloadFile::newInstance();
        $pageHtmlFile->role = BrowserCaptureFile::ROLE_HTML;
        $pageHtmlFile->state = BrowserDownloadFile::STATE_STORED;
        $pageHtmlFile->drivePath = 'web/example.com/pages/funktionen/page.html';
        $oldPageFiles = new BrowserDownloadFiles();
        $oldPageFiles->add($pageHtmlFile);
        self::assertSame('web/example.com/pages/funktionen/manifest.json', $answersService->findManifestPath($oldPageFiles, 'web/example.com/pages/funktionen'));

        $failedManifestFile = BrowserDownloadFile::newInstance();
        $failedManifestFile->role = BrowserDownloadFile::ROLE_MANIFEST;
        $failedManifestFile->state = BrowserDownloadFile::STATE_FAILED;
        $failedManifestFile->drivePath = 'web/example.com/pages/funktionen/other.json';
        $oldPageFiles->add($failedManifestFile);
        self::assertNull($answersService->findManifestPath($oldPageFiles, 'web/example.com/pages/funktionen'), 'a manifest the drive refused has no path: neither its own nor the folder fallback');
    }

    /**
     * A manifest the drive refused: listed under "Not saved:" (it counts in `failedCount`), no `Manifest:` line and no
     * manifest in the saved-page lines, the facts or the end report (the fallback path does not exist)
     */
    public function testARefusedManifestIsListedAsNotSavedAndNamedNowhere(): void
    {
        $recordingDownloadFileSink = new RecordingDownloadFileSink();
        $recordingDownloadFileSink->quarantinedFileNames[] = BrowserDownloadWorkService::MANIFEST_FILE_NAME;
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService($recordingDownloadFileSink);
        $browserDownload = $this->runSavedPageJob($wiredBrowserDownloadsService, 'https://www.example.com/de-de/funktionen');
        $answersService = new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService);
        self::assertSame(1, (int)$browserDownload->failedCount, 'the refused manifest counts as failed');

        $pagesAnswer = $answersService->buildPagesAnswer($browserDownload);
        self::assertStringContainsString('Folder: web/example.com/pages/de-de-funktionen/', $pagesAnswer);
        self::assertStringNotContainsString('Manifest:', $pagesAnswer, 'no path of a manifest that does not exist');
        self::assertMatchesRegularExpression('~Not saved:\n- manifest\.json: quarantined~', $pagesAnswer, 'the refused manifest is listed with what failed');

        $browserDownloadSavedPages = $answersService->findListedSavedPages($browserDownload);
        self::assertSame(['web/example.com/pages/de-de-funktionen'], $browserDownloadSavedPages->getFolderPaths());
        self::assertSame([], $browserDownloadSavedPages->getManifestPaths());
        self::assertNull($browserDownloadSavedPages->first()?->manifestPath);

        $progressAnswer = $answersService->buildProgressAnswer($browserDownload);
        self::assertStringContainsString('folder web/example.com/pages/de-de-funktionen/, manifest not saved', $progressAnswer);
        self::assertStringContainsString('- manifest.json: quarantined', $progressAnswer);
        self::assertStringNotContainsString('de-de-funktionen/manifest.json', $progressAnswer);

        $reportText = (new WiredBrowserDownloadReportsService($wiredBrowserDownloadsService))->buildReportText($browserDownload);
        self::assertStringNotContainsString('manifest.json', $reportText);
    }

    /** The saved pages of an answer come from one lookup of at most LISTED_SAVED_PAGES + 1 pages, shared by text and facts */
    public function testTheSavedPagesAreLoadedOnceAndLimited(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $browserDownload = BrowserDownload::newInstance();
        $browserDownload->kind = BrowserDownload::KIND_SITE;
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->startUrl = 'https://example.com/';
        $browserDownload->folderPath = 'web/example.com';
        $browserDownload = $wiredBrowserDownloadsService->saveJob($browserDownload);
        $pagesService = $wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadPagesService;
        $filesService = $wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadFilesService;
        for ($pageNumber = 1; $pageNumber <= 12; $pageNumber++) {
            $browserDownloadPage = BrowserDownloadPage::newInstance();
            $browserDownloadPage->browserDownloadId = (int)$browserDownload->id;
            $browserDownloadPage->url = 'https://example.com/p' . $pageNumber;
            $browserDownloadPage->state = BrowserDownloadPage::STATE_DONE;
            $browserDownloadPage->folderPath = 'web/example.com/pages/p' . $pageNumber;
            $browserDownloadPage = $pagesService->savePage($browserDownloadPage);
            $manifestFile = BrowserDownloadFile::newInstance();
            $manifestFile->browserDownloadId = (int)$browserDownload->id;
            $manifestFile->browserDownloadPageId = (int)$browserDownloadPage->id;
            $manifestFile->role = BrowserDownloadFile::ROLE_MANIFEST;
            $manifestFile->state = BrowserDownloadFile::STATE_STORED;
            $manifestFile->drivePath = 'web/example.com/pages/p' . $pageNumber . '/manifest.json';
            $filesService->saveFile($manifestFile);
        }
        $answersService = new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService);

        $browserDownloadSavedPages = $answersService->findListedSavedPages($browserDownload);
        $progressAnswer = $answersService->buildProgressAnswer($browserDownload, null, $browserDownloadSavedPages);

        self::assertSame([BrowserDownloadAnswersService::LISTED_SAVED_PAGES + 1], $pagesService->findPagesInStatesCalls, 'one limited lookup, the answer reuses it');
        self::assertCount(BrowserDownloadAnswersService::LISTED_SAVED_PAGES, $browserDownloadSavedPages->getElements());
        self::assertTrue($browserDownloadSavedPages->hasMorePages);
        self::assertStringContainsString('manifest web/example.com/pages/p10/manifest.json', $progressAnswer);
        self::assertStringNotContainsString('pages/p11', $progressAnswer);
        self::assertStringContainsString('- … (every page in web/example.com/site.json)', $progressAnswer);
    }

    /**
     * Every download tool returns untrusted content, so its answer is screened whatever the tool's effect: the answers
     * and the end report state facts; what to do (tell the operator, ask again, stop, resume, never run) is guidance
     */
    public function testTheAnswersStateFactsAndTheGuidanceSaysWhatToDo(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/big.zip', ScriptedFetch::cut('PK', 100));
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, new BrowserFileSinkContext(), ['https://www.example.com/big.zip'], new BrowserDownloadParameters());
        $browserDownload = $wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);
        $answersService = new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService);
        $instructionMarks = ['getWebDownload', 'Tell the operator', 'Ask again', 'never run', 'stop it'];

        $runningAnswer = $answersService->buildProgressAnswer($browserDownload);
        self::assertStringContainsString(BrowserDownloadAnswersService::RUNNING_SENTENCE, $runningAnswer);
        foreach ($instructionMarks as $instructionMark) {
            self::assertStringNotContainsString($instructionMark, $runningAnswer);
        }
        self::assertContains(BrowserDownloadAnswersService::RUNNING_GUIDANCE, $answersService->buildGuidanceLines($browserDownload));

        $browserDownload->state = BrowserDownload::STATE_STOPPED;
        $browserDownload->reason = 'stopped by the operator';
        $stoppedAnswer = $answersService->buildProgressAnswer($browserDownload);
        $reportText = (new WiredBrowserDownloadReportsService($wiredBrowserDownloadsService))->buildReportText($browserDownload);
        self::assertStringContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $stoppedAnswer);
        self::assertStringContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $reportText);
        foreach ($instructionMarks as $instructionMark) {
            self::assertStringNotContainsString($instructionMark, $stoppedAnswer);
            self::assertStringNotContainsString($instructionMark, $reportText);
        }
        $stoppedGuidanceLines = $answersService->buildGuidanceLines($browserDownload);
        self::assertContains(BrowserDownloadAnswersService::RESUME_GUIDANCE, $stoppedGuidanceLines);
        self::assertNotContains(BrowserDownloadAnswersService::RUNNING_GUIDANCE, $stoppedGuidanceLines);

        $scanPendingFile = BrowserDownloadFile::newInstance();
        $scanPendingFile->browserDownloadId = (int)$browserDownload->id;
        $scanPendingFile->state = BrowserDownloadFile::STATE_SCAN_PENDING;
        $wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadFilesService->saveFile($scanPendingFile);
        self::assertSame(sprintf(BrowserDownloadAnswersService::SCAN_PENDING_SENTENCE, 1), $answersService->buildScanPendingLine($browserDownload));
        self::assertStringNotContainsString('Tell the operator', (new WiredBrowserDownloadReportsService($wiredBrowserDownloadsService))->buildReportText($browserDownload));
        self::assertContains(BrowserDownloadAnswersService::SCAN_PENDING_GUIDANCE, $answersService->buildGuidanceLines($browserDownload));
    }

    public function testALongAnswerIsCutAtALineEnd(): void
    {
        $answersService = new BrowserDownloadAnswersService();
        $longAnswer = implode("\n", array_fill(0, 400, str_repeat('x', 40)));

        $cutAnswer = $answersService->capAnswer($longAnswer);

        self::assertLessThanOrEqual(6000, mb_strlen($cutAnswer));
        self::assertStringEndsWith('manifest.json of each page folder)', $cutAnswer);
        $keptLines = array_slice(explode("\n", $cutAnswer), 0, -1);
        self::assertSame([str_repeat('x', 40)], array_values(array_unique($keptLines)), 'no half line before the note');
    }

    public function testAFileLineOfAQuarantinedFileSaysNobodyCanReadIt(): void
    {
        $browserDownloadFile = BrowserDownloadFile::newInstance();
        $browserDownloadFile->name = 'invoice.pdf';
        $browserDownloadFile->state = BrowserDownloadFile::STATE_QUARANTINED;

        self::assertStringContainsString('quarantined', (new BrowserDownloadAnswersService())->buildFileLine($browserDownloadFile));
    }

    public function testSizesUseTheDrivesBinaryUnits(): void
    {
        self::assertSame('256 MB', BrowserDownloadReportsService::formatBytes(268435456));
        self::assertSame('1 GB', BrowserDownloadReportsService::formatBytes(1073741824));
        self::assertSame('1.5 KB', BrowserDownloadReportsService::formatBytes(1536));
        self::assertSame('10 B', BrowserDownloadReportsService::formatBytes(10));
    }

    /** A page job of one address, run to its end on the wired rows */
    protected function runSavedPageJob(WiredBrowserDownloadsService $wiredBrowserDownloadsService, string $pageUrl): BrowserDownload
    {
        $scriptedRenderer = $wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => 'job-1']);
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_ANALYSE, (object)[
            'reason' => 'OK',
            'captureId' => 'cap-1',
            'page' => (object)['url' => $pageUrl, 'statusCode' => 200, 'title' => 'Funktionen'],
            'files' => [],
        ]);
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->conversationId = 7;
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_PAGE, $browserFileSinkContext, [$pageUrl], new BrowserDownloadParameters());
        return $wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);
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
