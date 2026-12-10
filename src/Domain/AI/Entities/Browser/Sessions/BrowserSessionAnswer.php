<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapture;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFiles;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureHeading;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureHeadings;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureLink;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureLinks;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureMetaTag;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureMetaTags;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapturePacketFile;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapturePacketFiles;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapturePage;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureSkippedFile;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureSkippedFiles;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserAssetFile;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserAssetFiles;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserClickDownload;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserClickDownloads;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserClickDownloadWait;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserFileChooserOutcome;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserFileChooserOutcomes;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserLogoCandidate;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserLogoCandidates;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAsset;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssets;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssetContext;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAssetContexts;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPagePictures;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserMarkedPicture;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSessionLimits;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSubmission;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSubmissionField;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSubmissionFields;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSubmissions;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserTab;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserTabs;

/**
 * The answer of one session route. A page outcome is HTTP 200 with `data.reason` ({@see fillFromRendererData()}); a
 * fault of the renderer itself (auth, limits, an unknown route outside its role) is `httpStatusCode` + `error`. Every
 * text in here that comes from a page is third-party content.
 */
class BrowserSessionAnswer extends ValueObject
{
    /** @var string|null The session action the answer belongs to */
    public ?string $action = null;

    /** @var int|null The HTTP status of the answer; null when nothing answered */
    public ?int $httpStatusCode = null;

    /** @var string|null The renderer's error of a fault, or the transport failure */
    public ?string $error = null;

    /** @var int|null Seconds the renderer asked to wait (429) */
    public ?int $retryAfterSeconds = null;

    /** @var string|null The page outcome (`OK`, `SESSION_GONE`, `STALE_REF`, `CONSENT_REQUIRED`, …) */
    public ?string $reason = null;

    public ?string $sessionKey = null;

    public ?string $tab = null;

    /** @var string|null The URL of the tab after the action (navigate: finalUrl, act: url) */
    public ?string $finalUrl = null;

    /** @var int|null The HTTP status of the page (navigate) */
    public ?int $statusCode = null;

    public ?string $title = null;

    /** @var string[] The redirect hops of a navigation */
    public array $redirects = [];

    /** @var string|null The consent manager the renderer found (navigate) */
    public ?string $consentCmp = null;

    /** @var string|null What it did with it (`REJECTED`, `HIDDEN`, `NONE`, …) */
    public ?string $consentAction = null;

    /** @var string|null The vendor of a bot challenge */
    public ?string $challengeVendor = null;

    /** @var string|null The snapshot text (navigate: outline; snapshot: the asked mode) */
    public ?string $snapshotText = null;

    public ?string $nextCursor = null;

    /** @var bool|null Whether an act navigated */
    public ?bool $navigated = null;

    /** @var string|null The changed region after an act (≤ 1,500 characters) */
    public ?string $changed = null;

    /** @var string|null A tab an act opened (the first of `newTabs`) */
    public ?string $newTab = null;

    /** @var string[] Tabs an act opened */
    public array $newTabs = [];

    /** @var string[] Dialogs an act met (dismissed) */
    public array $dialogs = [];

    /** @var bool|null Whether a sent release token let its request through (act) */
    public ?bool $releaseUsed = null;

    /** @var string|null Why a session is gone (`idle`, `maxAge`, `closed`, `transferLimit`, `shutdown`, `unknown`) */
    public ?string $sessionGoneCause = null;

    public ?BrowserSubmissions $submissions = null;

    /** @var string|null A screenshot, base64 */
    public ?string $imageContent = null;

    public ?string $imageFormat = null;

    public ?int $imageWidth = null;

    public ?int $imageHeight = null;

    public ?bool $imageTruncated = null;

    /** @var string[] `screenshot` with `marks`: the ids and refs marked in the picture */
    public array $markedIds = [];

    /** @var string[] `screenshot` with `marks`: the ids and refs not found or not in view */
    public array $unmarkedIds = [];

    public ?BrowserTabs $tabs = null;

    /** @var string|null `analyse design`: the design tokens as JSON (the content of design-tokens.json) */
    public ?string $designTokensJson = null;

    /** @var string|null `analyse design|inspect`: the summary as markdown (≤ 5,000 characters) */
    public ?string $analysisSummary = null;

    /** @var BrowserAssetFiles|null `analyse assets`: the fetched files */
    public ?BrowserAssetFiles $assetFiles = null;

    /** @var BrowserCaptureSkippedFiles|null `analyse assets` and `capture`: the files the renderer left out, with the reason */
    public ?BrowserCaptureSkippedFiles $skippedFiles = null;

    /** @var string|null `analyse assets`: the renderer's note (the licence note of fonts) */
    public ?string $analysisNote = null;

    /** @var BrowserCapture|null `analyse capture`: the page and its files without bytes */
    public ?BrowserCapture $capture = null;

    /** @var BrowserCapturePacketFiles|null `files`: the bytes of this packet */
    public ?BrowserCapturePacketFiles $packetFiles = null;

    /** @var string[] `files`: the asked files the next call gets */
    public array $remainingFileIds = [];

    /** @var string[] `files`: asked files the renderer does not hold */
    public array $missingFileIds = [];

    /** @var BrowserSessionLimits|null `open` and a `navigate` that opened: the session's limits */
    public ?BrowserSessionLimits $sessionLimits = null;

    /** @var BrowserClickDownloads|null `act` and `navigate`: the downloads the action started, stored or refused */
    public ?BrowserClickDownloads $clickDownloads = null;

    /**
     * @var BrowserClickDownloadWait|null `act` click with `expectDownload`: how the click waited for its download; null
     *      without `expectDownload` or from a renderer before 0.10.2
     */
    public ?BrowserClickDownloadWait $clickDownloadWait = null;

    /** @var string[] `act`: the addresses of the frames the action loaded (an iframe's waiting page; at most 5, page text) */
    public array $frameUrls = [];

    /** @var BrowserFileChooserOutcomes|null The file choosers a click opened (`fileChoosers[]`; only when it had uploads or opened one) */
    public ?BrowserFileChooserOutcomes $fileChooserOutcomes = null;

    /**
     * @var string|null `act` click: the kind of layer the click made appear over the whole viewport (`overlay.kind`:
     *      `iframe` — an ad interstitial —, or `layer` — a fixed element, a modal); null without one or from a renderer
     *      before 0.10.1
     */
    public ?string $overlayKind = null;

    /** @var string|null The element of that layer as `tag` or `tag#id` (page text) */
    public ?string $overlayElement = null;

    /** @var string|null The renderer's `message` beside a reason (why an upload or action was refused) */
    public ?string $reasonMessage = null;

    /** @var string|null The id of an upload (`u1`, answer of `upload`) */
    public ?string $uploadId = null;

    /** @var bool|null Whether the upload is complete (answer of `upload`) */
    public ?bool $uploadComplete = null;

    /** @var BrowserPageAssets|null `assets`: one page of the asset list */
    public ?BrowserPageAssets $pageAssets = null;

    /** @var BrowserPagePictures|null `pictures`: every picture of the page with its context */
    public ?BrowserPagePictures $pagePictures = null;

    /** @var BrowserMarkedPicture|null `markPictures`: the picture of listed pictures */
    public ?BrowserMarkedPicture $markedPicture = null;

    /** @var BrowserLogoCandidates|null `logo`: the candidates of the ranking, best first */
    public ?BrowserLogoCandidates $logoCandidates = null;

    /** @var string|null `logo`: `clear`, `unsure` or `none` */
    public ?string $logoDecision = null;

    /** @var BrowserLogoCandidate|null `logo` with `candidate`: that candidate as listed (compare its key) */
    public ?BrowserLogoCandidate $chosenLogoCandidate = null;

    public function isRendererFault(): bool
    {
        return $this->httpStatusCode !== 200;
    }

    /** The renderer was not reached or did not answer (no HTTP status): nothing about the page is known */
    public function isTransportFailure(): bool
    {
        return $this->httpStatusCode === null && $this->error !== null;
    }

    /**
     * A renderer of several pods could not complete the call with the pod that holds the session: 502 (that pod closed
     * the connection before answering, or refused the peer token) or 504 (it did not answer within 240 s; the session
     * counts as alive). Like a transport failure nothing about the page is known: wait and repeat.
     */
    public function isForwardingFailure(): bool
    {
        return $this->httpStatusCode === 502 || $this->httpStatusCode === 504;
    }

    /**
     * The renderer has no room for this now: HTTP 429 (every session of the caller class is open on every pod, or the
     * fetch slots are taken; `retryAfterSeconds` says how long) or the page outcome `BUSY` (the session still works on
     * earlier actions). Nothing about the page is known; wait and repeat.
     */
    public function isBusy(): bool
    {
        return $this->httpStatusCode === 429 || $this->reason === BrowserRendererContract::REASON_BUSY;
    }

    public function isOk(): bool
    {
        return !$this->isRendererFault() && in_array($this->reason, [BrowserRendererContract::REASON_OK, BrowserRendererContract::REASON_CLOSED], true);
    }

    /**
     * Reads the `data` object of a page outcome. Unknown fields are ignored (the contract only grows within a major).
     * @param object $data
     * @return void
     */
    public function fillFromRendererData(object $data): void
    {
        $this->reason = static::readString($data, 'reason');
        $this->sessionKey = static::readString($data, 'sessionKey') ?? $this->sessionKey;
        $this->tab = static::readString($data, 'tab');
        $this->finalUrl = static::readString($data, 'finalUrl') ?? static::readString($data, 'url');
        $this->statusCode = isset($data->statusCode) && is_numeric($data->statusCode) ? (int)$data->statusCode : null;
        $this->title = static::readString($data, 'title');
        $this->redirects = [];
        foreach (is_array($data->redirects ?? null) ? $data->redirects : [] as $redirect) {
            if (is_string($redirect)) {
                $this->redirects[] = $redirect;
            } elseif (is_object($redirect) && is_string($redirect->url ?? null)) {
                $this->redirects[] = $redirect->url;
            }
        }
        if (isset($data->consent) && is_object($data->consent)) {
            $this->consentCmp = static::readString($data->consent, 'cmp');
            $this->consentAction = static::readString($data->consent, 'action');
        }
        $this->challengeVendor = static::readString($data, 'challengeVendor');
        if (isset($data->snapshot) && is_object($data->snapshot)) {
            $this->snapshotText = static::readString($data->snapshot, 'text');
            $this->nextCursor = static::readString($data->snapshot, 'nextCursor');
        } elseif ($this->action === BrowserRendererContract::SESSION_ACTION_SNAPSHOT) {
            $this->snapshotText = static::readString($data, 'text');
            $this->nextCursor = static::readString($data, 'nextCursor');
        }
        $this->navigated = isset($data->navigated) ? (bool)$data->navigated : null;
        $this->changed = static::readString($data, 'changed');
        $this->newTabs = static::readStringList($data, 'newTabs');
        $this->newTab = static::readString($data, 'newTab') ?? ($this->newTabs[0] ?? null);
        $this->dialogs = static::readStringList($data, 'dialogs');
        $this->releaseUsed = isset($data->releaseUsed) ? (bool)$data->releaseUsed : null;
        $this->sessionGoneCause = static::readString($data, 'cause');
        $this->submissions = static::readSubmissions($data);
        if ($this->action === BrowserRendererContract::SESSION_ACTION_SCREENSHOT) {
            $this->imageContent = static::readString($data, 'content');
            $this->imageFormat = static::readString($data, 'format');
            $this->imageWidth = isset($data->width) && is_numeric($data->width) ? (int)$data->width : null;
            $this->imageHeight = isset($data->height) && is_numeric($data->height) ? (int)$data->height : null;
            $this->imageTruncated = isset($data->truncated) ? (bool)$data->truncated : null;
            $this->markedIds = static::readStringList($data, 'marked');
            $this->unmarkedIds = static::readStringList($data, 'unmarked');
        }
        $this->tabs = static::readTabs($data);
        if (isset($data->tokens)) {
            // passed through as the renderer built it (the host stores it as design-tokens.json)
            $designTokensJson = is_string($data->tokens) ? $data->tokens : json_encode($data->tokens, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $this->designTokensJson = is_string($designTokensJson) ? $designTokensJson : null;
        }
        $this->analysisSummary = static::readString($data, 'summary');
        if ($this->action === BrowserRendererContract::SESSION_ACTION_FILES) {
            $this->packetFiles = static::readPacketFiles($data);
            $this->remainingFileIds = static::readStringList($data, 'remaining');
            $this->missingFileIds = static::readStringList($data, 'missing');
            return;
        }
        $this->sessionLimits = BrowserSessionLimits::fromRendererData($data->limits ?? null);
        $this->clickDownloads = static::readClickDownloads($data);
        $this->frameUrls = array_slice(array_values(array_filter(static::readStringList($data, 'frameUrls'), static fn (string $frameUrl): bool => preg_match('~^https?://~i', $frameUrl) === 1)), 0, 5);
        if (isset($data->downloadWait) && is_object($data->downloadWait)) {
            $browserClickDownloadWait = new BrowserClickDownloadWait();
            $browserClickDownloadWait->state = static::readString($data->downloadWait, 'state');
            $browserClickDownloadWait->waitedMs = static::readInteger($data->downloadWait, 'waitedMs');
            $browserClickDownloadWait->waitingPage = is_bool($data->downloadWait->waitingPage ?? null) ? $data->downloadWait->waitingPage : null;
            $fileUrl = static::readString($data->downloadWait, 'fileUrl');
            $browserClickDownloadWait->fileUrl = $fileUrl !== null && preg_match('~^https?://~i', $fileUrl) === 1 ? mb_substr($fileUrl, 0, 2048) : null;
            $pendingUrl = static::readString($data->downloadWait, 'pendingUrl');
            $browserClickDownloadWait->pendingUrl = $pendingUrl !== null && preg_match('~^https?://~i', $pendingUrl) === 1 ? mb_substr($pendingUrl, 0, 2048) : null;
            $failedUrl = static::readString($data->downloadWait, 'failedUrl');
            $browserClickDownloadWait->failedUrl = $failedUrl !== null && preg_match('~^https?://~i', $failedUrl) === 1 ? mb_substr($failedUrl, 0, 2048) : null;
            $failure = static::readString($data->downloadWait, 'failure');
            $browserClickDownloadWait->failure = $browserClickDownloadWait->failedUrl !== null && $failure !== null && preg_match('/^[A-Za-z0-9_:.\- ]{1,120}$/', $failure) === 1 ? $failure : null;
            $this->clickDownloadWait = $browserClickDownloadWait;
        }
        $this->fileChooserOutcomes = static::readFileChooserOutcomes($data);
        if (isset($data->overlay) && is_object($data->overlay)) {
            $overlayKind = static::readString($data->overlay, 'kind');
            $this->overlayKind = in_array($overlayKind, [BrowserRendererContract::OVERLAY_KIND_IFRAME, BrowserRendererContract::OVERLAY_KIND_LAYER], true) ? $overlayKind : BrowserRendererContract::OVERLAY_KIND_LAYER;
            $overlayTag = mb_substr((string)static::readString($data->overlay, 'tag'), 0, 30);
            $overlayId = mb_substr((string)static::readString($data->overlay, 'id'), 0, 60);
            $this->overlayElement = ($overlayTag !== '' ? $overlayTag : 'element') . ($overlayId !== '' ? '#' . $overlayId : '');
        }
        $this->uploadId = static::readString($data, 'uploadId');
        $this->reasonMessage = static::readString($data, 'message');
        $this->uploadComplete = is_bool($data->complete ?? null) ? $data->complete : null;
        if ($this->action === BrowserRendererContract::SESSION_ACTION_ASSETS) {
            $this->pageAssets = static::readPageAssets($data);
            return;
        }
        if ($this->action === BrowserRendererContract::SESSION_ACTION_PICTURES) {
            $this->pagePictures = static::readPagePictures($data);
            return;
        }
        if ($this->action === BrowserRendererContract::SESSION_ACTION_MARK_PICTURES) {
            $this->markedPicture = static::readMarkedPicture($data);
            return;
        }
        if ($this->action === BrowserRendererContract::SESSION_ACTION_LOGO) {
            $this->logoCandidates = BrowserLogoCandidates::fromRendererData($data->candidates ?? null);
            $this->logoDecision = static::readString($data, 'decision');
            $this->chosenLogoCandidate = is_object($data->chosen ?? null) ? BrowserLogoCandidate::fromRendererData($data->chosen) : null;
        }
        $this->skippedFiles = static::readSkippedFiles($data);
        $this->analysisNote = static::readString($data, 'note');
        if (static::readString($data, 'captureId') !== null) {
            $this->capture = static::readCapture($data, $this->skippedFiles);
            return;
        }
        $this->assetFiles = static::readAssetFiles($data);
    }

    protected static function readInteger(object $data, string $fieldName): ?int
    {
        $value = $data->$fieldName ?? null;
        return is_numeric($value) ? (int)$value : null;
    }

    protected static function readSkippedFiles(object $data): BrowserCaptureSkippedFiles
    {
        $browserCaptureSkippedFiles = new BrowserCaptureSkippedFiles();
        foreach (is_array($data->skipped ?? null) ? $data->skipped : [] as $skippedData) {
            if (!is_object($skippedData)) {
                continue;
            }
            $browserCaptureSkippedFile = new BrowserCaptureSkippedFile();
            $browserCaptureSkippedFile->role = static::readString($skippedData, 'role') ?? static::readString($skippedData, 'kind');
            $browserCaptureSkippedFile->path = static::readString($skippedData, 'path');
            $browserCaptureSkippedFile->name = static::readString($skippedData, 'name') ?? $browserCaptureSkippedFile->path;
            $browserCaptureSkippedFile->sourceUrl = static::readString($skippedData, 'sourceUrl');
            $browserCaptureSkippedFile->reason = static::readString($skippedData, 'reason');
            $browserCaptureSkippedFile->assetId = static::readString($skippedData, 'assetId') ?? static::readString($skippedData, 'ref');
            $browserCaptureSkippedFile->size = static::readInteger($skippedData, 'size');
            $browserCaptureSkippedFile->message = static::readString($skippedData, 'message');
            if (is_array($skippedData->candidates ?? null)) {
                $browserCaptureSkippedFile->logoCandidates = BrowserLogoCandidates::fromRendererData($skippedData->candidates);
            }
            $browserCaptureSkippedFiles->add($browserCaptureSkippedFile);
        }
        return $browserCaptureSkippedFiles;
    }

    protected static function readCapture(object $data, BrowserCaptureSkippedFiles $browserCaptureSkippedFiles): BrowserCapture
    {
        $browserCapture = new BrowserCapture();
        $browserCapture->captureId = static::readString($data, 'captureId');
        $browserCapture->heldBytes = static::readInteger($data, 'heldBytes');
        $browserCapture->capBytes = static::readInteger($data, 'capBytes');
        $browserCapture->skippedFiles = $browserCaptureSkippedFiles;
        $pageData = is_object($data->page ?? null) ? $data->page : new \stdClass();
        $browserCapturePage = new BrowserCapturePage();
        $browserCapturePage->url = static::readString($pageData, 'url') ?? static::readString($data, 'url');
        $browserCapturePage->statusCode = static::readInteger($pageData, 'statusCode');
        $browserCapturePage->title = static::readString($pageData, 'title');
        $browserCapturePage->language = static::readString($pageData, 'language');
        $browserCapturePage->canonical = static::readString($pageData, 'canonical');
        $browserCapturePage->description = static::readString($pageData, 'description');
        $browserCapturePage->wordCount = static::readInteger($pageData, 'wordCount');
        $browserCapturePage->jsonLdTypes = static::readStringList($pageData, 'jsonLdTypes');
        $browserCaptureHeadings = new BrowserCaptureHeadings();
        foreach (is_array($pageData->headings ?? null) ? $pageData->headings : [] as $headingData) {
            if (!is_object($headingData)) {
                continue;
            }
            $browserCaptureHeading = new BrowserCaptureHeading();
            $browserCaptureHeading->level = static::readInteger($headingData, 'level');
            $browserCaptureHeading->text = static::readString($headingData, 'text');
            $browserCaptureHeadings->add($browserCaptureHeading);
        }
        $browserCapturePage->headings = $browserCaptureHeadings;
        $browserCaptureMetaTags = new BrowserCaptureMetaTags();
        foreach (is_object($pageData->openGraph ?? null) ? get_object_vars($pageData->openGraph) : [] as $tagName => $tagValue) {
            if (!is_scalar($tagValue)) {
                continue;
            }
            $browserCaptureMetaTag = new BrowserCaptureMetaTag();
            $browserCaptureMetaTag->name = (string)$tagName;
            $browserCaptureMetaTag->value = (string)$tagValue;
            $browserCaptureMetaTags->add($browserCaptureMetaTag);
        }
        $browserCapturePage->openGraphTags = $browserCaptureMetaTags;
        $browserCaptureLinks = new BrowserCaptureLinks();
        foreach (is_array($pageData->links ?? null) ? $pageData->links : [] as $linkData) {
            if (!is_object($linkData) || static::readString($linkData, 'url') === null) {
                continue;
            }
            $browserCaptureLink = new BrowserCaptureLink();
            $browserCaptureLink->url = static::readString($linkData, 'url');
            $browserCaptureLink->text = static::readString($linkData, 'text');
            $browserCaptureLink->isInternal = (bool)($linkData->internal ?? false);
            $browserCaptureLink->rel = static::readString($linkData, 'rel');
            $browserCaptureLinks->add($browserCaptureLink);
        }
        $browserCapturePage->links = $browserCaptureLinks;
        $browserCapture->page = $browserCapturePage;
        $browserCaptureFiles = new BrowserCaptureFiles();
        foreach (is_array($data->files ?? null) ? $data->files : [] as $fileData) {
            if (!is_object($fileData) || static::readString($fileData, 'fileId') === null) {
                continue;
            }
            $browserCaptureFile = new BrowserCaptureFile();
            $browserCaptureFile->fileId = static::readString($fileData, 'fileId');
            $browserCaptureFile->role = static::readString($fileData, 'role');
            $browserCaptureFile->path = static::readString($fileData, 'path');
            $browserCaptureFile->name = static::readString($fileData, 'name') ?? $browserCaptureFile->path;
            $browserCaptureFile->assetId = static::readString($fileData, 'assetId');
            $browserCaptureFile->form = static::readString($fileData, 'form');
            $browserCaptureFile->status = static::readInteger($fileData, 'status');
            $browserCaptureFile->isPreview = (bool)($fileData->preview ?? false);
            $browserCaptureFile->mimeType = static::readString($fileData, 'mimeType');
            $browserCaptureFile->sourceUrl = static::readString($fileData, 'sourceUrl');
            $browserCaptureFile->size = static::readInteger($fileData, 'size');
            $browserCaptureFile->sha256 = static::readString($fileData, 'sha256');
            $browserCaptureFile->width = static::readInteger($fileData, 'width');
            $browserCaptureFile->height = static::readInteger($fileData, 'height');
            $browserCaptureFile->renderedWidth = static::readInteger($fileData, 'renderedWidth');
            $browserCaptureFile->renderedHeight = static::readInteger($fileData, 'renderedHeight');
            $browserCaptureFile->alt = is_string($fileData->alt ?? null) ? $fileData->alt : null;
            $browserCaptureFile->usedAs = static::readStringList($fileData, 'usedAs');
            $browserCaptureFile->isHeld = (bool)($fileData->held ?? false);
            $browserCaptureFile->top = static::readInteger($fileData, 'top');
            $browserCaptureFiles->add($browserCaptureFile);
        }
        $browserCapture->files = $browserCaptureFiles;
        return $browserCapture;
    }

    protected static function readPacketFiles(object $data): BrowserCapturePacketFiles
    {
        $browserCapturePacketFiles = new BrowserCapturePacketFiles();
        foreach (is_array($data->files ?? null) ? $data->files : [] as $fileData) {
            if (!is_object($fileData) || static::readString($fileData, 'fileId') === null) {
                continue;
            }
            $browserCapturePacketFile = new BrowserCapturePacketFile();
            $browserCapturePacketFile->fileId = static::readString($fileData, 'fileId');
            $browserCapturePacketFile->size = static::readInteger($fileData, 'size');
            $browserCapturePacketFile->content = static::readString($fileData, 'content');
            $browserCapturePacketFiles->add($browserCapturePacketFile);
        }
        return $browserCapturePacketFiles;
    }

    protected static function readString(object $data, string $fieldName): ?string
    {
        $value = $data->$fieldName ?? null;
        return is_scalar($value) && (string)$value !== '' ? (string)$value : null;
    }

    /**
     * @return string[] the strings of a list field (an object entry gives its `tab`, `message` or `type`)
     */
    protected static function readStringList(object $data, string $fieldName): array
    {
        $strings = [];
        foreach (is_array($data->$fieldName ?? null) ? $data->$fieldName : [] as $entry) {
            if (is_scalar($entry)) {
                $strings[] = (string)$entry;
            } elseif (is_object($entry)) {
                $entryText = $entry->tab ?? $entry->message ?? $entry->type ?? null;
                if (is_scalar($entryText)) {
                    $strings[] = (string)$entryText;
                }
            }
        }
        return $strings;
    }

    protected static function readSubmissions(object $data): BrowserSubmissions
    {
        $browserSubmissions = new BrowserSubmissions();
        foreach (is_array($data->submissions ?? null) ? $data->submissions : [] as $submissionData) {
            if (!is_object($submissionData)) {
                continue;
            }
            $browserSubmission = new BrowserSubmission();
            $browserSubmission->kind = static::readString($submissionData, 'kind') ?? BrowserSubmission::KIND_SUBMISSION;
            $browserSubmission->method = static::readString($submissionData, 'method');
            $browserSubmission->target = static::readString($submissionData, 'target');
            $browserSubmission->releaseToken = static::readString($submissionData, 'releaseToken');
            $browserSubmission->expiresAt = static::readString($submissionData, 'expiresAt');
            $browserSubmissionFields = new BrowserSubmissionFields();
            foreach (is_array($submissionData->fields ?? null) ? $submissionData->fields : [] as $fieldData) {
                if (!is_object($fieldData)) {
                    continue;
                }
                $browserSubmissionField = new BrowserSubmissionField();
                $browserSubmissionField->name = static::readString($fieldData, 'name');
                $browserSubmissionField->value = is_scalar($fieldData->value ?? null) ? (string)$fieldData->value : null;
                $browserSubmissionField->typed = (bool)($fieldData->typed ?? false);
                $browserSubmissionFields->add($browserSubmissionField);
            }
            $browserSubmission->fields = $browserSubmissionFields;
            $browserSubmissions->add($browserSubmission);
        }
        return $browserSubmissions;
    }

    protected static function readFileChooserOutcomes(object $data): ?BrowserFileChooserOutcomes
    {
        if (!is_array($data->fileChoosers ?? null)) {
            return null;
        }
        $browserFileChooserOutcomes = new BrowserFileChooserOutcomes();
        foreach ($data->fileChoosers as $chooserData) {
            if (!is_object($chooserData)) {
                continue;
            }
            $browserFileChooserOutcome = new BrowserFileChooserOutcome();
            $browserFileChooserOutcome->state = static::readString($chooserData, 'state');
            $browserFileChooserOutcome->reason = static::readString($chooserData, 'reason');
            $browserFileChooserOutcome->message = static::readString($chooserData, 'message');
            foreach (is_array($chooserData->files ?? null) ? $chooserData->files : [] as $fileData) {
                if (is_object($fileData) && is_string($fileData->name ?? null)) {
                    $browserFileChooserOutcome->fileNames[] = $fileData->name;
                }
            }
            $browserFileChooserOutcomes->add($browserFileChooserOutcome);
        }
        return $browserFileChooserOutcomes;
    }

    protected static function readClickDownloads(object $data): ?BrowserClickDownloads
    {
        if (!is_array($data->downloads ?? null)) {
            return null;
        }
        $browserClickDownloads = new BrowserClickDownloads();
        foreach ($data->downloads as $downloadData) {
            if (!is_object($downloadData)) {
                continue;
            }
            $browserClickDownload = new BrowserClickDownload();
            $browserClickDownload->tab = static::readString($downloadData, 'tab');
            $browserClickDownload->state = static::readString($downloadData, 'state');
            $browserClickDownload->captureId = static::readString($downloadData, 'captureId');
            $browserClickDownload->fileId = static::readString($downloadData, 'fileId');
            $browserClickDownload->name = static::readString($downloadData, 'name');
            $browserClickDownload->size = static::readInteger($downloadData, 'size');
            $browserClickDownload->sha256 = static::readString($downloadData, 'sha256');
            $browserClickDownload->url = static::readString($downloadData, 'url');
            $browserClickDownload->suggestedFilename = static::readString($downloadData, 'suggestedFilename');
            $browserClickDownload->reason = static::readString($downloadData, 'reason');
            $browserClickDownload->message = static::readString($downloadData, 'message');
            $browserClickDownloads->add($browserClickDownload);
        }
        return $browserClickDownloads;
    }

    protected static function readPageAssets(object $data): BrowserPageAssets
    {
        $browserPageAssets = new BrowserPageAssets();
        $browserPageAssets->total = static::readInteger($data, 'total');
        $browserPageAssets->nextCursor = static::readInteger($data, 'nextCursor');
        foreach (is_object($data->counts ?? null) ? get_object_vars($data->counts) : [] as $kind => $count) {
            if (is_numeric($count)) {
                $browserPageAssets->countsByKind[(string)$kind] = (int)$count;
            }
        }
        foreach (is_array($data->assets ?? null) ? $data->assets : [] as $assetData) {
            $browserPageAsset = static::readPageAsset($assetData);
            if ($browserPageAsset !== null) {
                $browserPageAssets->add($browserPageAsset);
            }
        }
        return $browserPageAssets;
    }

    /** One asset of the list (or one picture of `pictures`); null for an entry without an id */
    protected static function readPageAsset(mixed $assetData): ?BrowserPageAsset
    {
        if (!is_object($assetData) || static::readString($assetData, 'id') === null) {
            return null;
        }
        $browserPageAsset = new BrowserPageAsset();
        $browserPageAsset->id = static::readString($assetData, 'id');
        $browserPageAsset->kind = static::readString($assetData, 'kind');
        $browserPageAsset->region = static::readString($assetData, 'region');
        $browserPageAsset->url = static::readString($assetData, 'url');
        $browserPageAsset->mimeType = static::readString($assetData, 'mime');
        $browserPageAsset->size = static::readInteger($assetData, 'size');
        $browserPageAsset->status = static::readInteger($assetData, 'status');
        $browserPageAsset->width = static::readInteger($assetData, 'width');
        $browserPageAsset->height = static::readInteger($assetData, 'height');
        $browserPageAsset->naturalWidth = static::readInteger($assetData, 'naturalWidth');
        $browserPageAsset->naturalHeight = static::readInteger($assetData, 'naturalHeight');
        $browserPageAsset->alt = is_string($assetData->alt ?? null) ? $assetData->alt : null;
        $browserPageAsset->ref = static::readString($assetData, 'ref');
        $browserPageAsset->isBuffered = (bool)($assetData->buffered ?? false);
        $browserPageAsset->largestUrl = static::readString($assetData, 'largestUrl');
        return $browserPageAsset;
    }

    protected static function readPagePictures(object $data): BrowserPagePictures
    {
        $browserPagePictures = new BrowserPagePictures();
        $browserPagePictures->total = static::readInteger($data, 'total');
        $browserPagePictures->readMs = static::readInteger($data, 'readMs');
        foreach (is_array($data->pictures ?? null) ? $data->pictures : [] as $pictureData) {
            $browserPageAsset = static::readPageAsset($pictureData);
            if ($browserPageAsset === null || preg_match(BrowserRendererContract::PICTURE_ID_PATTERN, (string)$browserPageAsset->id) !== 1) {
                continue;
            }
            $browserPageAsset->context = BrowserPageAssetContext::fromRendererData($pictureData->context ?? null) ?? new BrowserPageAssetContext();
            $via = static::readString($pictureData, 'via');
            $browserPageAsset->via = $via !== null && preg_match('/^[a-z]{1,12}$/', $via) === 1 ? $via : null;
            $browserPageAsset->isWeak = (bool)($pictureData->weak ?? false);
            $browserPageAsset->layers = static::readInteger($pictureData, 'layers');
            $browserPageAsset->layerIds = array_values(array_diff(array_filter(static::readStringList($pictureData, 'layerIds'), static fn (string $layerId): bool => preg_match(BrowserRendererContract::PICTURE_ID_PATTERN, $layerId) === 1), [$browserPageAsset->id]));
            $browserPageAsset->isOffScreen = (bool)($pictureData->offScreen ?? false);
            $browserPageAsset->uses = static::readInteger($pictureData, 'uses');
            $browserPageAsset->top = is_object($pictureData->box ?? null) ? static::readInteger($pictureData->box, 'y') : null;
            if (is_object($pictureData->attributes ?? null)) {
                $words = [];
                foreach (['id', 'class', 'title', 'cardClass'] as $attributeName) {
                    $value = static::readString($pictureData->attributes, $attributeName);
                    if ($value !== null) {
                        $words[] = mb_substr($value, 0, 120);
                    }
                }
                $browserPageAsset->attributeWords = $words !== [] ? implode(' ', $words) : null;
            }
            $browserPagePictures->add($browserPageAsset);
        }
        $browserPagePictures->noPictureCards = new BrowserPageAssetContexts();
        foreach (is_array($data->noPictureCards ?? null) ? array_slice($data->noPictureCards, 0, 60) : [] as $cardData) {
            $browserPageAssetContext = is_object($cardData) ? BrowserPageAssetContext::fromRendererData($cardData->context ?? null) : null;
            if ($browserPageAssetContext === null || $browserPageAssetContext->hasNoText()) {
                continue;
            }
            $browserPageAssetContext->top = is_object($cardData->box ?? null) ? static::readInteger($cardData->box, 'y') : null;
            $browserPagePictures->noPictureCards->add($browserPageAssetContext);
        }
        $notReadData = is_object($data->notRead ?? null) ? $data->notRead : new \stdClass();
        $browserPagePictures->belowMinSizeCount = static::readInteger($notReadData, 'belowMinSize');
        $browserPagePictures->collapsedCount = static::readInteger($notReadData, 'collapsed');
        $browserPagePictures->iframeCount = static::readInteger($notReadData, 'iframes');
        $browserPagePictures->notListedCount = static::readInteger($notReadData, 'notListed');
        if (is_object($notReadData->pageGrew ?? null)) {
            $browserPagePictures->pageGrewFromHeight = static::readInteger($notReadData->pageGrew, 'fromHeight');
            $browserPagePictures->pageGrewToHeight = static::readInteger($notReadData->pageGrew, 'toHeight');
        }
        if (is_object($notReadData->coveredBy ?? null)) {
            $coverTag = mb_substr((string)static::readString($notReadData->coveredBy, 'tag'), 0, 30);
            $coverId = mb_substr((string)static::readString($notReadData->coveredBy, 'id'), 0, 60);
            $browserPagePictures->coveredBy = ($coverTag !== '' ? $coverTag : 'element') . ($coverId !== '' ? '#' . $coverId : '');
        }
        return $browserPagePictures;
    }

    protected static function readMarkedPicture(object $data): BrowserMarkedPicture
    {
        $browserMarkedPicture = new BrowserMarkedPicture();
        $pictureData = is_object($data->picture ?? null) ? $data->picture : null;
        if ($pictureData !== null) {
            $browserMarkedPicture->mode = static::readString($pictureData, 'mode');
            $browserMarkedPicture->content = static::readString($pictureData, 'content');
            $browserMarkedPicture->format = static::readString($pictureData, 'format');
            $browserMarkedPicture->width = static::readInteger($pictureData, 'width');
            $browserMarkedPicture->height = static::readInteger($pictureData, 'height');
            $browserMarkedPicture->missingTiles = static::readInteger($pictureData, 'missingTiles');
            $browserMarkedPicture->viewports = static::readInteger($pictureData, 'viewports');
            $browserMarkedPicture->waitedMs = static::readInteger($pictureData, 'waitedMs');
            $browserMarkedPicture->timedOutViewports = static::readInteger($pictureData, 'timedOutViewports');
        }
        $browserMarkedPicture->markedIds = static::readStringList($data, 'marked');
        $browserMarkedPicture->unknownIds = static::readStringList($data, 'unknown');
        foreach (is_array($data->notMarked ?? null) ? $data->notMarked : [] as $notMarkedData) {
            $notMarkedId = is_object($notMarkedData) ? static::readString($notMarkedData, 'id') : null;
            if ($notMarkedId !== null && preg_match(BrowserRendererContract::PICTURE_ID_PATTERN, $notMarkedId) === 1) {
                $browserMarkedPicture->notMarkedReasons[$notMarkedId] = mb_substr((string)static::readString($notMarkedData, 'why'), 0, 20);
            }
        }
        $browserMarkedPicture->skipped = static::readString($data, 'skipped');
        return $browserMarkedPicture;
    }

    protected static function readTabs(object $data): ?BrowserTabs
    {
        if (!is_array($data->tabs ?? null)) {
            return null;
        }
        $browserTabs = new BrowserTabs();
        foreach ($data->tabs as $tabData) {
            if (!is_object($tabData)) {
                continue;
            }
            $browserTab = new BrowserTab();
            $browserTab->tab = static::readString($tabData, 'tab');
            $browserTab->url = static::readString($tabData, 'url');
            $browserTab->title = static::readString($tabData, 'title');
            $browserTab->active = (bool)($tabData->active ?? false);
            $browserTabs->add($browserTab);
        }
        return $browserTabs;
    }

    protected static function readAssetFiles(object $data): ?BrowserAssetFiles
    {
        if (!is_array($data->files ?? null)) {
            return null;
        }
        $browserAssetFiles = new BrowserAssetFiles();
        foreach ($data->files as $fileData) {
            if (!is_object($fileData)) {
                continue;
            }
            $browserAssetFile = new BrowserAssetFile();
            $browserAssetFile->kind = static::readString($fileData, 'kind');
            $browserAssetFile->name = static::readString($fileData, 'name');
            $browserAssetFile->mimeType = static::readString($fileData, 'mimeType');
            $browserAssetFile->sourceUrl = static::readString($fileData, 'sourceUrl');
            $browserAssetFile->size = isset($fileData->size) && is_numeric($fileData->size) ? (int)$fileData->size : null;
            $browserAssetFile->content = static::readString($fileData, 'content');
            $browserAssetFiles->add($browserAssetFile);
        }
        return $browserAssetFiles;
    }
}
