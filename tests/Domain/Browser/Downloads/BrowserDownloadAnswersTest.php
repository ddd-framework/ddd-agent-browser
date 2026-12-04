<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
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
        self::assertStringContainsString(BrowserDownloadAnswersService::FOREIGN_NOTE, $pagesAnswer, 'ask before the media library');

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
        self::assertStringContainsString(BrowserDownloadAnswersService::PATHS_SENTENCE, $filesAnswer);
        self::assertStringContainsString('in the shell write /workspace/<path>', $filesAnswer);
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

    protected function answer(string $action, object $data): BrowserSessionAnswer
    {
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->action = $action;
        $browserSessionAnswer->fillFromRendererData($data);
        return $browserSessionAnswer;
    }
}
