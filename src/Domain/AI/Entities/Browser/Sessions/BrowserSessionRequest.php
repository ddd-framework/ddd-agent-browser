<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;

/**
 * One call of a session route of the renderer (`POST /browser/session/<action>`): the action and its parameters. Only
 * the parameters that are set go on the wire ({@see toRendererBody()}).
 */
class BrowserSessionRequest extends ValueObject
{
    /** @var string|null One of BrowserRendererContract::SESSION_ACTIONS */
    public ?string $action = null;

    /** @var string|null The renderer's key of the session; null for a navigation that opens one */
    public ?string $sessionKey = null;

    /** @var string|null The tab (`t1`, …); null = the active tab */
    public ?string $tab = null;

    // navigate, tabs open
    public ?string $url = null;
    public ?bool $newTab = null;
    public ?string $cookieBanners = null;
    /** @var string|null `desktop` or `mobile`: a navigation that opens a session */
    public ?string $device = null;

    // snapshot
    public ?string $mode = null;
    public ?string $ref = null;
    public ?string $find = null;
    public ?string $cursor = null;
    public ?int $maxChars = null;

    // act (`click`, `type`, `select`, `press`, `scroll`)
    public ?string $actAction = null;
    public ?string $text = null;
    public ?bool $submit = null;
    /** @var string[]|null Options to select */
    public ?array $values = null;
    public ?string $key = null;
    public ?string $direction = null;
    public ?string $releaseToken = null;

    // screenshot
    public ?string $target = null;
    public ?int $fromY = null;
    public ?int $height = null;
    public ?string $format = null;
    public ?int $quality = null;

    // tabs (`list`, `open`, `select`, `close`)
    public ?string $tabAction = null;

    // analyse (`design`, `inspect`, `assets`, `capture`)
    public ?string $analysisName = null;
    /** @var string[]|null CSS properties `inspect` reports */
    public ?array $properties = null;
    /** @var string[]|null Asset kinds `assets` fetches */
    public ?array $kinds = null;
    /** @var string[]|null Parts `capture` collects (`text`, `html`, `images`, `screenshots`, `logo`, `stylesheets`, `fonts`, `media`, `all`) */
    public ?array $parts = null;
    /** @var string|null `capture`: `content` or `all` pictures */
    public ?string $images = null;

    // files
    public ?string $captureId = null;
    /** @var string[]|null File ids of the capture */
    public ?array $fileIds = null;

    // log
    public ?int $since = null;

    // open (and a navigate that opens a session): click downloads (feature `clickDownloads`)
    /** @var bool|null Whether the session stores the downloads a click starts */
    public ?bool $acceptClickDownloads = null;
    /** @var int|null Bytes of one click download (the renderer caps it at its own limit) */
    public ?int $maxDownloadBytes = null;

    // act click: a click that should download a file
    /**
     * @var bool|null Whether the click waits for its download to start (a waiting page whose script starts it later)
     *      and takes a file its navigation answers (a PDF the browser shows) as the download (`downloadWait` of the answer)
     */
    public ?bool $expectDownload = null;

    // analyse assets/capture, saveAssets, logo (feature `requestCaps`)
    /** @var int|null Bytes of one file (the renderer caps it at its own limit) */
    public ?int $maxFileBytes = null;

    // pageSnapshot
    /** @var int|null Bytes the snapshot may store (less than the capture store only) */
    public ?int $maxBytes = null;

    // assets, saveAssets
    /** @var string[]|null Asset ids (`a3`) `saveAssets` stores */
    public ?array $ids = null;
    /** @var string|null `source`, `svg` or `png` */
    public ?string $form = null;
    /** @var int|null Assets per page of the list (renderer default 50, at most 200) */
    public ?int $limit = null;

    // pictures, markPictures, screenshot marks
    /** @var int|null `pictures`: the shortest side a picture needs (CSS px, the larger of shown and natural size) */
    public ?int $minSize = null;
    /** @var string|null `markPictures`: `sheet`, `crop` or `page` */
    public ?string $picture = null;
    /** @var string[]|null `screenshot`: picture ids (`a5`, `a5#2`) or refs (`e3`) to mark */
    public ?array $marks = null;

    // logo
    /** @var int|null The number of the candidate list (1–5) whose files `logo` stores */
    public ?int $candidate = null;

    // file uploads (open / navigate without key, upload, act click)
    /** @var bool|null Whether the session fills file choosers with uploads (`AI.Browser.sessions.allowFileUploads`) */
    public ?bool $allowFileUploads = null;
    /** @var string[]|null Upload ids (`u1`) a click hands to the file chooser it opens */
    public ?array $uploadIds = null;
    /** @var string|null The upload a later part continues */
    public ?string $uploadId = null;
    /** @var string|null The file name of a new upload */
    public ?string $fileName = null;
    /** @var string|null The type of a new upload */
    public ?string $mimeType = null;
    /** @var string|null One part of the bytes, base64 */
    public ?string $content = null;
    /** @var int|null Where the part starts */
    public ?int $offset = null;
    /** @var bool|null Whether the part is the last one */
    public ?bool $final = null;

    /** Whether the call opens a session: `open`, or a `navigate` without a key */
    public function opensSession(): bool
    {
        return $this->action === BrowserRendererContract::SESSION_ACTION_OPEN
            || ($this->action === BrowserRendererContract::SESSION_ACTION_NAVIGATE && $this->sessionKey === null);
    }

    /** Whether the call stores files of the page under the per-file cap: `analyse assets|capture`, `saveAssets`, `logo` */
    public function storesFilesUnderFileCap(): bool
    {
        if ($this->action === BrowserRendererContract::SESSION_ACTION_ANALYSE) {
            return in_array($this->analysisName, [BrowserRendererContract::ANALYSIS_ASSETS, BrowserRendererContract::ANALYSIS_CAPTURE], true);
        }
        return in_array($this->action, [BrowserRendererContract::SESSION_ACTION_SAVE_ASSETS, BrowserRendererContract::SESSION_ACTION_LOGO], true);
    }

    public static function forAction(string $action, ?string $sessionKey = null): static
    {
        $browserSessionRequest = new static();
        $browserSessionRequest->action = $action;
        $browserSessionRequest->sessionKey = $sessionKey;
        return $browserSessionRequest;
    }

    /**
     * The route of the call, relative to the sessions deployment's base URL.
     * @return string
     */
    public function buildRoute(): string
    {
        return BrowserRendererContract::ROUTE_SESSION_PREFIX . $this->action;
    }

    /**
     * The JSON body of the call (the renderer contract's parameter names).
     * @return array<string, mixed>
     */
    public function toRendererBody(): array
    {
        $body = [
            'sessionKey' => $this->sessionKey,
            'tab' => $this->tab,
            'url' => $this->url,
            'newTab' => $this->newTab,
            'cookieBanners' => $this->cookieBanners,
            'device' => $this->device,
            'mode' => $this->mode,
            'ref' => $this->ref,
            'find' => $this->find,
            // the renderer takes the cursor as a whole number; the model and an answer hand it on as a string
            'cursor' => $this->cursor !== null && ctype_digit(trim($this->cursor)) ? (int)trim($this->cursor) : null,
            'maxChars' => $this->maxChars,
            'text' => $this->text,
            'submit' => $this->submit,
            'values' => $this->values,
            'key' => $this->key,
            'direction' => $this->direction,
            'releaseToken' => $this->releaseToken,
            'target' => $this->target,
            'fromY' => $this->fromY,
            'height' => $this->height,
            'format' => $this->format,
            'quality' => $this->quality,
            'properties' => $this->properties,
            'kinds' => $this->kinds,
            'parts' => $this->parts,
            'images' => $this->images,
            'captureId' => $this->captureId,
            'fileIds' => $this->fileIds,
            'since' => $this->since,
            'acceptClickDownloads' => $this->acceptClickDownloads,
            'maxDownloadBytes' => $this->maxDownloadBytes,
            'maxFileBytes' => $this->maxFileBytes,
            'maxBytes' => $this->maxBytes,
            'ids' => $this->ids,
            'form' => $this->form,
            'limit' => $this->limit,
            'candidate' => $this->candidate,
            'minSize' => $this->minSize,
            'picture' => $this->picture,
            'marks' => $this->marks,
            'allowFileUploads' => $this->allowFileUploads,
            'uploadIds' => $this->uploadIds,
            'expectDownload' => $this->expectDownload,
            'uploadId' => $this->uploadId,
            'name' => $this->action === BrowserRendererContract::SESSION_ACTION_UPLOAD ? $this->fileName : null,
            'mimeType' => $this->mimeType,
            'content' => $this->content,
            'offset' => $this->offset,
            'final' => $this->final,
        ];
        // the contract names the act's and the tabs' verb `action`, the analysis `name`
        if ($this->action === BrowserRendererContract::SESSION_ACTION_ACT) {
            $body['action'] = $this->actAction;
        } elseif ($this->action === BrowserRendererContract::SESSION_ACTION_TABS) {
            $body['action'] = $this->tabAction;
        } elseif ($this->action === BrowserRendererContract::SESSION_ACTION_ANALYSE) {
            $body['name'] = $this->analysisName;
        }
        $bodyWithSetValues = [];
        foreach ($body as $parameterName => $value) {
            if ($value !== null) {
                $bodyWithSetValues[$parameterName] = $value;
            }
        }
        return $bodyWithSetValues;
    }
}
