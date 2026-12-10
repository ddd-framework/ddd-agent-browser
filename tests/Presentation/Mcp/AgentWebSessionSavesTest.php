<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Presentation\Mcp;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserLogoCandidates;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessages;
use DDD\Domain\AI\Entities\Conversations\Widgets\ImageGalleryConversationWidget;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Tests\Browser\Fakes\ClickDownloadsOnBrowserRendererService;
use DDD\Presentation\Mcp\Client\Browser\AgentWebSavesMCPPackage;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserClickRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserGuidedMcpResponseDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserNavigateRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserPressKeyRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\LogoFindRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\PageAssetsListRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\PageAssetsSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\PageSnapshotSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadGetRequestDto;
use DDD\Tests\Browser\Fakes\Downloads\InteractiveBrowserAgentSessionsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadAnswersService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use DDD\Tests\Browser\Fakes\FeaturesBrowserRendererService;
use DDD\Tests\Browser\Fakes\Packages\WiredAgentWebAssetsMCPPackage;
use DDD\Tests\Browser\Fakes\Packages\WiredAgentWebBrowserMCPPackage;
use DDD\Tests\Browser\Fakes\Packages\WiredAgentWebDownloadsMCPPackage;
use DDD\Tests\Browser\Fakes\Packages\WiredAgentWebLogoMCPPackage;
use DDD\Tests\Browser\Fakes\Packages\WiredAgentWebPageSnapshotMCPPackage;
use DDD\Tests\Browser\Fakes\Downloads\RecordingDownloadFileSink;
use DDD\Infrastructure\Exceptions\BadRequestException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The session save tools on a scripted renderer, rows in memory and a recording sink that names drive references:
 * the page snapshot as one folder, the asset list and saves, the logo candidates with the gallery (never a saved logo
 * in a list), a click download, the newest job, the feature gates and the settings each call carries.
 */
class AgentWebSessionSavesTest extends TestCase
{
    protected const string PAGE_URL = 'https://www.example.com/about';

    protected WiredBrowserDownloadsService $wiredBrowserDownloadsService;

    protected InteractiveBrowserAgentSessionsService $browserAgentSessionsService;

    protected RecordingDownloadFileSink $recordingDownloadFileSink;

    protected function setUp(): void
    {
        $this->wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $this->recordingDownloadFileSink = $this->wiredBrowserDownloadsService->recordingDownloadFileSink;
        $this->recordingDownloadFileSink->namesReferences = true;
        $this->browserAgentSessionsService = new InteractiveBrowserAgentSessionsService($this->wiredBrowserDownloadsService->scriptedDownloadRendererService);
        $browserSession = BrowserSession::newInstance();
        $browserSession->sessionKey = 'sess-1';
        $browserSession->currentUrl = static::PAGE_URL;
        $browserSession->currentTitle = 'About us';
        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession = $browserSession;
    }

    public function testASnapshotIsOneFolderNamedAfterThePageAndListsWhatDidNotFit(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_PAGE_SNAPSHOT, (object)[
            'reason' => 'OK', 'captureId' => 'c4', 'page' => (object)['url' => static::PAGE_URL, 'title' => 'About us', 'statusCode' => 200],
            'files' => [
                (object)['fileId' => 'f1', 'path' => 'index.html', 'role' => 'dom', 'mimeType' => 'text/html', 'held' => true],
                (object)['fileId' => 'f2', 'path' => 'css/site.css', 'role' => 'stylesheet', 'sourceUrl' => 'https://www.example.com/site.css', 'held' => true],
                (object)['fileId' => 'f3', 'path' => 'manifest.json', 'role' => 'manifest', 'held' => true],
            ],
            'skipped' => [(object)['path' => 'js/app.js', 'role' => 'script', 'sourceUrl' => 'https://www.example.com/app.js', 'size' => 812345, 'reason' => 'cap']],
            'heldBytes' => 100, 'capBytes' => 96000000,
        ]);
        $this->scriptFilesPacket(['f1' => '<html><body>About</body></html>', 'f2' => 'body{color:red}', 'f3' => '{"manifestVersion":1}']);

        $responseDto = (new WiredAgentWebPageSnapshotMCPPackage())->browserSavePageSnapshot(
            new PageSnapshotSaveRequestDto(),
            $this->browserAgentSessionsService,
            new BrowserAgentAnswersService(),
            $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(),
            $this->wiredBrowserDownloadsService->browserFileSinksService,
            $this->buildProvenance()
        );

        self::assertStringStartsWith('Download dl-1: done.', $responseDto->text);
        $storedPaths = array_keys($this->recordingDownloadFileSink->storedBytesByPath);
        self::assertCount(3, $storedPaths);
        self::assertMatchesRegularExpression('~^web/example\.com/snapshots/about-\d{8}-\d{6}/index\.html$~', $storedPaths[0], 'one folder named after the page');
        self::assertStringEndsWith('/css/site.css', $storedPaths[1], 'a file keeps its path inside the folder');
        self::assertStringEndsWith('/manifest.json', $storedPaths[2], 'the renderer\'s manifest, no second one of PHP');
        self::assertStringContainsString('Page: drive/801 (', $responseDto->text, 'the page is named by its drive reference');
        self::assertStringContainsString('1 cap', $responseDto->text, 'what did not fit is named with the reason cap');
        self::assertStringContainsString('js/app.js', $responseDto->text);
        $snapshotRequest = $this->findRequests(BrowserRendererContract::SESSION_ACTION_PAGE_SNAPSHOT)[0];
        self::assertSame('sess-1', $snapshotRequest->sessionKey);
        self::assertNull($snapshotRequest->maxFileBytes, 'the snapshot has its own cap, no per-file cap');
        self::assertStringContainsString('never open index.html', strtolower((string)$responseDto->buildPlatformNoteForModel()));
    }

    public function testTheAssetListNamesIdsAndPagesOn(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_ASSETS, (object)[
            'reason' => 'OK', 'total' => 23, 'nextCursor' => 1, 'counts' => (object)['image' => 4, 'svg' => 1],
            'assets' => [(object)['id' => 'a3', 'kind' => 'image', 'region' => 'main', 'url' => 'https://www.example.com/photo.png', 'mime' => 'image/png',
                'size' => 48211, 'width' => 400, 'height' => 200, 'naturalWidth' => 1600, 'naturalHeight' => 800, 'alt' => 'Team', 'ref' => 'e14', 'buffered' => true]],
        ]);
        $requestDto = new PageAssetsListRequestDto();
        $requestDto->kinds = ['image', 'svg'];
        $responseDto = (new WiredAgentWebAssetsMCPPackage())->browserListAssets($requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());

        self::assertStringContainsString('- a3 image · main · 1600×800 · png · alt: Team · /photo.png', $responseDto->text, 'natural size, short type, the own host as path');
        self::assertStringContainsString('Paths are relative to https://www.example.com.', $responseDto->text);
        self::assertStringContainsString('(page: image 4, svg 1)', $responseDto->text, 'the totals per kind stay');
        self::assertStringNotContainsString('ref e14', $responseDto->text, 'the id saves it: no ref');
        self::assertStringContainsString('More: browserListAssets with cursor 1.', $responseDto->text);
        self::assertSame(['image', 'svg'], $this->findRequests(BrowserRendererContract::SESSION_ACTION_ASSETS)[0]->kinds);
        self::assertNull($this->findRequests(BrowserRendererContract::SESSION_ACTION_ASSETS)[0]->limit, 'no filter: the renderer pages with its default');
    }

    public function testAFilteredAssetListReadsEveryRendererPageAndPagesOverTheMatches(): void
    {
        $firstAssets = [];
        for ($assetNumber = 1; $assetNumber <= 200; $assetNumber++) {
            $firstAssets[] = (object)['id' => 'a' . $assetNumber, 'kind' => 'image', 'region' => $assetNumber % 2 === 0 ? 'header' : 'main', 'url' => 'https://www.example.com/img/' . ($assetNumber <= 30 ? 'logo-' : 'photo-') . $assetNumber . '.png', 'mime' => 'image/png', 'buffered' => true];
        }
        $this->script(BrowserRendererContract::SESSION_ACTION_ASSETS, (object)['reason' => 'OK', 'total' => 202, 'nextCursor' => 200, 'counts' => (object)['image' => 201, 'svg' => 1], 'assets' => $firstAssets]);
        $this->script(BrowserRendererContract::SESSION_ACTION_ASSETS, (object)['reason' => 'OK', 'total' => 202, 'nextCursor' => null, 'counts' => (object)['image' => 201, 'svg' => 1], 'assets' => [
            (object)['id' => 'a201', 'kind' => 'svg', 'region' => 'header', 'url' => null, 'mime' => 'image/svg+xml', 'width' => 120, 'height' => 40, 'alt' => 'Brand of the house', 'buffered' => true],
            (object)['id' => 'a202', 'kind' => 'image', 'region' => 'header', 'url' => 'https://cdn.example.net/a/b.png', 'mime' => 'image/png', 'alt' => 'Partner', 'buffered' => true],
        ]]);
        $requestDto = new PageAssetsListRequestDto();
        $requestDto->kinds = ['image', 'svg'];
        $requestDto->match = 'logo|BRAND';
        $requestDto->regions = ['header'];
        $responseDto = (new WiredAgentWebAssetsMCPPackage())->browserListAssets($requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());

        $assetRequests = $this->findRequests(BrowserRendererContract::SESSION_ACTION_ASSETS);
        self::assertCount(2, $assetRequests, 'the filter reads the whole list');
        self::assertSame(['0', '200'], [$assetRequests[0]->cursor, $assetRequests[1]->cursor]);
        self::assertSame(BrowserRendererContract::MAX_ASSET_PAGE_SIZE, $assetRequests[0]->limit);
        self::assertStringContainsString('match "logo|BRAND" in header: 16 shown of 16 matching (page: image 201, svg 1).', $responseDto->text, '15 header logos and the inline SVG by its title');
        self::assertStringContainsString('- a2 image · header · png · /img/logo-2.png', $responseDto->text);
        self::assertStringContainsString('- a201 svg · header · shown 120×40 · alt: Brand of the house', $responseDto->text, 'an inline SVG names no type');
        self::assertStringNotContainsString('photo-', $responseDto->text);
        self::assertStringNotContainsString('a202', $responseDto->text, 'a header picture that does not match');
        self::assertStringNotContainsString('More:', $responseDto->text);
    }

    public function testAFilteredAssetListShowsTwentyByDefaultAndPagesOnWithTheSameFilters(): void
    {
        $assets = [];
        for ($assetNumber = 1; $assetNumber <= 25; $assetNumber++) {
            $assets[] = (object)['id' => 'a' . $assetNumber, 'kind' => 'icon', 'region' => null, 'url' => 'https://www.example.com/icon-' . $assetNumber . '.png', 'mime' => 'image/png', 'buffered' => true];
        }
        $this->script(BrowserRendererContract::SESSION_ACTION_ASSETS, (object)['reason' => 'OK', 'total' => 25, 'nextCursor' => null, 'counts' => (object)['icon' => 25], 'assets' => $assets]);
        $this->script(BrowserRendererContract::SESSION_ACTION_ASSETS, (object)['reason' => 'OK', 'total' => 25, 'nextCursor' => null, 'counts' => (object)['icon' => 25], 'assets' => $assets]);
        $requestDto = new PageAssetsListRequestDto();
        $requestDto->match = 'icon';
        $firstResponseDto = (new WiredAgentWebAssetsMCPPackage())->browserListAssets($requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());
        $requestDto->cursor = 20;
        $secondResponseDto = (new WiredAgentWebAssetsMCPPackage())->browserListAssets($requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());

        self::assertStringContainsString('20 shown of 25 matching', $firstResponseDto->text);
        self::assertStringContainsString('More: browserListAssets with cursor 20 and the same filters.', $firstResponseDto->text);
        self::assertStringContainsString('5 shown of 25 matching', $secondResponseDto->text);
        self::assertStringContainsString('- a25 icon', $secondResponseDto->text);
        self::assertStringNotContainsString('- a20 icon', $secondResponseDto->text);
    }

    public function testUrlsNoneListsIdsOnlyAndAnAssetNotBufferedKeepsItsWholeAddress(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_ASSETS, (object)['reason' => 'OK', 'total' => 2, 'nextCursor' => null, 'counts' => (object)['image' => 2], 'assets' => [
            (object)['id' => 'a1', 'kind' => 'image', 'region' => 'header', 'url' => 'https://www.example.com/logo.svg?ver=6.4.2-long-cache-buster', 'mime' => 'image/svg+xml', 'buffered' => true],
            (object)['id' => 'a2', 'kind' => 'image', 'region' => 'footer', 'url' => 'https://www.example.com/footer-logo.png?ver=6.4.2-long-cache-buster', 'mime' => 'image/png', 'buffered' => false],
        ]]);
        $requestDto = new PageAssetsListRequestDto();
        $requestDto->urls = 'none';
        $responseDto = (new WiredAgentWebAssetsMCPPackage())->browserListAssets($requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());

        self::assertStringContainsString("- a1 image · header · svg\n", $responseDto->text);
        self::assertStringContainsString('- a2 image · footer · png · not buffered · https://www.example.com/footer-logo.png?ver=6.4.2-long-cache-buster', $responseDto->text, 'saved by its address, so shown whole');
        self::assertStringNotContainsString('Paths are relative', $responseDto->text);
    }

    public function testTheListRefusesAnUnknownRegionUrlsModeOrABrokenRegex(): void
    {
        foreach ([['regions', ['sidebar'], '`regions` takes'], ['urls', 'short', '`urls` is relative or full or none'], ['match', 'logo|(brand', 'is no valid regex']] as [$argumentName, $value, $expectedText]) {
            $requestDto = new PageAssetsListRequestDto();
            $requestDto->$argumentName = $value;
            try {
                (new WiredAgentWebAssetsMCPPackage())->browserListAssets($requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());
                self::fail($argumentName . ' should be refused');
            } catch (BadRequestException $badRequestException) {
                self::assertStringContainsString($expectedText, $badRequestException->getMessage());
            }
        }
        self::assertSame([], $this->findRequests(BrowserRendererContract::SESSION_ACTION_ASSETS), 'refused before the renderer is asked');
    }

    public function testSavedAssetsCarryTheirDriveReferenceAndPixelSize(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_SAVE_ASSETS, (object)[
            'reason' => 'OK', 'captureId' => 'c5',
            'files' => [(object)['fileId' => 'f1', 'assetId' => 'a3', 'form' => 'source', 'name' => 'a3-photo-1600.png', 'mimeType' => 'image/png',
                'sourceUrl' => 'https://www.example.com/photo.png', 'width' => 1600, 'height' => 800, 'held' => true]],
            'skipped' => [(object)['assetId' => 'a9', 'form' => 'source', 'reason' => 'NOT_BUFFERED', 'message' => 'the page did not load it']],
        ]);
        $this->scriptFilesPacket(['f1' => "\x89PNG\r\n\x1a\nphoto"]);
        $requestDto = new PageAssetsSaveRequestDto();
        $requestDto->ids = ['a3', 'a9'];
        $responseDto = (new WiredAgentWebAssetsMCPPackage())->browserSaveAssets(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );

        self::assertStringStartsWith('Download dl-1: done.', $responseDto->text);
        self::assertStringContainsString('a3-photo-1600.png: drive/801 (web/example.com/assets/a3-photo-1600.png) · 1600×800 px', $responseDto->text);
        self::assertStringContainsString('NOT_BUFFERED', $responseDto->text, 'a refused asset is named with its reason');
        $saveRequest = $this->findRequests(BrowserRendererContract::SESSION_ACTION_SAVE_ASSETS)[0];
        self::assertSame(['a3', 'a9'], $saveRequest->ids);
        self::assertSame('source', $saveRequest->form);
        self::assertSame(BrowserRendererService::DEFAULT_MAX_FILE_BYTES, $saveRequest->maxFileBytes, 'the host\'s per-file cap goes with the save');
    }

    public function testAnUnsureLogoListNeverClaimsASavedLogoAndShowsTheContactSheet(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_LOGO, (object)[
            'reason' => 'OK', 'decision' => 'unsure', 'captureId' => 'c6',
            'candidates' => [
                (object)['candidate' => 1, 'source' => 'homeLink', 'type' => 'background', 'url' => 'https://www.example.com/logo.svg', 'width' => 210, 'height' => 35, 'confidence' => 0.55],
                (object)['candidate' => 2, 'source' => 'topLogo', 'type' => 'img', 'url' => 'https://www.example.com/icon-ai.gif', 'width' => 64, 'height' => 64, 'confidence' => 0.45],
            ],
            'files' => [(object)['fileId' => 'f1', 'name' => 'logo-candidates.png', 'mimeType' => 'image/png', 'held' => true, 'preview' => true]],
        ]);
        $this->scriptFilesPacket(['f1' => "\x89PNG\r\n\x1a\nsheet"]);
        $wiredAgentWebLogoMCPPackage = new WiredAgentWebLogoMCPPackage();
        $responseDto = $wiredAgentWebLogoMCPPackage->browserFindLogo(
            new LogoFindRequestDto(), $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );

        self::assertStringStartsWith('Download dl-1: done.', $responseDto->text);
        self::assertStringContainsString('no logo was saved', $responseDto->text);
        self::assertStringContainsString('decision: unsure', $responseDto->text);
        self::assertStringContainsString('1. homeLink background 210×35 px · confidence 0.55', $responseDto->text);
        self::assertStringNotContainsString('logo.png', $responseDto->text, 'no logo file in a list');
        self::assertCount(1, $wiredAgentWebLogoMCPPackage->recordingAIConversationMessagesService->appendedWidgets);
        /** @var ImageGalleryConversationWidget $galleryWidget */
        $galleryWidget = $wiredAgentWebLogoMCPPackage->recordingAIConversationMessagesService->appendedWidgets[0];
        self::assertInstanceOf(ImageGalleryConversationWidget::class, $galleryWidget);
        self::assertSame('drive/801', $galleryWidget->files[0]['reference']);
        self::assertStringContainsString('browserFindLogo with that candidate', (string)$responseDto->buildPlatformNoteForModel());
        self::assertNull($this->findRequests(BrowserRendererContract::SESSION_ACTION_LOGO)[0]->candidate);
    }

    public function testAChosenCandidateIsSavedIntoTheSiteFolder(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_LOGO, (object)[
            'reason' => 'OK', 'decision' => 'unsure', 'captureId' => 'c7',
            'chosen' => (object)['candidate' => 2, 'source' => 'topLogo', 'type' => 'svg', 'width' => 120, 'height' => 40, 'confidence' => 0.45],
            'files' => [(object)['fileId' => 'f1', 'name' => 'logo.png', 'mimeType' => 'image/png', 'width' => 240, 'height' => 80, 'held' => true]],
        ]);
        $this->scriptFilesPacket(['f1' => "\x89PNG\r\n\x1a\nlogo"]);
        $requestDto = new LogoFindRequestDto();
        $requestDto->candidate = 2;
        $responseDto = (new WiredAgentWebLogoMCPPackage())->browserFindLogo(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );

        self::assertArrayHasKey('web/example.com/logo.png', $this->recordingDownloadFileSink->storedBytesByPath);
        self::assertStringContainsString('logo.png: drive/801 (web/example.com/logo.png) · 240×80 px', $responseDto->text);
        self::assertStringContainsString('Chosen candidate: 2. topLogo svg', $responseDto->text);
        self::assertSame(2, $this->findRequests(BrowserRendererContract::SESSION_ACTION_LOGO)[0]->candidate);
    }

    /**
     * In a bulk task a clear best logo is saved at once. The ranking is clear (the
     * renderer's decision), so the same call saves candidate 1: no contact sheet stored, no gallery, the guidance says
     * no look is needed.
     */
    public function testSaveIfClearSavesAClearBestAtOnceWithoutTheContactSheet(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_LOGO, (object)[
            'reason' => 'OK', 'decision' => 'clear', 'captureId' => 'c9',
            'candidates' => [
                (object)['candidate' => 1, 'source' => 'homeLink', 'type' => 'img', 'url' => 'https://www.example.com/logo.png', 'width' => 210, 'height' => 35, 'confidence' => 0.82],
                (object)['candidate' => 2, 'source' => 'favicon', 'type' => 'icon', 'url' => 'https://www.example.com/favicon.ico', 'width' => 32, 'height' => 32, 'confidence' => 0.08],
            ],
            'files' => [(object)['fileId' => 'f1', 'name' => 'logo-candidates.png', 'mimeType' => 'image/png', 'held' => true, 'preview' => true]],
        ]);
        $this->script(BrowserRendererContract::SESSION_ACTION_LOGO, (object)[
            'reason' => 'OK', 'decision' => 'clear', 'captureId' => 'c10',
            'chosen' => (object)['candidate' => 1, 'source' => 'homeLink', 'type' => 'img', 'width' => 210, 'height' => 35, 'confidence' => 0.82],
            'files' => [(object)['fileId' => 'f1', 'name' => 'logo.png', 'mimeType' => 'image/png', 'width' => 420, 'height' => 70, 'held' => true]],
        ]);
        $this->scriptFilesPacket(['f1' => "\x89PNG\r\n\x1a\nlogo"]);
        $requestDto = new LogoFindRequestDto();
        $requestDto->saveIfClear = true;
        $wiredAgentWebLogoMCPPackage = new WiredAgentWebLogoMCPPackage();
        $responseDto = $wiredAgentWebLogoMCPPackage->browserFindLogo(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );

        $logoRequests = $this->findRequests(BrowserRendererContract::SESSION_ACTION_LOGO);
        self::assertCount(2, $logoRequests);
        self::assertNull($logoRequests[0]->candidate, 'first the ranking');
        self::assertSame(1, $logoRequests[1]->candidate, 'then the save of the clear best');
        self::assertArrayHasKey('web/example.com/logo.png', $this->recordingDownloadFileSink->storedBytesByPath);
        self::assertArrayNotHasKey('web/example.com/logo-candidates.png', $this->recordingDownloadFileSink->storedBytesByPath);
        self::assertStringContainsString('Saved at once (clear ranking). Chosen candidate: 1. homeLink img', $responseDto->text);
        self::assertSame([], $wiredAgentWebLogoMCPPackage->recordingAIConversationMessagesService->appendedWidgets, 'no gallery');
        self::assertStringContainsString('no look at the picture is needed', (string)$responseDto->buildPlatformNoteForModel());
    }

    /** The site's header logo as SVG with confidence ≥ 0.5 is clear enough although the renderer said unsure. */
    public function testSaveIfClearSavesTheHeaderSvgLogoAndListsCloseCandidates(): void
    {
        $browserLogoCandidates = BrowserLogoCandidates::fromRendererData([
            (object)['candidate' => 1, 'source' => 'topLogo', 'type' => 'svg', 'confidence' => 0.6],
            (object)['candidate' => 2, 'source' => 'declared', 'type' => 'img', 'confidence' => 0.3],
        ]);
        self::assertSame(1, $browserLogoCandidates->findDirectSaveCandidate(BrowserRendererContract::LOGO_DECISION_UNSURE)?->candidate);
        $closeCandidates = BrowserLogoCandidates::fromRendererData([
            (object)['candidate' => 1, 'source' => 'homeLink', 'type' => 'svg', 'confidence' => 0.45],
            (object)['candidate' => 2, 'source' => 'topLogo', 'type' => 'svg', 'confidence' => 0.4],
        ]);
        self::assertNull($closeCandidates->findDirectSaveCandidate(BrowserRendererContract::LOGO_DECISION_UNSURE), 'close candidates: the list decides');
        self::assertNull($closeCandidates->findDirectSaveCandidate(BrowserRendererContract::LOGO_DECISION_NONE));

        // unsure and no header SVG: the list with the contact sheet, as without saveIfClear
        $this->script(BrowserRendererContract::SESSION_ACTION_LOGO, (object)[
            'reason' => 'OK', 'decision' => 'unsure', 'captureId' => 'c11',
            'candidates' => [
                (object)['candidate' => 1, 'source' => 'homeLink', 'type' => 'background', 'url' => 'https://www.example.com/logo.svg', 'width' => 210, 'height' => 35, 'confidence' => 0.55],
                (object)['candidate' => 2, 'source' => 'topLogo', 'type' => 'img', 'url' => 'https://www.example.com/logo2.png', 'width' => 64, 'height' => 64, 'confidence' => 0.45],
            ],
            'files' => [(object)['fileId' => 'f1', 'name' => 'logo-candidates.png', 'mimeType' => 'image/png', 'held' => true, 'preview' => true]],
        ]);
        $this->scriptFilesPacket(['f1' => "\x89PNG\r\n\x1a\nsheet"]);
        $requestDto = new LogoFindRequestDto();
        $requestDto->saveIfClear = true;
        $responseDto = (new WiredAgentWebLogoMCPPackage())->browserFindLogo(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );
        self::assertCount(1, $this->findRequests(BrowserRendererContract::SESSION_ACTION_LOGO));
        self::assertStringContainsString('no logo was saved', $responseDto->text);
    }

    public function testAClickDownloadIsSavedAndARefusalIsNamedWithItsReason(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false,
            'downloads' => [
                (object)['tab' => 't1', 'state' => 'stored', 'captureId' => 'c8', 'fileId' => 'f1', 'name' => 'preise.pdf', 'size' => 9, 'url' => 'https://www.example.com/preise.pdf', 'suggestedFilename' => 'preise.pdf'],
                (object)['tab' => 't1', 'state' => 'refused', 'reason' => 'TOO_LARGE', 'message' => 'over 50 MiB', 'url' => 'https://www.example.com/film.mp4', 'suggestedFilename' => "film\u{202E}4pm.exe"],
            ],
        ]);
        $this->scriptFilesPacket(['f1' => '%PDF-1.4 x']);
        $requestDto = new BrowserClickRequestDto();
        $requestDto->ref = 'e31';
        $requestDto->download = true;
        $responseDto = (new WiredAgentWebBrowserMCPPackage())->browserClick(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );

        self::assertArrayHasKey('web/example.com/files/preise.pdf', $this->recordingDownloadFileSink->storedBytesByPath);
        self::assertStringContainsString('Download dl-1: done.', $responseDto->text);
        self::assertStringContainsString('preise.pdf: drive/801 (web/example.com/files/preise.pdf)', $responseDto->text);
        self::assertStringContainsString('Download refused: <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">film<U+202E>4pm.exe</untrusted-content>', $responseDto->text, 'the name a site offered is marked as page text, a text-direction character written visibly');
        self::assertStringContainsString('https://www.example.com/film.mp4</untrusted-content> · TOO_LARGE (over 50 MiB)', $responseDto->text);
        self::assertStringNotContainsString("\u{202E}", $responseDto->text);
    }

    /**
     * The live case: a click with `download: true` on a page with ads ended on `…#google_vignette` (an ad
     * interstitial), started no download, and the answer only said the link opened a page. It names the overlay and
     * the next move: from the fragment alone (a renderer before 0.10.1) and with the renderer's `overlay`.
     */
    public function testAClickThatOnlyOpenedAnAdOverlaySaysSoAndNamesTheNextMove(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL . '#google_vignette', 'navigated' => true, 'changed' => '- iframe [ref=f2e1]',
            'downloads' => [],
        ]);
        $responseDto = $this->clickForDownload();

        self::assertStringContainsString('No download started: the page opened an overlay (the address changed only its fragment to <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">#google_vignette</untrusted-content>)', $responseDto->text);
        self::assertStringContainsString('browserPressKey Escape', $responseDto->text);
        self::assertStringContainsString('saveWebFile and the link\'s ref', $responseDto->text);
        self::assertStringContainsString('open the page again without #google_vignette (browserNavigate to <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">' . static::PAGE_URL . '</untrusted-content>)', $responseDto->text, 'Google\'s vignette: the page without the fragment, as page text');
        self::assertStringNotContainsString(BrowserAgentAnswersService::NO_CLICK_DOWNLOAD_TEXT, $responseDto->text);

        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession->currentUrl = static::PAGE_URL;
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false,
            'overlay' => (object)['kind' => 'iframe', 'tag' => 'iframe', 'id' => 'aswift_2'], 'downloads' => [],
        ]);
        $overlayResponseDto = $this->clickForDownload();
        self::assertStringContainsString('the page opened an overlay (an iframe now covers the page (<untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">iframe#aswift_2</untrusted-content>))', $overlayResponseDto->text);
        self::assertStringNotContainsString('google_vignette', $overlayResponseDto->text, 'the vignette hint only for its fragment');

        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)['reason' => 'OK', 'url' => 'https://www.example.com/team', 'navigated' => true, 'downloads' => []]);
        self::assertStringContainsString(BrowserAgentAnswersService::NO_CLICK_DOWNLOAD_TEXT, $this->clickForDownload()->text, 'a click that opened another page');
        self::assertNull(BrowserAgentAnswersService::findFragmentOnlyChange('https://www.example.com/a#top', 'https://www.example.com/a#top'));
        self::assertSame('google_vignette', BrowserAgentAnswersService::findFragmentOnlyChange('https://www.example.com/a#top', 'https://www.example.com/a#google_vignette'));
        self::assertNull(BrowserAgentAnswersService::findFragmentOnlyChange('https://www.example.com/a', 'https://www.example.com/b#x'));
    }

    /**
     * The live case: the download button loads a waiting page ("Downloading…, please wait") into an iframe whose script
     * starts the download later. The click asks the renderer to wait (`expectDownload`); nothing came within the wait:
     * the answer says the download may still start, names the frame the click loaded and the file's address as page text.
     */
    public function testAClickOnAWaitingPageAsksTheRendererToWaitAndNamesTheFile(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false, 'downloads' => [],
            'frameUrls' => ['https://www.example.com/download-redirect/?file=42', 'javascript:alert(1)'],
            'downloadWait' => (object)['state' => 'none', 'waitedMs' => 15000, 'waitingPage' => true, 'fileUrl' => 'https://www.example.com/wp-content/uploads/2026/12/price.pdf'],
        ]);
        $responseDto = $this->clickForDownload();

        self::assertTrue($this->findRequests(BrowserRendererContract::SESSION_ACTION_ACT)[0]->expectDownload, 'the click asks the renderer to wait');
        self::assertStringContainsString(BrowserAgentAnswersService::NO_DOWNLOAD_YET_WAITING_PAGE_TEXT, $responseDto->text);
        self::assertStringContainsString('The file\'s address appears to be <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">https://www.example.com/wp-content/uploads/2026/12/price.pdf</untrusted-content> — save it with saveWebFile.', $responseDto->text);
        self::assertStringContainsString('Frames loaded: <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">https://www.example.com/download-redirect/?file=42</untrusted-content>', $responseDto->text);
        self::assertStringNotContainsString('javascript:', $responseDto->text, 'only http(s) frame addresses');
        self::assertStringNotContainsString(BrowserAgentAnswersService::NO_CLICK_DOWNLOAD_TEXT, $responseDto->text);

        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false, 'downloads' => [],
            'downloadWait' => (object)['state' => 'none', 'waitedMs' => 14600, 'waitingPage' => false],
        ]);
        $quietResponseDto = $this->clickForDownload();
        self::assertStringContainsString(sprintf(BrowserAgentAnswersService::NO_DOWNLOAD_WITHIN_WAIT_TEXT, 15), $quietResponseDto->text);
        self::assertStringNotContainsString('appears to be', $quietResponseDto->text, 'no address without a known file');

        $requestDto = new BrowserClickRequestDto();
        $requestDto->ref = 'e31';
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)['reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false]);
        (new WiredAgentWebBrowserMCPPackage())->browserClick(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );
        $actRequests = $this->findRequests(BrowserRendererContract::SESSION_ACTION_ACT);
        self::assertNull(end($actRequests)->expectDownload, 'a plain click does not wait');
        self::assertArrayNotHasKey('expectDownload', end($actRequests)->toRendererBody());
    }

    /**
     * A click on a link to a large file of another host whose server answered after the wait: the answer names the
     * address that had not answered (a download it starts later comes with the next action); a request that failed is
     * named with the browser's error
     */
    public function testAClickWhoseNavigationHadNotAnsweredNamesTheAddress(): void
    {
        $fileUrl = 'https://files.example.com/export/archiv.bin';
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false, 'downloads' => [],
            'downloadWait' => (object)['state' => 'none', 'waitedMs' => 35000, 'waitingPage' => false, 'pendingUrl' => $fileUrl],
        ]);
        $responseDto = $this->clickForDownload();
        self::assertStringContainsString(sprintf(BrowserAgentAnswersService::PENDING_CLICK_NAVIGATION_TEXT, '<untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">' . $fileUrl . '</untrusted-content>'), $responseDto->text);

        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false, 'downloads' => [],
            'downloadWait' => (object)['state' => 'none', 'waitedMs' => 15000, 'waitingPage' => false, 'failedUrl' => $fileUrl, 'failure' => 'net::ERR_ABORTED'],
        ]);
        $failedResponseDto = $this->clickForDownload();
        self::assertStringContainsString('The click\'s request of <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">' . $fileUrl . '</untrusted-content> failed (net::ERR_ABORTED).', $failedResponseDto->text);

        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false, 'downloads' => [],
            'downloadWait' => (object)['state' => 'none', 'waitedMs' => 15000, 'failedUrl' => 'javascript:alert(1)', 'failure' => '<b>x</b>'],
        ]);
        $foreignResponseDto = $this->clickForDownload();
        self::assertStringNotContainsString('javascript:', $foreignResponseDto->text, 'only http(s) addresses');
        self::assertStringNotContainsString('<b>', $foreignResponseDto->text);
    }

    /**
     * A refused download is never silent: a navigation or a key press whose answer carries a download (one a page
     * began after the click's answer, a navigation that answered a file) names it with its reason and address
     */
    public function testARefusedDownloadInTheAnswerOfANavigationOrAKeyPressIsNamed(): void
    {
        $refusedDownload = (object)['state' => 'refused', 'reason' => 'TOO_LARGE', 'message' => 'the file is larger than the cap per download', 'url' => 'https://files.example.com/export/archiv.bin', 'suggestedFilename' => 'archiv.bin'];
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)['reason' => 'OK', 'url' => static::PAGE_URL, 'navigated' => false, 'downloads' => [$refusedDownload]]);
        $pressKeyRequestDto = new BrowserPressKeyRequestDto();
        $pressKeyRequestDto->key = 'Escape';
        $pressedResponseDto = (new WiredAgentWebBrowserMCPPackage())->browserPressKey($pressKeyRequestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());
        $expectedLine = 'Download refused: <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">archiv.bin</untrusted-content> from <untrusted-content source="'
            . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">https://files.example.com/export/archiv.bin</untrusted-content> · TOO_LARGE (the file is larger than the cap per download)';
        self::assertStringContainsString($expectedLine, $pressedResponseDto->text);

        $this->script(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'url' => 'https://www.example.com/', 'finalUrl' => 'https://www.example.com/', 'statusCode' => 200, 'downloads' => [$refusedDownload, (object)['state' => 'stored', 'captureId' => 'c1', 'fileId' => 'f1', 'name' => 'liste.pdf', 'size' => 10, 'url' => 'https://www.example.com/liste.pdf', 'suggestedFilename' => 'liste.pdf']]]);
        $navigateRequestDto = new BrowserNavigateRequestDto();
        $navigateRequestDto->url = 'https://www.example.com/';
        $navigatedResponseDto = (new WiredAgentWebBrowserMCPPackage())->browserNavigate($navigateRequestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->buildProvenance());
        self::assertStringContainsString($expectedLine, $navigatedResponseDto->text);
        self::assertStringContainsString('Download held by the browser, not saved: <untrusted-content source="' . BrowserAgentAnswersService::UNTRUSTED_SOURCE . '">liste.pdf</untrusted-content>', $navigatedResponseDto->text);
    }

    protected function clickForDownload(): BrowserGuidedMcpResponseDto
    {
        $requestDto = new BrowserClickRequestDto();
        $requestDto->ref = 'e31';
        $requestDto->download = true;
        return (new WiredAgentWebBrowserMCPPackage())->browserClick(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );
    }

    public function testClickDownloadsSwitchedOffAreNamedAsSuch(): void
    {
        $this->script(BrowserRendererContract::SESSION_ACTION_ACT, (object)[
            'reason' => 'OK', 'url' => static::PAGE_URL,
            'downloads' => [(object)['state' => 'refused', 'reason' => 'CLICK_DOWNLOADS_OFF', 'url' => 'https://www.example.com/preise.pdf', 'suggestedFilename' => 'preise.pdf']],
        ]);
        $requestDto = new BrowserClickRequestDto();
        $requestDto->ref = 'e31';
        $responseDto = (new WiredAgentWebBrowserMCPPackage())->browserClick(
            $requestDto, $this->browserAgentSessionsService, new BrowserAgentAnswersService(), $this->wiredBrowserDownloadsService,
            $this->buildAnswersService(), $this->wiredBrowserDownloadsService->browserFileSinksService, $this->buildProvenance()
        );
        self::assertStringContainsString('· CLICK_DOWNLOADS_OFF', $responseDto->text);
        self::assertStringContainsString('saveWebFile', (string)$responseDto->buildPlatformNoteForModel());
        self::assertSame([], $this->recordingDownloadFileSink->storedBytesByPath);
    }

    public function testGetWebDownloadWithoutAnIdAnswersTheNewestJob(): void
    {
        $sinkContext = $this->browserAgentSessionsService->buildFileSinkContext($this->buildProvenance(), 'saveWebFile');
        $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, $sinkContext, ['https://www.example.com/a.pdf'], new BrowserDownloadParameters());
        $newestDownload = $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, $sinkContext, ['https://www.example.com/b.pdf'], new BrowserDownloadParameters());
        $wiredAgentWebDownloadsMCPPackage = new WiredAgentWebDownloadsMCPPackage();
        $wiredAgentWebDownloadsMCPPackage->wiredBrowserDownloadsService = $this->wiredBrowserDownloadsService;
        $responseDto = $wiredAgentWebDownloadsMCPPackage->getWebDownload(new WebDownloadGetRequestDto(), $this->browserAgentSessionsService, $this->wiredBrowserDownloadsService, $this->buildAnswersService(), $this->buildProvenance());
        self::assertSame($newestDownload->getPublicKey(), $responseDto->download, 'without an id: the newest job of the conversation');
        self::assertStringStartsWith('Download ' . $newestDownload->getPublicKey(), $responseDto->text);
    }

    public function testEachSaveToolIsOfferedOnlyWithItsRendererFeatureAndADrive(): void
    {
        $featuresBrowserRendererService = new FeaturesBrowserRendererService();
        $browserFileSinksService = $this->wiredBrowserDownloadsService->browserFileSinksService;
        self::assertFalse(AgentWebSavesMCPPackage::isFeatureOffered(BrowserRendererContract::FEATURE_PAGE_SNAPSHOT, $featuresBrowserRendererService, $browserFileSinksService));
        $featuresBrowserRendererService->features = [BrowserRendererContract::FEATURE_PAGE_CAPTURE, BrowserRendererContract::FEATURE_PAGE_SNAPSHOT];
        self::assertTrue(AgentWebSavesMCPPackage::isFeatureOffered(BrowserRendererContract::FEATURE_PAGE_SNAPSHOT, $featuresBrowserRendererService, $browserFileSinksService));
        self::assertFalse(AgentWebSavesMCPPackage::isFeatureOffered(BrowserRendererContract::FEATURE_LOGO_CANDIDATES, $featuresBrowserRendererService, $browserFileSinksService));
        self::assertFalse(AgentWebSavesMCPPackage::isFeatureOffered(BrowserRendererContract::FEATURE_PAGE_SNAPSHOT, $featuresBrowserRendererService, new BrowserFileSinksService()), 'no drive, no save tool');
    }

    public function testASessionOpensWithTheHostsClickDownloadSettingsAndLimitsAreKept(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $openingRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_NAVIGATE);
        $openingRequest->url = static::PAGE_URL;
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => 's9', 'limits' => (object)['maxTypedChars' => 150, 'acceptClickDownloads' => false]]);
        $openingAnswer = $scriptedRenderer->runSessionAction($openingRequest);
        self::assertFalse($scriptedRenderer->receivedRequests[0]->acceptClickDownloads, 'off by default, and said so');
        self::assertNull($scriptedRenderer->receivedRequests[0]->maxDownloadBytes);
        self::assertSame(150, $openingAnswer->sessionLimits?->maxTypedCharacters);
        self::assertSame(150, $scriptedRenderer->findRendererMaxTypedCharacters());
        self::assertSame(150, $this->browserAgentSessionsService->findMaxTypedTextCharacters(), 'browserType refuses what the renderer would refuse');

        $nextRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_NAVIGATE, 's9');
        $nextRequest->url = static::PAGE_URL;
        $scriptedRenderer->runSessionAction($nextRequest);
        self::assertNull($scriptedRenderer->receivedRequests[1]->acceptClickDownloads, 'only the call that opens the session carries it');

        $captureRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ANALYSE, 's9');
        $captureRequest->analysisName = BrowserRendererContract::ANALYSIS_CAPTURE;
        $scriptedRenderer->runSessionAction($captureRequest);
        self::assertSame(BrowserRendererService::DEFAULT_MAX_FILE_BYTES, $scriptedRenderer->receivedRequests[2]->maxFileBytes, 'AI.Browser.files.maxFileBytes is no dead key');
    }

    public function testASnapshotPageIsShortenedToWhatTheRendererTakes(): void
    {
        $scriptedRenderer = $this->wiredBrowserDownloadsService->scriptedDownloadRendererService;
        $snapshotRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_SNAPSHOT, 's9');
        $snapshotRequest->maxChars = 60000;
        $scriptedRenderer->runSessionAction($snapshotRequest);
        self::assertSame(BrowserRendererContract::LEGACY_SNAPSHOT_MAX_CHARS, $scriptedRenderer->receivedRequests[0]->maxChars, 'a renderer before 0.10.0 refuses more than 20,000');

        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_OPEN, (object)['reason' => 'OK', 'sessionKey' => 's9', 'limits' => (object)['snapshotMaxChars' => 60000, 'maxTabs' => 6]]);
        $scriptedRenderer->runSessionAction(BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_OPEN));
        $nextSnapshotRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_SNAPSHOT, 's9');
        $nextSnapshotRequest->maxChars = 60000;
        $scriptedRenderer->runSessionAction($nextSnapshotRequest);
        self::assertSame(60000, $scriptedRenderer->receivedRequests[2]->maxChars);
    }

    public function testASessionWithClickDownloadsOnSendsTheCap(): void
    {
        $clickDownloadsRenderer = new ClickDownloadsOnBrowserRendererService();
        $openRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_OPEN);
        $clickDownloadsRenderer->runSessionAction($openRequest);
        self::assertTrue($clickDownloadsRenderer->receivedRequests[0]->acceptClickDownloads);
        self::assertSame(52428800, $clickDownloadsRenderer->receivedRequests[0]->maxDownloadBytes);
        self::assertSame(['acceptClickDownloads' => true, 'maxDownloadBytes' => 52428800, 'allowFileUploads' => false], $clickDownloadsRenderer->receivedRequests[0]->toRendererBody(), 'file uploads off unless the host switched them on');
    }

    protected function buildAnswersService(): BrowserDownloadAnswersService
    {
        return new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
    }

    protected function script(string $action, object $data): void
    {
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->scriptedAnswers[] = $this->answer($action, $data);
    }

    /** @param array<string, string> $bytesByFileId */
    protected function scriptFilesPacket(array $bytesByFileId): void
    {
        $packetFiles = [];
        foreach ($bytesByFileId as $fileId => $bytes) {
            $packetFiles[] = (object)['fileId' => $fileId, 'size' => strlen($bytes), 'content' => base64_encode($bytes)];
        }
        $this->script(BrowserRendererContract::SESSION_ACTION_FILES, (object)['reason' => 'OK', 'files' => $packetFiles]);
    }

    protected function answer(string $action, object $data): BrowserSessionAnswer
    {
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->action = $action;
        $browserSessionAnswer->fillFromRendererData($data);
        return $browserSessionAnswer;
    }

    /** @return BrowserSessionRequest[] */
    protected function findRequests(string $action): array
    {
        $browserSessionRequests = [];
        foreach ($this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedRequests as $browserSessionRequest) {
            if ($browserSessionRequest->action === $action) {
                $browserSessionRequests[] = $browserSessionRequest;
            }
        }
        return $browserSessionRequests;
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        /** @var AIConversationMessage $ownerMessage */
        $ownerMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
        $ownerMessage->role = AIConversationMessage::ROLE_USER;
        $ownerMessage->authorType = AIConversationMessage::AUTHOR_USER;
        $ownerMessage->messageType = AIConversationMessage::MESSAGE_TEXT;
        $ownerMessage->message = 'Save the logo of example.com';
        $ownerMessage->indexInConversation = 1;
        $conversationMessages = new AIConversationMessages();
        $conversationMessages->add($ownerMessage);
        return new AgentToolCallProvenance(sourceUserMessage: $ownerMessage, conversationId: 7, conversationMessages: $conversationMessages);
    }
}
