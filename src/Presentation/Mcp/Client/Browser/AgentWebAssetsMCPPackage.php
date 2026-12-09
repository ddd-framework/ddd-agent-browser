<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\BrowserAccountRights;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAsset;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssets;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadOutcomesService;
use DDD\Domain\AI\Entities\MCPPackages\MCPRequiresAccountRights;
use DDD\Domain\AI\Entities\MCPPackages\MCPTool;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolEffect;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolExecutionTimeout;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolRefreshesState;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolReturnsUntrustedContent;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolSummary;
use DDD\Domain\AI\Entities\MCPPackages\ToolResultUntrustedSegments;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserGuidedMcpResponseDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\PageAssetsListRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\PageAssetsSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadMcpResponseDto;

/**
 * Single assets of the browser session's page: `browserListAssets` lists them one by one with ids (`a3`), region,
 * size, type and address; `browserSaveAssets` saves the ones seen (by id, or one element by ref) as the served file,
 * a self-contained SVG or the element as painted (PNG). The bytes come from the page's network buffer or are made by
 * the renderer: no new address is fetched. Offered with the renderer's `assetList` and a file sink.
 */
#[MCPRequiresAccountRights(BrowserAccountRights::USE_BROWSER)]
class AgentWebAssetsMCPPackage extends AgentWebSavesMCPPackage
{
    public static ?string $name = 'agent.web.downloads.assets';

    public static ?string $description = 'Single assets of the browser session\'s page: browserListAssets (pictures, backgrounds, SVGs, icons, stylesheets, fonts, media, documents, data with ids) and browserSaveAssets (by id or ref as source, svg or png).';

    /** @var string[] The forms an asset is saved in */
    public const array FORMS = BrowserRendererContract::SAVE_ASSET_FORMS;

    /** @var int Asset ids one save takes */
    public const int MAX_IDS_PER_SAVE = 20;

    /** @var string The guidance beside a list: the route from seeing to saving */
    public const string LIST_GUIDANCE = 'Route: see it (viewImages on a saved picture, or a screenshot), list it (browserListAssets), save that one (browserSaveAssets with its id). A picture in a text snapshot carries its id already ([asset=a3]). An asset that is not buffered is saved by its address with saveWebFile.';

    public static function isAvailable(): bool
    {
        return static::isOfferedWithSessionFeature(BrowserRendererContract::FEATURE_ASSET_LIST);
    }

    /**
     * The assets of the page open in the browser session, one line each: id (`a3`, valid until the next navigation),
     * kind, region (header, nav, footer, main, …), size in pixels, type, bytes, alt text, the element's ref and the
     * address. Kinds: image, background (CSS, also pseudo-elements), svg (inline), icon, stylesheet, font, media,
     * document (linked PDF and office files), data (fetch/XHR). Paged: `cursor` from the previous answer.
     *
     * @example {}
     * @example {"kinds": ["image", "background", "svg"]}
     * @example {"kinds": ["document"], "cursor": 50}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolReturnsUntrustedContent('addresses and alt texts of a third-party web page')]
    #[MCPToolRefreshesState('the list reads the page as it is now')]
    #[MCPToolExecutionTimeout(80, 'one renderer analysis (≤ 60 s); PHP waits up to 65 s')]
    #[MCPToolSummary('List the assets of the browser session\'s page with ids (a3): pictures, backgrounds, SVGs, icons, stylesheets, fonts, media, documents, data; paged.')]
    public function browserListAssets(
        PageAssetsListRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        AgentToolCallProvenance $callProvenance
    ): BrowserGuidedMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $kinds = [];
        foreach ($requestDto->kinds as $kind) {
            $kind = strtolower(trim((string)$kind));
            if ($kind === '') {
                continue;
            }
            if (!in_array($kind, BrowserRendererContract::ASSET_KINDS, true)) {
                throw new BadRequestException('`kinds` takes ' . implode(', ', BrowserRendererContract::ASSET_KINDS) . '; "' . mb_substr($kind, 0, 40) . '" is none.');
            }
            $kinds[$kind] = $kind;
        }
        if ($requestDto->limit !== null && ($requestDto->limit < 1 || $requestDto->limit > 200)) {
            throw new BadRequestException('`limit` is 1 to 200 (default 50).');
        }
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ASSETS, $browserSession->sessionKey);
        $browserSessionRequest->kinds = $kinds !== [] ? array_values($kinds) : null;
        $browserSessionRequest->cursor = $requestDto->cursor !== null ? (string)max(0, $requestDto->cursor) : null;
        $browserSessionRequest->limit = $requestDto->limit;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        $browserPageAssets = $browserSessionAnswer->pageAssets ?? new BrowserPageAssets();
        $browserGuidedMcpResponseDto = BrowserGuidedMcpResponseDto::withText(static::buildAssetListText($browserPageAssets, $browserSession->currentUrl));
        $browserGuidedMcpResponseDto->addGuidanceLine(static::LIST_GUIDANCE);
        $callProvenance->reportOutcome(BrowserDownloadOutcomesService::buildOutcomeOfAssetList($browserSession->currentUrl, $browserPageAssets->count(), $browserPageAssets->total));
        return $browserGuidedMcpResponseDto;
    }

    /**
     * Save assets of the page open in the browser session into the own drive: by `ids` from browserListAssets or a
     * text snapshot (`a3`, at most 20), or one element by `ref` (a link around a logo stands for its picture). `form`:
     * `source` (the served file; for a picture the largest srcset candidate the page loaded), `svg` (a self-contained
     * vector), `png` (the element as painted, transparent around it). Default folder <web root>/<domain>/assets. Each
     * refused asset is named with its reason (NOT_BUFFERED: save it by its address with saveWebFile).
     *
     * @example {"ids": ["a3", "a7"]}
     * @example {"ref": "e14", "form": "png"}
     * @example {"ids": ["a2"], "form": "svg", "folder": "research/brand"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('files of a third-party web page')]
    #[MCPToolRefreshesState('a save reads the page as it is now')]
    #[MCPToolExecutionTimeout(150, 'one renderer save (≤ 60 s) plus the detach window of the job; the rest runs in the worker')]
    #[MCPToolSummary('Save assets of the browser session\'s page into the own drive by ids (a3) or one ref, as source file, svg or png; names each refusal.')]
    public function browserSaveAssets(
        PageAssetsSaveRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        BrowserDownloadsService $browserDownloadsService,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        BrowserFileSinksService $browserFileSinksService,
        AgentToolCallProvenance $callProvenance
    ): WebDownloadMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $assetIds = [];
        foreach ($requestDto->ids as $assetId) {
            $assetId = trim((string)$assetId);
            if ($assetId === '') {
                continue;
            }
            if (preg_match(BrowserRendererContract::ASSET_ID_PATTERN, $assetId) !== 1) {
                throw new BadRequestException('`' . mb_substr($assetId, 0, 40) . '` is no asset id: ids look like `a3` and come from browserListAssets or a text snapshot ([asset=a3]).');
            }
            $assetIds[$assetId] = $assetId;
        }
        $ref = $requestDto->ref !== null && trim($requestDto->ref) !== '' ? trim($requestDto->ref) : null;
        if (($assetIds === []) === ($ref === null)) {
            throw new BadRequestException('browserSaveAssets takes `ids` (from browserListAssets) or one `ref`, not both and not neither.');
        }
        if (count($assetIds) > static::MAX_IDS_PER_SAVE) {
            throw new BadRequestException('At most ' . static::MAX_IDS_PER_SAVE . ' ids per call: save the rest in a second call.');
        }
        if ($ref !== null) {
            AgentWebBrowserMCPPackage::throwUnlessValidRef($ref, __FUNCTION__, true);
        }
        $form = $this->readChoice($requestDto->form, static::FORMS, 'source', 'form');
        $folderPath = $this->readFolder($requestDto->folder);
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_SAVE_ASSETS, $browserSession->sessionKey);
        $browserSessionRequest->ids = $assetIds !== [] ? array_values($assetIds) : null;
        $browserSessionRequest->ref = $ref;
        $browserSessionRequest->form = $form;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        $browserCapture = $browserSessionAnswer->capture;
        if ($browserCapture === null) {
            throw new BadRequestException('The browser renderer answered no saved files (an image older than the asset routes): tell the operator; saveWebPage or saveWebFile save the page\'s files instead.');
        }
        $browserDownload = $this->saveHeldFiles(
            BrowserDownload::KIND_ASSETS,
            $browserSession,
            $browserCapture,
            $folderPath ?? $browserFileSinksService->buildWebFolder($browserCapture->page?->url ?? $browserSession->currentUrl) . '/assets',
            $browserAgentSessionsService,
            $browserDownloadsService,
            $callProvenance,
            __FUNCTION__,
            $browserDownloadsService
        );
        $agentBackgroundJob = $this->detachIntoBackgroundJob($browserDownload, $callProvenance);
        return $this->buildDownloadResponse($browserDownload, $browserDownloadAnswersService->buildHeldFilesAnswer($browserDownload, $agentBackgroundJob), $browserDownloadAnswersService, null, $agentBackgroundJob, $callProvenance, __FUNCTION__, $browserDownloadsService);
    }

    /** The list as the answer shows it: totals per kind, one line per asset, the cursor of the next page */
    public static function buildAssetListText(BrowserPageAssets $browserPageAssets, ?string $pageUrl): string
    {
        $countTexts = [];
        foreach ($browserPageAssets->countsByKind as $kind => $count) {
            if ($count > 0) {
                $countTexts[] = $kind . ' ' . $count;
            }
        }
        $lines = ['Assets of ' . ($pageUrl ?? 'the page') . ': ' . $browserPageAssets->count() . ' shown of ' . ($browserPageAssets->total ?? $browserPageAssets->count())
            . ($countTexts !== [] ? ' (' . implode(', ', $countTexts) . ')' : '') . '. Third-party content.'];
        foreach ($browserPageAssets->getElements() as $browserPageAsset) {
            $lines[] = static::buildAssetLine($browserPageAsset);
        }
        if ($browserPageAssets->count() === 0) {
            $lines[] = 'No asset of these kinds.';
        }
        if ($browserPageAssets->nextCursor !== null) {
            $lines[] = 'More: browserListAssets with cursor ' . $browserPageAssets->nextCursor . '.';
        }
        return implode("\n", $lines);
    }

    /** `- a3 image · main · 1600×800 px (shown 400×200) · image/png · 47 KB · alt: … · ref e14 · https://…` */
    public static function buildAssetLine(BrowserPageAsset $browserPageAsset): string
    {
        $parts = [(string)$browserPageAsset->id . ' ' . (string)$browserPageAsset->kind];
        if ($browserPageAsset->region !== null) {
            $parts[] = $browserPageAsset->region;
        }
        if ($browserPageAsset->naturalWidth !== null && $browserPageAsset->naturalHeight !== null) {
            $parts[] = $browserPageAsset->naturalWidth . '×' . $browserPageAsset->naturalHeight . ' px'
                . ($browserPageAsset->width !== null && $browserPageAsset->height !== null ? ' (shown ' . $browserPageAsset->width . '×' . $browserPageAsset->height . ')' : '');
        } elseif ($browserPageAsset->width !== null && $browserPageAsset->height !== null) {
            $parts[] = 'shown ' . $browserPageAsset->width . '×' . $browserPageAsset->height . ' px';
        }
        if ($browserPageAsset->mimeType !== null) {
            $parts[] = $browserPageAsset->mimeType;
        }
        if ($browserPageAsset->size !== null) {
            $parts[] = BrowserDownloadReportsService::formatBytes($browserPageAsset->size);
        }
        if ($browserPageAsset->alt !== null && $browserPageAsset->alt !== '') {
            $parts[] = 'alt: ' . ToolResultUntrustedSegments::wrapSingleLine(BrowserAgentAnswersService::UNTRUSTED_SOURCE, mb_substr($browserPageAsset->alt, 0, 120));
        }
        if ($browserPageAsset->ref !== null) {
            $parts[] = 'ref ' . $browserPageAsset->ref;
        }
        if (!$browserPageAsset->isBuffered) {
            $parts[] = 'not buffered';
        }
        if ($browserPageAsset->url !== null) {
            $parts[] = $browserPageAsset->url;
        }
        return '- ' . implode(' · ', $parts);
    }
}
