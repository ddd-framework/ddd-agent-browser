<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Tests\Browser\Fakes\ConfiguredRootBrowserFileSinksService;
use DDD\Tests\Browser\Fakes\Downloads\RecordingDownloadFileSink;
use DDD\Tests\Browser\Fakes\Downloads\ScriptedFetch;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadAnswersService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadReportsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use PHPUnit\Framework\TestCase;

/** `AI.Browser.downloads.rootFolder`: the folder the files of sites go under, `web` by default */
class BrowserWebRootFolderTest extends TestCase
{
    public function testWithoutTheSettingTheRootIsWeb(): void
    {
        self::assertSame('web', (new ConfiguredRootBrowserFileSinksService())->getWebRootFolder());
        self::assertSame('web', (new ConfiguredRootBrowserFileSinksService('  '))->getWebRootFolder());
        self::assertSame('web/example.com', (new ConfiguredRootBrowserFileSinksService())->buildWebFolder('https://www.Example.com/a'));
        self::assertSame(BrowserFileSinksService::DEFAULT_WEB_ROOT_FOLDER, 'web');
    }

    public function testAConfiguredRootPrefixesTheSiteFolder(): void
    {
        self::assertSame('.agent/web/example.com', (new ConfiguredRootBrowserFileSinksService('.agent/web'))->buildWebFolder('https://www.example.com/'));
        self::assertSame('downloads/unknown-site', (new ConfiguredRootBrowserFileSinksService('downloads'))->buildWebFolder(null));
    }

    public function testTheRootIsAPlainRelativeFolderOfAtMostTwoSegments(): void
    {
        foreach (['web', '.agent/web', 'Web_Downloads', 'agent-files/web.v2', '.web', 'a', '.a', str_repeat('a', 119), '.' . str_repeat('a', 119)] as $validRootFolder) {
            self::assertNull(BrowserFileSinksService::findInvalidWebRootFolderReason($validRootFolder), $validRootFolder);
        }
        foreach (['/web', 'web/', '../web', 'a/../web', '.', '..', 'a//b', 'a/b/c', 'we b', 'web\\x', '..agent/web', '.agent/.', 'web.', '.agent/web.', 'web../x', str_repeat('a', 121)] as $invalidRootFolder) {
            self::assertNotNull(BrowserFileSinksService::findInvalidWebRootFolderReason($invalidRootFolder), $invalidRootFolder);
        }
    }

    public function testAnInvalidSettingFailsWithItsName(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage(BrowserFileSinksService::WEB_ROOT_FOLDER_SETTING);
        (new ConfiguredRootBrowserFileSinksService('../outside'))->buildWebFolder('https://example.com/');
    }

    /** A segment ending in a dot is refused with its reason: drives and file systems strip or refuse a trailing dot */
    public function testASegmentEndingInADotIsRefused(): void
    {
        self::assertStringContainsString('no trailing dot', (string)BrowserFileSinksService::findInvalidWebRootFolderReason('web.'));
        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage(BrowserFileSinksService::WEB_ROOT_FOLDER_SETTING . ' "web." is no valid folder');
        (new ConfiguredRootBrowserFileSinksService('web.'))->getWebRootFolder();
    }

    /** A setting that is no string (an array, a number, a bool) fails loudly instead of falling back to `web` */
    public function testASettingThatIsNoStringFailsWithItsName(): void
    {
        foreach ([['.agent', 'web'], 42, true] as $configuredValue) {
            try {
                (new ConfiguredRootBrowserFileSinksService($configuredValue))->buildWebFolder('https://example.com/');
                self::fail('no fallback to web for ' . get_debug_type($configuredValue));
            } catch (InternalErrorException $internalErrorException) {
                self::assertStringContainsString(BrowserFileSinksService::WEB_ROOT_FOLDER_SETTING . ' is no valid folder: a string', $internalErrorException->getMessage());
                self::assertStringContainsString(get_debug_type($configuredValue), $internalErrorException->getMessage());
            }
        }
        self::assertSame('web', (new ConfiguredRootBrowserFileSinksService(null))->getWebRootFolder(), 'a missing setting stays web');
    }

    /** A download under `.agent/web`: the job, its pages, the answers and the end report name the configured root */
    public function testADownloadLandsUnderTheConfiguredRootAndTheAnswersNameIt(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService(new RecordingDownloadFileSink(), new ConfiguredRootBrowserFileSinksService('.agent/web'));
        $scriptedRenderer = $wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => 'job-1']);
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_ANALYSE, (object)[
            'reason' => 'OK',
            'captureId' => 'cap-1',
            'page' => (object)['url' => 'https://www.example.com/de-de/funktionen', 'statusCode' => 200, 'title' => 'Funktionen'],
            'files' => [],
        ]);
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->conversationId = 7;
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_PAGE, $browserFileSinkContext, ['https://www.example.com/de-de/funktionen'], new BrowserDownloadParameters());
        $browserDownload = $wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);
        $answersService = new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService);

        self::assertSame('.agent/web/example.com', $browserDownload->folderPath);
        self::assertArrayHasKey('.agent/web/example.com/pages/de-de-funktionen/manifest.json', $wiredBrowserDownloadsService->recordingDownloadFileSink->storedBytesByPath);
        $pagesAnswer = $answersService->buildPagesAnswer($browserDownload);
        self::assertStringContainsString('Folder: .agent/web/example.com/pages/de-de-funktionen/', $pagesAnswer);
        self::assertStringContainsString('Manifest: .agent/web/example.com/pages/de-de-funktionen/manifest.json', $pagesAnswer);
        $progressAnswer = $answersService->buildProgressAnswer($browserDownload);
        $reportText = (new WiredBrowserDownloadReportsService($wiredBrowserDownloadsService))->buildReportText($browserDownload);
        foreach ([$pagesAnswer, $progressAnswer, $reportText] as $answerText) {
            self::assertDoesNotMatchRegularExpression('~(?<!\.agent/)web/example\.com~', $answerText, 'never a literal web/ beside the configured root');
        }
        self::assertStringContainsString('stored in .agent/web/example.com', $reportText);
        self::assertStringContainsString('.agent/web/example.com/pages/de-de-funktionen/manifest.json', $reportText);
    }

    public function testAFileJobLandsUnderTheConfiguredRoot(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService(new RecordingDownloadFileSink(), new ConfiguredRootBrowserFileSinksService('.agent/web'));
        $wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch('https://www.example.com/a.txt', ScriptedFetch::whole('hello', 'text/plain'));
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, new BrowserFileSinkContext(), ['https://www.example.com/a.txt'], new BrowserDownloadParameters());
        $browserDownload = $wiredBrowserDownloadsService->runJob($browserDownload, 60, false, false);

        self::assertSame('.agent/web/example.com/files', $browserDownload->folderPath);
        self::assertStringContainsString('- a.txt: .agent/web/example.com/files/a.txt', (new WiredBrowserDownloadAnswersService($wiredBrowserDownloadsService))->buildFilesAnswer($browserDownload));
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
