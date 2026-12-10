<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\BrowserAccountRights;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapture;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAsset;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssets;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssetsFilter;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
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

    /** @var string Addresses on the page's own origin as paths, long queries and paths cut (the default) */
    public const string URL_MODE_RELATIVE = 'relative';

    /** @var string Addresses unchanged */
    public const string URL_MODE_FULL = 'full';

    /** @var string No addresses: ids only (an asset that is not buffered keeps its address) */
    public const string URL_MODE_NONE = 'none';

    /** @var string[] The values of `urls` */
    public const array URL_MODES = [self::URL_MODE_RELATIVE, self::URL_MODE_FULL, self::URL_MODE_NONE];

    /** @var int Assets per answer without `match` / `regions` */
    public const int DEFAULT_LIMIT = 50;

    /** @var int Assets per answer with `match` or `regions` */
    public const int DEFAULT_FILTERED_LIMIT = 20;

    /** @var int Renderer pages (each the renderer's maximum) a filtered list reads at most */
    public const int MAX_FILTER_SCAN_PAGES = 5;

    /** @var int Seconds after which a filtered list reads no further renderer page */
    public const int FILTER_SCAN_SECONDS = 30;

    /** @var int Characters of an alt text in a line */
    public const int MAX_ALT_CHARACTERS = 60;

    /** @var int Characters of an address path in a relative line (cut in the middle, the file name stays) */
    public const int MAX_SHOWN_PATH_CHARACTERS = 90;

    /** @var int Characters of an address query in a relative line */
    public const int MAX_SHOWN_QUERY_CHARACTERS = 16;

    /** @var array<string, string> Short names of common types */
    public const array SHORT_TYPES = [
        'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/jpg' => 'jpg', 'image/svg+xml' => 'svg', 'image/webp' => 'webp',
        'image/gif' => 'gif', 'image/avif' => 'avif', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico',
        'text/css' => 'css', 'application/pdf' => 'pdf', 'application/json' => 'json', 'font/woff2' => 'woff2', 'font/woff' => 'woff',
    ];

    /** @var string The guidance beside a list: the route from seeing to saving */
    public const string LIST_GUIDANCE = 'Save by id (browserSaveAssets), never by a shown path. A picture in a text snapshot carries its id already ([asset=a3]). An asset that is not buffered is saved by its address with saveWebFile.';

    public static function isAvailable(): bool
    {
        return static::isOfferedWithSessionFeature(BrowserRendererContract::FEATURE_ASSET_LIST);
    }

    /**
     * The assets of the session's page, one line each: id (`a3`, valid until the next navigation), kind, region,
     * size, type, alt text, address. Kinds: image, background (CSS), svg (inline), icon, stylesheet, font, media,
     * document, data. For a logo: kinds image, svg, icon with `match` "logo" (no region: icons have none).
     * Paged: `cursor` from the previous answer, same filters.
     *
     * @example {"kinds": ["image", "svg", "icon"], "match": "logo"}
     * @example {"kinds": ["image", "svg"], "match": "logo|acme", "regions": ["header", "nav", "top"]}
     * @example {"kinds": ["image", "background", "svg"]}
     * @example {"kinds": ["document"], "urls": "full", "cursor": 50}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolReturnsUntrustedContent('addresses and alt texts of a third-party web page')]
    #[MCPToolRefreshesState('the list reads the page as it is now')]
    #[MCPToolExecutionTimeout(80, 'one renderer analysis (≤ 60 s); PHP waits up to 65 s; a filtered list stops reading after ' . self::FILTER_SCAN_SECONDS . ' s')]
    #[MCPToolSummary('List the assets of the browser session\'s page with ids (a3), filtered by kind, region and a match on address or alt text; relative addresses; paged.')]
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
        $browserPageAssetsFilter = BrowserPageAssetsFilter::fromArguments($requestDto->match, $requestDto->regions);
        $urlMode = $this->readChoice($requestDto->urls, static::URL_MODES, static::URL_MODE_RELATIVE, 'urls');
        if ($requestDto->limit !== null && ($requestDto->limit < 1 || $requestDto->limit > BrowserRendererContract::MAX_ASSET_PAGE_SIZE)) {
            throw new BadRequestException('`limit` is 1 to ' . BrowserRendererContract::MAX_ASSET_PAGE_SIZE . ' (default ' . static::DEFAULT_LIMIT . ', with `match` or `regions` ' . static::DEFAULT_FILTERED_LIMIT . ').');
        }
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $cursor = $requestDto->cursor !== null ? max(0, $requestDto->cursor) : 0;
        if ($browserPageAssetsFilter->isEmpty()) {
            $browserPageAssets = $this->readAssetPage($browserSession, $kinds, $cursor, $requestDto->limit, $browserAgentSessionsService, $browserAgentAnswersService);
        } else {
            $browserPageAssets = $this->readFilteredAssets($browserSession, $kinds, $browserPageAssetsFilter, $cursor, $requestDto->limit ?? static::DEFAULT_FILTERED_LIMIT, $browserAgentSessionsService, $browserAgentAnswersService);
        }
        $browserGuidedMcpResponseDto = BrowserGuidedMcpResponseDto::withText(static::buildAssetListText($browserPageAssets, $browserSession->currentUrl, $urlMode, $browserPageAssets->filterNote));
        $browserGuidedMcpResponseDto->addGuidanceLine(static::LIST_GUIDANCE);
        $callProvenance->reportOutcome(BrowserDownloadOutcomesService::buildOutcomeOfAssetList($browserSession->currentUrl, $browserPageAssets->count(), $browserPageAssets->total));
        return $browserGuidedMcpResponseDto;
    }

    /**
     * Save assets of the page open in the browser session into the own drive: by `ids` from browserListAssets or a
     * text snapshot (`a3`, at most 20), or one element by `ref` (a link around a logo stands for its picture). `form`:
     * `source` (the served file; for a picture the largest srcset candidate the page loaded), `svg` (a self-contained
     * vector), `png` (the element as painted, transparent around it). Default folder <web root>/<domain>/assets. Each
     * refused asset is named with its reason (NOT_BUFFERED: save it by its address with saveWebFile; MOVED: the page
     * swapped the picture and its listed file could not be fetched). Ids of browserListPictures (`a5#2`) save the file
     * listed in that place. `names`: file names parallel to `ids` (the record's name; the type adds the extension).
     *
     * @example {"ids": ["a3", "a7"]}
     * @example {"ids": ["a4", "a9#2"], "names": ["jane-doe", "chain-lock"]}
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
        $hasPlaceIds = false;
        foreach ($requestDto->ids as $assetId) {
            $assetId = trim((string)$assetId);
            if ($assetId === '') {
                continue;
            }
            if (preg_match(BrowserRendererContract::PICTURE_ID_PATTERN, $assetId) !== 1) {
                throw new BadRequestException('`' . mb_substr($assetId, 0, 40) . '` is no asset id: ids look like `a3` (or `a3#2` from browserListPictures) and come from browserListAssets, browserListPictures or a text snapshot ([asset=a3]).');
            }
            $hasPlaceIds = $hasPlaceIds || str_contains($assetId, '#');
            $assetIds[$assetId] = $assetId;
        }
        $fileNamesByAssetId = $this->readNamesOfIds($requestDto->names, array_values($assetIds));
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
        if ($hasPlaceIds && !$browserAgentSessionsService->hasRendererFeature(BrowserRendererContract::FEATURE_PICTURE_CONTEXT)) {
            throw new BadRequestException(AgentWebPicturesMCPPackage::RENDERER_TOO_OLD_TEXT);
        }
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
        if ($fileNamesByAssetId !== []) {
            static::applyFileNames($browserCapture, $fileNamesByAssetId, $browserFileSinksService);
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

    /**
     * `names` of a save: one per id, in the order of `ids` (empty = the renderer's names)
     *
     * @param array $names
     * @param string[] $assetIds
     * @return array<string, string> asset id → name without extension
     */
    protected function readNamesOfIds(array $names, array $assetIds): array
    {
        $names = array_values(array_filter(array_map('strval', $names), 'strlen'));
        if ($names === []) {
            return [];
        }
        if (count($names) !== count($assetIds)) {
            throw new BadRequestException('`names` is a list parallel to `ids`: ' . count($assetIds) . ' ids, ' . count($names) . ' names.');
        }
        return array_combine($assetIds, $names);
    }

    /**
     * Gives the held files of a save the names asked for: `<name>.<extension of the renderer's name>`; a second file
     * of the same name gets `-2`, `-3`.
     *
     * @param array<string, string> $fileNamesByAssetId
     */
    public static function applyFileNames(BrowserCapture $browserCapture, array $fileNamesByAssetId, BrowserFileSinksService $browserFileSinksService): void
    {
        $usedNames = [];
        foreach ($browserCapture->files?->getElements() ?? [] as $browserCaptureFile) {
            $askedName = $browserCaptureFile->assetId !== null ? ($fileNamesByAssetId[$browserCaptureFile->assetId] ?? null) : null;
            if ($askedName === null) {
                $usedNames[strtolower((string)$browserCaptureFile->name)] = true;
                continue;
            }
            $extension = strtolower((string)pathinfo((string)$browserCaptureFile->name, PATHINFO_EXTENSION));
            $baseName = $browserFileSinksService->sanitizeFileName((string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $askedName), (string)$browserCaptureFile->assetId);
            $fileName = $baseName . ($extension !== '' ? '.' . $extension : '');
            for ($suffix = 2; isset($usedNames[strtolower($fileName)]); $suffix++) {
                $fileName = $baseName . '-' . $suffix . ($extension !== '' ? '.' . $extension : '');
            }
            $usedNames[strtolower($fileName)] = true;
            $browserCaptureFile->name = $fileName;
        }
    }

    /**
     * One page of the renderer's list (kinds filtered by the renderer)
     *
     * @param string[] $kinds
     */
    protected function readAssetPage(
        BrowserSession $browserSession,
        array $kinds,
        int $cursor,
        ?int $limit,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService
    ): BrowserPageAssets {
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ASSETS, $browserSession->sessionKey);
        $browserSessionRequest->kinds = $kinds !== [] ? array_values($kinds) : null;
        $browserSessionRequest->cursor = (string)$cursor;
        $browserSessionRequest->limit = $limit;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, 'browserListAssets');
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        return $browserSessionAnswer->pageAssets ?? new BrowserPageAssets();
    }

    /**
     * The matches of `match` / `regions`: reads the renderer's list of the kinds page by page (at most
     * {@see MAX_FILTER_SCAN_PAGES} pages, {@see FILTER_SCAN_SECONDS} seconds), keeps the matches and pages over them.
     * Totals per kind stay those of the page. Returns the page with the filter note of the header (`BrowserPageAssets::$filterNote`).
     *
     * @param string[] $kinds
     */
    protected function readFilteredAssets(
        BrowserSession $browserSession,
        array $kinds,
        BrowserPageAssetsFilter $browserPageAssetsFilter,
        int $cursor,
        int $limit,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService
    ): BrowserPageAssets {
        $startedAt = microtime(true);
        $matchingAssets = [];
        $countsByKind = [];
        $readCount = 0;
        $listedCount = 0;
        $rendererCursor = 0;
        for ($pageNumber = 0; $pageNumber < static::MAX_FILTER_SCAN_PAGES; $pageNumber++) {
            $browserPageAssets = $this->readAssetPage($browserSession, $kinds, $rendererCursor, BrowserRendererContract::MAX_ASSET_PAGE_SIZE, $browserAgentSessionsService, $browserAgentAnswersService);
            $countsByKind = $countsByKind ?: $browserPageAssets->countsByKind;
            $listedCount = $browserPageAssets->total ?? $listedCount;
            foreach ($browserPageAssets->getElements() as $browserPageAsset) {
                $readCount++;
                if ($browserPageAssetsFilter->matches($browserPageAsset)) {
                    $matchingAssets[] = $browserPageAsset;
                }
            }
            if ($browserPageAssets->nextCursor === null || $browserPageAssets->nextCursor <= $rendererCursor) {
                break;
            }
            $rendererCursor = $browserPageAssets->nextCursor;
            if (microtime(true) - $startedAt > static::FILTER_SCAN_SECONDS) {
                break;
            }
        }
        $shownAssets = new BrowserPageAssets();
        $shownAssets->countsByKind = $countsByKind;
        $shownAssets->total = count($matchingAssets);
        foreach (array_slice($matchingAssets, $cursor, $limit) as $browserPageAsset) {
            $shownAssets->add($browserPageAsset);
        }
        $shownAssets->nextCursor = $cursor + $shownAssets->count() < count($matchingAssets) ? $cursor + $shownAssets->count() : null;
        $filterNote = $browserPageAssetsFilter->describe();
        if ($readCount < $listedCount) {
            $filterNote .= ' (read the first ' . $readCount . ' of ' . $listedCount . ' assets: narrow `kinds`)';
        }
        $shownAssets->filterNote = $filterNote;
        return $shownAssets;
    }

    /**
     * The list as the answer shows it: the header with the totals per kind (and the filter), the lines inside ONE
     * untrusted passage (addresses and alt texts are the page's), the cursor of the next page.
     */
    public static function buildAssetListText(BrowserPageAssets $browserPageAssets, ?string $pageUrl, string $urlMode = self::URL_MODE_FULL, ?string $filterNote = null): string
    {
        $countTexts = [];
        foreach ($browserPageAssets->countsByKind as $kind => $count) {
            if ($count > 0) {
                $countTexts[] = $kind . ' ' . $count;
            }
        }
        $pageOrigin = static::findOriginOfUrl($pageUrl);
        $shownCount = $browserPageAssets->count();
        $totalCount = $browserPageAssets->total ?? $shownCount;
        $header = 'Assets of ' . ($pageUrl ?? 'the page') . ($filterNote !== null && $filterNote !== '' ? ', ' . $filterNote : '') . ': '
            . $shownCount . ' shown of ' . $totalCount . ($filterNote !== null && $filterNote !== '' ? ' matching' : '')
            . ($countTexts !== [] ? ' (page: ' . implode(', ', $countTexts) . ')' : '') . '.';
        if ($urlMode === static::URL_MODE_RELATIVE && $pageOrigin !== null && $shownCount > 0) {
            $header .= ' Paths are relative to ' . $pageOrigin . '.';
        }
        $lines = [$header];
        $assetLines = [];
        foreach ($browserPageAssets->getElements() as $browserPageAsset) {
            $assetLines[] = static::buildAssetLine($browserPageAsset, $urlMode, $pageOrigin);
        }
        if ($assetLines !== []) {
            $lines[] = ToolResultUntrustedSegments::wrap(BrowserAgentAnswersService::UNTRUSTED_SOURCE, implode("\n", $assetLines));
        } elseif ($filterNote !== null && $filterNote !== '') {
            $lines[] = 'No asset matches.';
        } else {
            $lines[] = 'No asset of these kinds.';
        }
        if ($browserPageAssets->nextCursor !== null) {
            $lines[] = 'More: browserListAssets with cursor ' . $browserPageAssets->nextCursor . ($filterNote !== null && $filterNote !== '' ? ' and the same filters' : '') . '.';
        }
        return implode("\n", $lines);
    }

    /**
     * `- a3 image · header · 270×270 · png · alt: Acme · /wp-content/uploads/logo.png`. Natural size (else the shown
     * one), short type, alt text on one line, the address as `$urlMode` says; an asset that is not buffered is saved by
     * its address, so its address is always shown whole.
     */
    public static function buildAssetLine(BrowserPageAsset $browserPageAsset, string $urlMode = self::URL_MODE_FULL, ?string $pageOrigin = null): string
    {
        $parts = [(string)$browserPageAsset->id . ' ' . (string)$browserPageAsset->kind];
        if ($browserPageAsset->region !== null) {
            $parts[] = $browserPageAsset->region;
        }
        if ($browserPageAsset->naturalWidth !== null && $browserPageAsset->naturalHeight !== null) {
            $parts[] = $browserPageAsset->naturalWidth . '×' . $browserPageAsset->naturalHeight;
        } elseif ($browserPageAsset->width !== null && $browserPageAsset->height !== null) {
            $parts[] = 'shown ' . $browserPageAsset->width . '×' . $browserPageAsset->height;
        }
        $shortType = static::buildShortType($browserPageAsset);
        if ($shortType !== null) {
            $parts[] = $shortType;
        }
        $altText = $browserPageAsset->alt !== null ? trim((string)preg_replace('/\s+/u', ' ', $browserPageAsset->alt)) : '';
        if ($altText !== '') {
            $parts[] = 'alt: ' . (mb_strlen($altText) > static::MAX_ALT_CHARACTERS ? mb_substr($altText, 0, static::MAX_ALT_CHARACTERS - 1) . '…' : $altText);
        }
        if (!$browserPageAsset->isBuffered) {
            $parts[] = 'not buffered';
        }
        $shownAddress = $browserPageAsset->isBuffered
            ? static::buildShownAddress($browserPageAsset->url, $urlMode, $pageOrigin)
            : static::buildShownAddress($browserPageAsset->url, static::URL_MODE_FULL, null);
        if ($shownAddress !== null) {
            $parts[] = $shownAddress;
        }
        return '- ' . implode(' · ', $parts);
    }

    /**
     * The address as a line shows it: `none` nothing; a data URI its type only; `relative` an address on the page's own
     * origin as its path, query and path cut when long; `full` the address unchanged.
     */
    public static function buildShownAddress(?string $url, string $urlMode, ?string $pageOrigin): ?string
    {
        if ($url === null || $url === '' || $urlMode === static::URL_MODE_NONE) {
            return null;
        }
        if (str_starts_with(strtolower($url), 'data:')) {
            return 'data:' . BrowserPageAssetsFilter::findPathOfUrl($url) . ' (inline)';
        }
        // an address PHP and a browser read differently (a backslash or a control character in it) is shown whole:
        // shortening it could hide a foreign host behind the page's own
        if ($urlMode === static::URL_MODE_FULL || strpbrk($url, "\\\t\r\n") !== false) {
            return $url;
        }
        $origin = static::findOriginOfUrl($url);
        $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
        $query = (string)(parse_url($url, PHP_URL_QUERY) ?? '');
        if ($origin === null) {
            return $url;
        }
        if (mb_strlen($path) > static::MAX_SHOWN_PATH_CHARACTERS) {
            $path = mb_substr($path, 0, 30) . '…' . mb_substr($path, -(static::MAX_SHOWN_PATH_CHARACTERS - 31));
        }
        if ($query !== '') {
            $query = '?' . (mb_strlen($query) > static::MAX_SHOWN_QUERY_CHARACTERS ? mb_substr($query, 0, static::MAX_SHOWN_QUERY_CHARACTERS - 1) . '…' : $query);
        }
        return ($pageOrigin !== null && strcasecmp($origin, $pageOrigin) === 0 ? '' : $origin) . ($path !== '' ? $path : '/') . $query;
    }

    /** `png`, `svg`, `jpg`, `webp`, `ico`, … from the claimed type; none for an inline SVG (its kind says it) */
    public static function buildShortType(BrowserPageAsset $browserPageAsset): ?string
    {
        $mimeType = strtolower(trim((string)$browserPageAsset->mimeType));
        if ($mimeType === '' || $browserPageAsset->kind === 'svg') {
            return null;
        }
        $mimeType = trim(explode(';', $mimeType)[0]);
        if (isset(static::SHORT_TYPES[$mimeType])) {
            return static::SHORT_TYPES[$mimeType];
        }
        $subtype = explode('/', $mimeType)[1] ?? $mimeType;
        return mb_substr((string)preg_replace('/^(x-|vnd\.)/', '', $subtype), 0, 20);
    }

    /** `https://www.example.com` (scheme and host, a port when set); null for anything but an http(s) address */
    public static function findOriginOfUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = parse_url($url, PHP_URL_PORT);
        return $scheme . '://' . $host . ($port !== null && $port !== false ? ':' . $port : '');
    }
}
