<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\BrowserAccountRights;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserMarkedPicture;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAsset;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssetContext;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssetContexts;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssets;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPictureLine;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPictureLines;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssetsFilter;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPagePictures;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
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
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadOutcomesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Libs\PhotoUtils\PhotoUtils;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Presentation\Mcp\Client\Browser\Dtos\PagePicturesListRequestDto;
use DDD\Presentation\Mcp\Dtos\MCPToolResponse;

/**
 * The pictures of the browser session's page with the text that belongs to each: `browserListPictures` lists one line
 * per place of a picture (`a5`, the same file in another place `a5#2`) with section, heading, caption, text, price,
 * legend or the text before and after it, where the text comes from (`via`) and `?` when the pairing may be wrong; on
 * request one picture of chosen lines (a sheet of the files, the cards as painted, or the page area), each marked with
 * its id. Saving goes through `browserSaveAssets` with these ids and `names`. Offered with the renderer's
 * `pictureContext` and a file sink; the page's text and pixels are third-party content.
 */
#[MCPRequiresAccountRights(BrowserAccountRights::USE_BROWSER)]
class AgentWebPicturesMCPPackage extends AgentWebSavesMCPPackage
{
    public static ?string $name = 'agent.web.downloads.pictures';

    public static ?string $description = 'Pictures of the browser session\'s page with their text: browserListPictures (one line per place with heading, caption, price, legend, where the text comes from; on request a marked picture of chosen lines).';

    /** @var string[] The kinds read when `kinds` is empty */
    public const array DEFAULT_KINDS = ['image', 'background'];

    /** @var int Shortest side a picture needs (CSS px, the larger of shown and natural size) */
    public const int DEFAULT_MIN_SIZE = 48;

    /** @var int Lines per answer */
    public const int DEFAULT_LIMIT = 30;

    /** @var int Lines one answer holds at most */
    public const int MAX_LIMIT = 60;

    /** @var string No picture (the default): the lines carry the pairing */
    public const string PICTURE_NONE = 'none';

    /** @var string[] The values of `picture` */
    public const array PICTURE_CHOICES = [self::PICTURE_NONE, BrowserRendererContract::PICTURE_MODE_SHEET, BrowserRendererContract::PICTURE_MODE_CROP, BrowserRendererContract::PICTURE_MODE_PAGE];

    /** @var string Addresses as the file name only (the default: a picture is saved by its id) */
    public const string URL_MODE_NAME = 'name';

    /** @var string[] The values of `urls` */
    public const array URL_MODES = [self::URL_MODE_NAME, AgentWebAssetsMCPPackage::URL_MODE_RELATIVE, AgentWebAssetsMCPPackage::URL_MODE_FULL, AgentWebAssetsMCPPackage::URL_MODE_NONE];

    /** @var int Characters of one text field in a line */
    public const int MAX_FIELD_CHARACTERS = 160;

    /** @var int Characters of one line (the card's text is cut first) */
    public const int MAX_LINE_CHARACTERS = 600;

    /** @var int Characters of a file name in a line */
    public const int MAX_FILE_NAME_CHARACTERS = 48;

    /** @var int Height of one picture handed to the model (a taller one is cut into pieces) */
    public const int PICTURE_SEGMENT_HEIGHT = 1500;

    /** @var int Pieces of one picture at most */
    public const int MAX_PICTURE_SEGMENTS = 3;

    /** @var string A renderer without `pictureContext` (an older image than this package) */
    public const string RENDERER_TOO_OLD_TEXT = 'The browser renderer is too old for picture lists (no `pictureContext`): tell the operator; browserListAssets lists the files without their text.';

    /** @var string `via` of a picture without any text: the only name is its file name */
    public const string VIA_FILE = 'file';

    /** @var string `via` of a picture named only by hover text */
    public const string VIA_HIDDEN = 'hidden';

    /** @var string[] The `via` values whose line shows the alt text (its own name, or the check of a hover or file name) */
    public const array VIA_SHOWING_ALT = ['alt', self::VIA_FILE, self::VIA_HIDDEN];

    /** @var string The tail marker of a line whose hover text or file name names the same person as its alt text */
    public const string ALT_CONFIRMS_MARKER = 'alt confirms';

    /** @var int Words of a hover text or file name at most that are still read as a name (a longer one is a text) */
    public const int MAX_NAME_TOKENS = 6;

    /** @var string[] Words that join several names: an alt holding one never confirms a name (`Anna and Ben`) */
    public const array NAME_CONNECTOR_WORDS = ['and', 'und', 'et', 'e', 'y', 'o', 'or', 'oder', 'ou', 'with', 'mit', 'avec', 'con'];

    /** @var string The guidance beside a list */
    public const string LIST_GUIDANCE = 'Lines marked ? may pair picture and text wrongly: check them with picture "sheet" or "crop" and their ids before you rely on them; a ? line you did not check stays unsure. A name only from hover text (hidden:) or only from a file name (file name:) is sure only when this list shows the same name as visible text or alt of that picture; otherwise it stays unsure, and every answer about it (your last one too) says the name comes from hover text or from a file name. A line marked `alt confirms` has the same name in its alt text: that pairing is sure, and the answer says (in the conversation\'s language) the name is confirmed by the alt text. A sheet shows what a picture is, never whose name it carries, and a crop shows only the text painted in the card: neither confirms a hover or file name. Save with browserSaveAssets and these ids (a5#2 included); `names` gives each file the record\'s name.';

    public static function isAvailable(): bool
    {
        return static::isOfferedWithSessionFeature(BrowserRendererContract::FEATURE_PICTURE_CONTEXT);
    }

    /**
     * The pictures of the session's page, one line per place (`a5`; the same file elsewhere `a5#2`; carousel copies
     * one line `3×`), grouped by section: size, heading, caption, text, price (`was` = struck price), legend entry, or
     * the text before/after a bare picture; `hidden` = text shown only on hover (unconfirmed); `via` = where the text
     * comes from (card, caption, legend, before, after, order, hidden, alt, file), `?` = the pairing may be wrong.
     * `no picture` lines are cards like the others without a picture. The header counts what was not read (hidden
     * tabs, frames, small pictures). `picture` (only for a model that sees images): `sheet` tiles of the files,
     * `crop` each card as painted, `page` the marked page area; for `ids` or the shown lines. Paged with `cursor`.
     *
     * @example {}
     * @example {"match": "team|staff", "details": true}
     * @example {"picture": "sheet", "ids": ["a4", "a9#2"]}
     * @example {"kinds": ["image"], "regions": ["main"], "cursor": 30}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolReturnsUntrustedContent('text and pixels of a third-party web page')]
    #[MCPToolRefreshesState('the list reads the page as it is now')]
    #[MCPToolExecutionTimeout(140, 'one renderer read (≤ 60 s) and, with `picture`, one marked picture (≤ 60 s); PHP waits up to 65 s per call')]
    #[MCPToolSummary('List the pictures of the browser session\'s page with their text (heading, caption, price, legend), via and ? per line; optional marked sheet, crop or page picture.')]
    public function browserListPictures(
        PagePicturesListRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        AgentToolCallProvenance $callProvenance
    ): MCPToolResponse {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $kinds = static::readKinds($requestDto->kinds);
        $browserPageAssetsFilter = BrowserPageAssetsFilter::fromArguments($requestDto->match, $requestDto->regions);
        $urlMode = $this->readChoice($requestDto->urls, static::URL_MODES, static::URL_MODE_NAME, 'urls');
        $pictureMode = $this->readChoice($requestDto->picture, static::PICTURE_CHOICES, static::PICTURE_NONE, 'picture');
        if ($requestDto->limit !== null && ($requestDto->limit < 1 || $requestDto->limit > static::MAX_LIMIT)) {
            throw new BadRequestException('`limit` is 1 to ' . static::MAX_LIMIT . ' (default ' . static::DEFAULT_LIMIT . ').');
        }
        if ($requestDto->minSize !== null && ($requestDto->minSize < 0 || $requestDto->minSize > BrowserRendererContract::MAX_PICTURE_MIN_SIZE)) {
            throw new BadRequestException('`minSize` is 0 to ' . BrowserRendererContract::MAX_PICTURE_MIN_SIZE . ' px (default ' . static::DEFAULT_MIN_SIZE . ').');
        }
        $ref = $requestDto->ref !== null && trim($requestDto->ref) !== '' ? trim($requestDto->ref) : null;
        if ($ref !== null) {
            AgentWebBrowserMCPPackage::throwUnlessValidRef($ref, __FUNCTION__, true);
        }
        $askedIds = static::readPictureIds($requestDto->ids);
        if ($askedIds !== [] && $pictureMode === static::PICTURE_NONE) {
            throw new BadRequestException('`ids` choose the lines of a picture: add `picture` ("sheet", "crop" or "page").');
        }
        if (!$browserAgentSessionsService->hasRendererFeature(BrowserRendererContract::FEATURE_PICTURE_CONTEXT)) {
            throw new BadRequestException(static::RENDERER_TOO_OLD_TEXT);
        }
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_PICTURES, $browserSession->sessionKey);
        $browserSessionRequest->kinds = $kinds;
        $browserSessionRequest->minSize = $requestDto->minSize ?? static::DEFAULT_MIN_SIZE;
        $browserSessionRequest->ref = $ref;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        $browserPagePictures = $browserSessionAnswer->pagePictures ?? new BrowserPagePictures();
        $cursor = $requestDto->cursor !== null ? max(0, $requestDto->cursor) : 0;
        $matchingPictures = [];
        foreach ($browserPagePictures->getElements() as $browserPageAsset) {
            if ($browserPageAssetsFilter->isEmpty() || $browserPageAssetsFilter->matches($browserPageAsset)) {
                $matchingPictures[] = $browserPageAsset;
            }
        }
        $shownPictures = new BrowserPageAssets();
        foreach (array_slice($matchingPictures, $cursor, $requestDto->limit ?? static::DEFAULT_LIMIT) as $browserPageAsset) {
            $shownPictures->add($browserPageAsset);
        }
        $nextCursor = $cursor + $shownPictures->count() < count($matchingPictures) ? $cursor + $shownPictures->count() : null;
        // cards without a picture join the lines only without a filter (they carry no picture a filter could read)
        $noPictureCards = $browserPageAssetsFilter->isEmpty() && $ref === null
            ? static::selectNoPictureCardsOfPage($browserPagePictures->noPictureCards ?? new BrowserPageAssetContexts(), $shownPictures, $cursor === 0, $nextCursor === null)
            : new BrowserPageAssetContexts();
        $text = static::buildPictureListText(
            $browserPagePictures,
            $shownPictures,
            $noPictureCards,
            count($matchingPictures),
            $nextCursor,
            $browserSession->currentUrl,
            $urlMode,
            $browserPageAssetsFilter->isEmpty() ? null : $browserPageAssetsFilter->describe(),
            (bool)$requestDto->details
        );
        $mcpToolResponse = new MCPToolResponse();
        $mcpToolResponse->addTextContent($text);
        if ($pictureMode !== static::PICTURE_NONE) {
            $this->addMarkedPicture($mcpToolResponse, $browserSession, $pictureMode, $askedIds !== [] ? $askedIds : static::collectIdsOfPictures($shownPictures), $browserAgentSessionsService, $browserAgentAnswersService, $callProvenance);
        }
        $mcpToolResponse->addTextContent(static::LIST_GUIDANCE);
        $callProvenance->reportOutcome(BrowserDownloadOutcomesService::buildOutcomeOfPictureList($browserSession->currentUrl, $shownPictures->count(), count($matchingPictures)));
        return $mcpToolResponse;
    }

    /**
     * Adds the marked picture of `$pictureIds` (a second renderer call; the ids the list shows): its pieces and one line
     * on what was marked. A model that sees no images gets the line only.
     *
     * @param string[] $pictureIds
     */
    protected function addMarkedPicture(
        MCPToolResponse $mcpToolResponse,
        BrowserSession $browserSession,
        string $pictureMode,
        array $pictureIds,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        AgentToolCallProvenance $callProvenance
    ): void {
        if ($callProvenance->conversation !== null && !$callProvenance->conversation->findEffectiveModelHasVision()) {
            $mcpToolResponse->addTextContent('No picture: this model reads no images. The lines and their `via` are what there is.');
            return;
        }
        if ($pictureIds === []) {
            $mcpToolResponse->addTextContent('No picture: no line to mark.');
            return;
        }
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_MARK_PICTURES, $browserSession->sessionKey);
        $browserSessionRequest->ids = array_slice($pictureIds, 0, BrowserRendererContract::MAX_MARKED_PICTURES);
        $browserSessionRequest->picture = $pictureMode;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, 'browserListPictures');
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            $mcpToolResponse->addTextContent('No picture: ' . $refusalText);
            return;
        }
        $browserMarkedPicture = $browserSessionAnswer->markedPicture ?? new BrowserMarkedPicture();
        $pictures = static::slicePicture($browserMarkedPicture->content);
        $mcpToolResponse->addTextContent(static::buildMarkedPictureLine($browserMarkedPicture, $pictureMode, count($pictures)));
        foreach ($pictures as $picture) {
            $mcpToolResponse->addImageContent($picture, 'image/jpeg');
        }
    }

    /**
     * `Picture (sheet, 640×688): 13 marked; not marked a5 (offScreen); unknown a99.`
     */
    public static function buildMarkedPictureLine(BrowserMarkedPicture $browserMarkedPicture, string $pictureMode, int $pieceCount): string
    {
        if ($pieceCount === 0) {
            return 'No picture' . ($browserMarkedPicture->skipped === 'covered' ? ': a layer covers the page (close it, e.g. a cookie banner, then ask again; "sheet" works under it).' : ': the renderer made none.');
        }
        $notMarkedTexts = [];
        foreach ($browserMarkedPicture->notMarkedReasons as $pictureId => $reason) {
            $notMarkedTexts[] = $pictureId . ' (' . $reason . ')';
        }
        $line = 'Picture (' . $pictureMode . ', ' . (int)$browserMarkedPicture->width . '×' . (int)$browserMarkedPicture->height . ($pieceCount > 1 ? ', ' . $pieceCount . ' pieces' : '') . '): '
            . count($browserMarkedPicture->markedIds) . ' marked with their ids';
        if ($notMarkedTexts !== []) {
            $line .= '; not marked ' . implode(', ', array_slice($notMarkedTexts, 0, 20)) . (count($notMarkedTexts) > 20 ? ' …' : '');
        }
        if ($browserMarkedPicture->unknownIds !== []) {
            $line .= '; unknown ' . implode(', ', array_slice($browserMarkedPicture->unknownIds, 0, 10));
        }
        if ((int)$browserMarkedPicture->missingTiles > 0) {
            $line .= '; ' . $browserMarkedPicture->missingTiles . ' tiles without a file';
        }
        if ((int)$browserMarkedPicture->timedOutViewports > 0) {
            $line .= '; ' . $browserMarkedPicture->timedOutViewports . ' viewports still loading (some pictures may be blank)';
        }
        return $line . '.';
    }

    /**
     * The list as the answer shows it: the header with the counts and what was not read, the lines grouped by section
     * inside ONE untrusted passage, the cursor of the next page.
     *
     */
    public static function buildPictureListText(
        BrowserPagePictures $browserPagePictures,
        BrowserPageAssets $shownPictures,
        BrowserPageAssetContexts $noPictureCards,
        int $matchingCount,
        ?int $nextCursor,
        ?string $pageUrl,
        string $urlMode = self::URL_MODE_NAME,
        ?string $filterNote = null,
        bool $withDetails = false
    ): string {
        $header = 'Pictures of ' . ($pageUrl ?? 'the page') . ($filterNote !== null && $filterNote !== '' ? ', ' . $filterNote : '') . ': '
            . $shownPictures->count() . ' shown of ' . $matchingCount . ($filterNote !== null && $filterNote !== '' ? ' matching' : '');
        $notReadTexts = static::buildNotReadTexts($browserPagePictures);
        $header .= ' (' . ($browserPagePictures->total ?? $browserPagePictures->count()) . ' on the page' . ($notReadTexts !== [] ? '; ' . implode(', ', $notReadTexts) : '') . ').';
        $pageOrigin = AgentWebAssetsMCPPackage::findOriginOfUrl($pageUrl);
        if ($urlMode === AgentWebAssetsMCPPackage::URL_MODE_RELATIVE && $pageOrigin !== null && $shownPictures->count() > 0) {
            $header .= ' Paths are relative to ' . $pageOrigin . '.';
        }
        $lines = [$header];
        $entryLines = [];
        $currentSection = null;
        foreach (static::orderLinesByPlace($shownPictures, $noPictureCards)->getElements() as $browserPictureLine) {
            $browserPageAssetContext = $browserPictureLine->findContext();
            $section = $browserPageAssetContext?->section !== null ? static::oneLine($browserPageAssetContext->section, 80) : null;
            if ($section !== null && $section !== $currentSection) {
                $entryLines[] = '## ' . $section;
            }
            $currentSection = $section ?? $currentSection;
            $entryLines[] = $browserPictureLine->picture !== null
                ? static::buildPictureLine($browserPictureLine->picture, $urlMode, $pageOrigin, $withDetails)
                : static::buildNoPictureLine($browserPictureLine->card ?? new BrowserPageAssetContext(), $withDetails);
        }
        if ($entryLines !== []) {
            $lines[] = ToolResultUntrustedSegments::wrap(BrowserAgentAnswersService::UNTRUSTED_SOURCE, implode("\n", $entryLines));
        } else {
            $lines[] = $filterNote !== null && $filterNote !== '' ? 'No picture matches.' : 'No picture of these kinds and sizes.';
        }
        if ($nextCursor !== null) {
            $lines[] = 'More: browserListPictures with cursor ' . $nextCursor . ' and the same filters.';
        }
        return implode("\n", $lines);
    }

    /** `3 below 48 px`, `12 hidden or collapsed`, `1 iframe not read`, `page grew 2400→5600 px`, `covered by div#x` */
    public static function buildNotReadTexts(BrowserPagePictures $browserPagePictures): array
    {
        $texts = [];
        if ((int)$browserPagePictures->belowMinSizeCount > 0) {
            $texts[] = $browserPagePictures->belowMinSizeCount . ' below minSize';
        }
        if ((int)$browserPagePictures->collapsedCount > 0) {
            $texts[] = $browserPagePictures->collapsedCount . ' hidden or collapsed (tabs, accordions, menus: open them and list again)';
        }
        if ((int)$browserPagePictures->iframeCount > 0) {
            $texts[] = $browserPagePictures->iframeCount . ' iframe' . ($browserPagePictures->iframeCount > 1 ? 's' : '') . ' not read';
        }
        if ((int)$browserPagePictures->notListedCount > 0) {
            $texts[] = $browserPagePictures->notListedCount . ' beyond the renderer\'s list (use `ref` or `match`)';
        }
        if ($browserPagePictures->pageGrewToHeight !== null) {
            $texts[] = 'page grew ' . (int)$browserPagePictures->pageGrewFromHeight . '→' . $browserPagePictures->pageGrewToHeight . ' px while loading (endless list: more may follow)';
        }
        if ($browserPagePictures->coveredBy !== null) {
            // the covering element's tag and DOM id are the page's: one untrusted line
            $texts[] = 'covered by ' . ToolResultUntrustedSegments::wrapSingleLine(BrowserAgentAnswersService::UNTRUSTED_SOURCE, $browserPagePictures->coveredBy);
        }
        return $texts;
    }

    /**
     * `- a4 · 960×1200 · Jane Doe · caption: Senior Lead · 39,90 € · was 49,90 € · hidden: Designer · via caption ? · jane.jpg`;
     * a picture without any text (`via file`) carries its file name as the field `file name:` instead of the tail. A line
     * named by hover text or file name shows its alt too, and {@see ALT_CONFIRMS_MARKER} after `via` when the alt names
     * the same person ({@see isNameConfirmedByAlt()}).
     */
    public static function buildPictureLine(BrowserPageAsset $browserPageAsset, string $urlMode = self::URL_MODE_NAME, ?string $pageOrigin = null, bool $withDetails = false): string
    {
        $parts = [(string)$browserPageAsset->id];
        if ($browserPageAsset->kind !== null && $browserPageAsset->kind !== 'image') {
            $parts[] = $browserPageAsset->kind;
        }
        if ($browserPageAsset->naturalWidth !== null && $browserPageAsset->naturalHeight !== null) {
            $parts[] = $browserPageAsset->naturalWidth . '×' . $browserPageAsset->naturalHeight;
        } elseif ($browserPageAsset->width !== null && $browserPageAsset->height !== null) {
            $parts[] = 'shown ' . $browserPageAsset->width . '×' . $browserPageAsset->height;
        }
        if ((int)$browserPageAsset->uses > 1) {
            $parts[] = $browserPageAsset->uses . '×';
        }
        if ($browserPageAsset->isOffScreen) {
            $parts[] = 'off-screen slide';
        }
        $textParts = static::buildContextParts($browserPageAsset->context ?? new BrowserPageAssetContext(), $withDetails);
        $altText = $browserPageAsset->alt !== null ? static::oneLine($browserPageAsset->alt, 80) : '';
        if ($altText !== '' && ($browserPageAsset->via === null || in_array($browserPageAsset->via, static::VIA_SHOWING_ALT, true))) {
            $textParts[] = 'alt: ' . $altText;
        }
        // without any text the file name is the only name: a labelled field like `hidden:`, not just the address; an
        // inline picture (`data:`) has no file name, its tail keeps `inline`
        $isInlinePicture = str_starts_with(strtolower((string)$browserPageAsset->url), 'data:');
        $fileNameAsText = $browserPageAsset->via === static::VIA_FILE && !$isInlinePicture ? static::buildFileName($browserPageAsset->url) : null;
        if ($fileNameAsText !== null) {
            $textParts[] = 'file name: ' . static::oneLine($fileNameAsText, 120);
        }
        if ($browserPageAsset->layerIds !== []) {
            $textParts[] = 'stack with ' . implode(', ', $browserPageAsset->layerIds);
        }
        $tail = ['via ' . ($browserPageAsset->via ?? 'none') . ($browserPageAsset->isWeak ? ' ?' : '')];
        $nameToCheck = match ($browserPageAsset->via) {
            static::VIA_HIDDEN => $browserPageAsset->context?->hidden,
            static::VIA_FILE => $fileNameAsText !== null ? static::buildFileName($browserPageAsset->url, false) : null,
            default => null,
        };
        if ($altText !== '' && $nameToCheck !== null && static::isNameConfirmedByAlt($nameToCheck, (string)$browserPageAsset->alt, $browserPageAsset->via === static::VIA_FILE)) {
            $tail[] = static::ALT_CONFIRMS_MARKER;
        }
        $shownAddress = $urlMode === static::URL_MODE_NAME
            ? ($fileNameAsText === null ? static::buildFileName($browserPageAsset->url) : null)
            : AgentWebAssetsMCPPackage::buildShownAddress($browserPageAsset->url, $urlMode, $pageOrigin);
        if ($shownAddress !== null && $shownAddress !== '') {
            $tail[] = $shownAddress;
        }
        return static::joinLine($parts, $textParts, $tail);
    }

    /** `- no picture · Max Mustermann · Intern` */
    public static function buildNoPictureLine(BrowserPageAssetContext $browserPageAssetContext, bool $withDetails = false): string
    {
        return static::joinLine(['no picture'], static::buildContextParts($browserPageAssetContext, $withDetails), []);
    }

    /**
     * The text parts of a line: heading, `caption:`, text, price, `was`, `legend:`, `before:`, `after:`, `hidden:`, with
     * `details` the link label, link, mail and phone. Each part on one line, cut at {@see MAX_FIELD_CHARACTERS}.
     *
     * @return string[]
     */
    public static function buildContextParts(BrowserPageAssetContext $browserPageAssetContext, bool $withDetails): array
    {
        $parts = [];
        $prefixes = ['heading' => '', 'caption' => 'caption: ', 'text' => '', 'price' => '', 'was' => 'was ', 'legend' => 'legend: ', 'before' => 'before: ', 'after' => 'after: ', 'hidden' => 'hidden: '];
        foreach ($prefixes as $fieldName => $prefix) {
            $value = $browserPageAssetContext->{$fieldName};
            if ($value !== null && ($value = static::oneLine($value, static::MAX_FIELD_CHARACTERS)) !== '') {
                $parts[] = $prefix . $value;
            }
        }
        if ($withDetails) {
            if ($browserPageAssetContext->linkLabel !== null) {
                $parts[] = 'link: ' . static::oneLine($browserPageAssetContext->linkLabel, 60) . ($browserPageAssetContext->link !== null ? ' ' . static::oneLine($browserPageAssetContext->link, 300) : '');
            } elseif ($browserPageAssetContext->link !== null) {
                $parts[] = 'link: ' . static::oneLine($browserPageAssetContext->link, 300);
            }
            if ($browserPageAssetContext->mail !== null) {
                $parts[] = 'mail: ' . static::oneLine($browserPageAssetContext->mail, 80);
            }
            if ($browserPageAssetContext->phone !== null) {
                $parts[] = 'phone: ' . static::oneLine($browserPageAssetContext->phone, 40);
            }
        }
        return $parts;
    }

    /**
     * `- ` + head · text · tail; when the line is too long the text parts are cut from the end (the head and the tail,
     * id and via, always stay).
     *
     * @param string[] $headParts
     * @param string[] $textParts
     * @param string[] $tailParts
     */
    protected static function joinLine(array $headParts, array $textParts, array $tailParts): string
    {
        $fixedLength = mb_strlen(implode(' · ', array_merge($headParts, $tailParts))) + 2;
        $room = static::MAX_LINE_CHARACTERS - $fixedLength;
        $keptTextParts = [];
        foreach ($textParts as $textPart) {
            $partLength = mb_strlen($textPart) + 3;
            if ($partLength > $room) {
                if ($room > 20) {
                    $keptTextParts[] = mb_substr($textPart, 0, $room - 4) . '…';
                }
                break;
            }
            $keptTextParts[] = $textPart;
            $room -= $partLength;
        }
        return '- ' . implode(' · ', array_merge($headParts, $keptTextParts, $tailParts));
    }

    /**
     * Pictures and cards without a picture in page order (by their top; a card without a top after the pictures).
     */
    public static function orderLinesByPlace(BrowserPageAssets $shownPictures, BrowserPageAssetContexts $noPictureCards): BrowserPictureLines
    {
        $browserPictureLines = new BrowserPictureLines();
        $cards = $noPictureCards->getElements();
        $cardIndex = 0;
        foreach ($shownPictures->getElements() as $browserPageAsset) {
            while (isset($cards[$cardIndex]) && $cards[$cardIndex]->top !== null && $browserPageAsset->top !== null && $cards[$cardIndex]->top < $browserPageAsset->top) {
                $browserPictureLine = BrowserPictureLine::forCard($cards[$cardIndex]);
                $browserPictureLines->add($browserPictureLine);
                $cardIndex++;
            }
            $browserPictureLine = BrowserPictureLine::forPicture($browserPageAsset);
            $browserPictureLines->add($browserPictureLine);
        }
        for (; $cardIndex < count($cards); $cardIndex++) {
            $browserPictureLine = BrowserPictureLine::forCard($cards[$cardIndex]);
            $browserPictureLines->add($browserPictureLine);
        }
        return $browserPictureLines;
    }

    /**
     * The cards without a picture that belong to this page of the list: those between its first and last picture, the
     * ones above on the first page, the ones below on the last.
     */
    public static function selectNoPictureCardsOfPage(BrowserPageAssetContexts $noPictureCards, BrowserPageAssets $shownPictures, bool $isFirstPage, bool $isLastPage): BrowserPageAssetContexts
    {
        $selectedCards = new BrowserPageAssetContexts();
        $pictures = $shownPictures->getElements();
        if ($pictures === []) {
            if ($isFirstPage) {
                foreach ($noPictureCards->getElements() as $browserPageAssetContext) {
                    $selectedCards->add($browserPageAssetContext);
                }
            }
            return $selectedCards;
        }
        $firstTop = $pictures[0]->top;
        $lastTop = $pictures[count($pictures) - 1]->top;
        foreach ($noPictureCards->getElements() as $browserPageAssetContext) {
            $top = $browserPageAssetContext->top;
            $isAbove = $top !== null && $firstTop !== null && $top < $firstTop;
            $isBelow = $top === null || ($lastTop !== null && $top > $lastTop);
            if (($isAbove && $isFirstPage) || ($isBelow && $isLastPage) || (!$isAbove && !$isBelow)) {
                $selectedCards->add($browserPageAssetContext);
            }
        }
        return $selectedCards;
    }

    /**
     * The kinds of the call: image, background, svg; empty = {@see DEFAULT_KINDS}
     *
     * @param array $kinds
     * @return string[]
     */
    public static function readKinds(array $kinds): array
    {
        $readKinds = [];
        foreach ($kinds as $kind) {
            $kind = strtolower(trim((string)$kind));
            if ($kind === '') {
                continue;
            }
            if (!in_array($kind, BrowserRendererContract::PICTURE_KINDS, true)) {
                throw new BadRequestException('`kinds` takes ' . implode(', ', BrowserRendererContract::PICTURE_KINDS) . '; "' . mb_substr($kind, 0, 40) . '" is none (browserListAssets lists the other kinds).');
            }
            $readKinds[$kind] = $kind;
        }
        return $readKinds !== [] ? array_values($readKinds) : static::DEFAULT_KINDS;
    }

    /**
     * The picture ids of the call (`a5`, `a5#2`), each once, at most {@see BrowserRendererContract::MAX_MARKED_PICTURES}
     *
     * @param array $ids
     * @return string[]
     */
    public static function readPictureIds(array $ids): array
    {
        $pictureIds = [];
        foreach ($ids as $pictureId) {
            $pictureId = trim((string)$pictureId);
            if ($pictureId === '') {
                continue;
            }
            if (preg_match(BrowserRendererContract::PICTURE_ID_PATTERN, $pictureId) !== 1) {
                throw new BadRequestException('`' . mb_substr($pictureId, 0, 40) . '` is no picture id: ids look like `a5` or `a5#2` and come from browserListPictures.');
            }
            $pictureIds[$pictureId] = $pictureId;
        }
        if (count($pictureIds) > BrowserRendererContract::MAX_MARKED_PICTURES) {
            throw new BadRequestException('At most ' . BrowserRendererContract::MAX_MARKED_PICTURES . ' ids per picture.');
        }
        return array_values($pictureIds);
    }

    /**
     * The ids of the pictures, at most {@see BrowserRendererContract::MAX_MARKED_PICTURES}
     *
     * @return string[]
     */
    public static function collectIdsOfPictures(BrowserPageAssets $browserPageAssets): array
    {
        $pictureIds = [];
        foreach ($browserPageAssets->getElements() as $browserPageAsset) {
            $pictureIds[] = (string)$browserPageAsset->id;
        }
        return array_slice($pictureIds, 0, BrowserRendererContract::MAX_MARKED_PICTURES);
    }

    /**
     * The picture as the model gets it: JPEG or PNG only, cut into pieces of {@see PICTURE_SEGMENT_HEIGHT} px (at most
     * {@see MAX_PICTURE_SEGMENTS}); base64 each.
     *
     * @return string[]
     */
    public static function slicePicture(?string $content): array
    {
        $imageBytes = base64_decode((string)$content, true);
        if ($imageBytes === false || $imageBytes === '') {
            return [];
        }
        $imageFormat = RasterImageDecoder::detectFormat($imageBytes);
        if (!in_array($imageFormat, [RasterImageDecoder::FORMAT_PNG, RasterImageDecoder::FORMAT_JPEG], true)) {
            return [];
        }
        $imageSlices = PhotoUtils::sliceImageVertically($imageBytes, static::PICTURE_SEGMENT_HEIGHT, static::MAX_PICTURE_SEGMENTS);
        if ($imageSlices === null) {
            return [];
        }
        $pictures = [];
        foreach ($imageSlices as $imageSlice) {
            $pictures[] = base64_encode($imageSlice);
        }
        return $pictures;
    }

    /**
     * Whether the alt text names the same person as a hover text or file name: both folded (case, diacritics, `ä` also
     * as `ae`, separators), every word of the name appears in order within one part of the alt (parts split at `|`,
     * `,`, `;`, `/`, `·`, `:`, brackets and a dash between spaces). Conservative: an alt with a joining word (`and`,
     * `&`, `+`, `with` …) confirms nothing, a one-word name must be the whole first part (not followed by a comma), a
     * name of more than {@see MAX_NAME_TOKENS} words is no name. A file name drops its extension and every word with
     * a digit (`jane-doe-400x400.jpg` → jane doe).
     */
    public static function isNameConfirmedByAlt(string $name, string $alt, bool $isFileName = false): bool
    {
        if ($isFileName) {
            $name = (string)preg_replace('/\.[a-z0-9]{1,5}$/i', '', $name);
        }
        $nameTokens = static::readNameTokens($name);
        if ($isFileName) {
            $nameTokens = array_values(array_filter($nameTokens, static fn(string $nameToken): bool => !preg_match('/\d/', $nameToken)));
        }
        if ($nameTokens === [] || count($nameTokens) > static::MAX_NAME_TOKENS) {
            return false;
        }
        $altText = (string)preg_replace('/[&+]/u', ' and ', static::foldForNameMatch($alt));
        if (array_intersect(static::readNameTokens($altText), static::NAME_CONNECTOR_WORDS) !== []) {
            return false;
        }
        $segmentsAndSeparators = preg_split('/(\s+[-\x{2013}\x{2014}]\s+|[|,;\/\x{00B7}\x{2022}:()\[\]\x{2013}\x{2014}])/u', $altText, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $segmentTokenLists = [];
        $separatorsAfterSegments = [];
        for ($index = 0; $index < count($segmentsAndSeparators); $index += 2) {
            $segmentTokens = static::readNameTokens($segmentsAndSeparators[$index]);
            if ($segmentTokens !== []) {
                $segmentTokenLists[] = $segmentTokens;
                $separatorsAfterSegments[] = trim($segmentsAndSeparators[$index + 1] ?? '');
            }
        }
        if (count($nameTokens) === 1) {
            return $segmentTokenLists !== [] && $segmentTokenLists[0] === $nameTokens && $separatorsAfterSegments[0] !== ',';
        }
        foreach ($segmentTokenLists as $segmentTokens) {
            for ($startIndex = 0; $startIndex < count($segmentTokens); $startIndex++) {
                if (static::isNameTokenRunAt($nameTokens, $segmentTokens, $startIndex)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether the name's words stand one after the other in the part from `$startIndex` on; between two of them only a
     * one-letter word (an initial: `Jane M. Doe`) may stand, so `Jane Smith meets John Doe` names no `Jane Doe`.
     *
     * @param string[] $nameTokens
     * @param string[] $segmentTokens
     */
    protected static function isNameTokenRunAt(array $nameTokens, array $segmentTokens, int $startIndex): bool
    {
        $segmentIndex = $startIndex;
        foreach ($nameTokens as $nameTokenIndex => $nameToken) {
            if ($nameTokenIndex > 0 && ($segmentTokens[$segmentIndex] ?? null) !== $nameToken && mb_strlen($segmentTokens[$segmentIndex] ?? '') === 1) {
                $segmentIndex++;
            }
            if (($segmentTokens[$segmentIndex] ?? null) !== $nameToken) {
                return false;
            }
            $segmentIndex++;
        }
        return true;
    }

    /**
     * The words of a text for the name match, folded ({@see foldForNameMatch()}); `ä`, `ö`, `ü` read as `a`, `o`, `u`
     * so that `Jürgen`, `Jurgen` and `Juergen` (folded the same way on both sides) meet.
     *
     * @return string[]
     */
    public static function readNameTokens(string $text): array
    {
        $foldedText = static::foldForNameMatch($text);
        $foldedText = str_replace(['ae', 'oe', 'ue'], ['a', 'o', 'u'], $foldedText);
        return preg_split('/[^\p{L}\p{N}]+/u', $foldedText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** Lower case without the accents of Latin, Greek and Cyrillic letters (`É` → `e`, `ß` → `ss`), whitespace folded into one space */
    public static function foldForNameMatch(string $text): string
    {
        $text = mb_strtolower(static::oneLine($text, 400));
        $text = strtr($text, ['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'đ' => 'd', 'ł' => 'l', 'ı' => 'i']);
        // only the accents of the Latin, Greek and Cyrillic letters (U+0300–U+036F): the marks of other scripts tell
        // names apart (`が` is not `か`); without intl the text keeps its accents (a miss, never a false match)
        if (class_exists(\Normalizer::class)) {
            $decomposedText = \Normalizer::normalize($text, \Normalizer::FORM_D);
            if (is_string($decomposedText)) {
                $text = (string)\Normalizer::normalize((string)preg_replace('/[\x{0300}-\x{036F}]+/u', '', $decomposedText), \Normalizer::FORM_C);
            }
        }
        return $text;
    }

    /**
     * The file name of an address (decoded, query left out), cut in the middle when long unless `$isShortened` is
     * false; a data URI `inline`
     */
    public static function buildFileName(?string $url, bool $isShortened = true): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (str_starts_with(strtolower($url), 'data:')) {
            return 'inline';
        }
        $fileName = rawurldecode(basename((string)(parse_url($url, PHP_URL_PATH) ?? '')));
        $fileName = static::oneLine($fileName, 400);
        if ($isShortened && mb_strlen($fileName) > static::MAX_FILE_NAME_CHARACTERS) {
            $fileName = mb_substr($fileName, 0, 20) . '…' . mb_substr($fileName, -(static::MAX_FILE_NAME_CHARACTERS - 21));
        }
        return $fileName !== '' ? $fileName : null;
    }

    /** One line: whitespace and control characters folded into one space, cut at `$maxCharacters` with `…` */
    public static function oneLine(string $text, int $maxCharacters): string
    {
        $text = trim((string)preg_replace('/[\s\x{0}-\x{1F}\x{7F}\x{2028}\x{2029}]+/u', ' ', $text));
        return mb_strlen($text) > $maxCharacters ? mb_substr($text, 0, $maxCharacters - 1) . '…' : $text;
    }
}
