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
        self::assertStringContainsString('getWebDownload with download ' . $browserDownload->getPublicKey(), $reportText);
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
        self::assertStringNotContainsString(BrowserDownloadAnswersService::PATHS_SENTENCE, $filesAnswer, 'guidance stays out of the screened result');
        $guidanceLines = (new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService))->buildGuidanceLines($browserDownload);
        self::assertSame([BrowserDownloadAnswersService::PATHS_SENTENCE], $guidanceLines, 'a file job: where the paths are, nothing on page folders');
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

        self::assertSame(['web/example.com/pages/de-de-funktionen'], $answersService->findSavedPageFolderPaths($browserDownload));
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
