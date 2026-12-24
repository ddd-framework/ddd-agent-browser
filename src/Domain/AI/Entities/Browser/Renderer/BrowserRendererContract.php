<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Renderer;

/**
 * The HTTP contract between this package and the browser renderer (image `ghcr.io/ddd-framework/ddd-agent-browser-renderer`,
 * source `renderer/` of the module's repository). The renderer reports its contract version in `GET /healthz`; it is the
 * renderer's package version, released with the same tag as this package. Within one major the contract only grows:
 * the renderer is deployed first, then the PHP release that reads a new field. Full description: README › "Renderer
 * contract".
 */
class BrowserRendererContract
{
    /** @var string The contract this package release speaks (= the package version without a prerelease suffix) */
    public const string CONTRACT_VERSION = '1.3.1';

    /** @var string The lowest renderer contract this package works with */
    public const string MINIMUM_CONTRACT_VERSION = '0.1.0';

    public const string ROUTE_HEALTH = '/healthz';
    public const string ROUTE_SCREENSHOT = '/webPageRenderer/screenshot';
    public const string ROUTE_SESSION_PREFIX = '/browser/session/';

    /** @var string One public URL as a byte stream (feature `fileFetch`): downloads */
    public const string ROUTE_FETCH = '/browser/fetch';

    public const string SESSION_ACTION_OPEN = 'open';
    public const string SESSION_ACTION_NAVIGATE = 'navigate';
    public const string SESSION_ACTION_SNAPSHOT = 'snapshot';
    public const string SESSION_ACTION_ACT = 'act';
    public const string SESSION_ACTION_SCREENSHOT = 'screenshot';
    public const string SESSION_ACTION_TABS = 'tabs';
    public const string SESSION_ACTION_ANALYSE = 'analyse';
    public const string SESSION_ACTION_LOG = 'log';
    /** @var string The held bytes of a page capture (feature `pageCapture`) */
    public const string SESSION_ACTION_FILES = 'files';
    public const string SESSION_ACTION_CLOSE = 'close';
    /** @var string The whole rendered page as the files of one folder (feature `pageSnapshot`) */
    public const string SESSION_ACTION_PAGE_SNAPSHOT = 'pageSnapshot';
    /** @var string The page's assets one by one, with ids `a<n>` (feature `assetList`) */
    public const string SESSION_ACTION_ASSETS = 'assets';
    /** @var string Assets by id or ref as source, svg or png (feature `assetList`) */
    public const string SESSION_ACTION_SAVE_ASSETS = 'saveAssets';
    /** @var string The logo candidates with a contact sheet, or the files of one candidate (feature `logoCandidates`) */
    public const string SESSION_ACTION_LOGO = 'logo';
    public const string SESSION_ACTION_UPLOAD = 'upload';
    /** @var string Every picture of the page with its context, one entry per place (feature `pictureContext`) */
    public const string SESSION_ACTION_PICTURES = 'pictures';
    /** @var string One picture of listed pictures: `sheet`, `crop` or `page`, the ids marked (feature `pictureContext`) */
    public const string SESSION_ACTION_MARK_PICTURES = 'markPictures';

    /** @var string[] Every session route segment */
    public const array SESSION_ACTIONS = [
        self::SESSION_ACTION_OPEN, self::SESSION_ACTION_NAVIGATE, self::SESSION_ACTION_SNAPSHOT, self::SESSION_ACTION_ACT,
        self::SESSION_ACTION_SCREENSHOT, self::SESSION_ACTION_TABS, self::SESSION_ACTION_ANALYSE, self::SESSION_ACTION_FILES,
        self::SESSION_ACTION_LOG, self::SESSION_ACTION_CLOSE, self::SESSION_ACTION_PAGE_SNAPSHOT, self::SESSION_ACTION_ASSETS,
        self::SESSION_ACTION_SAVE_ASSETS, self::SESSION_ACTION_LOGO, self::SESSION_ACTION_UPLOAD, self::SESSION_ACTION_PICTURES,
        self::SESSION_ACTION_MARK_PICTURES,
    ];

    /** @var string The analysis that answers a page as files for a download (without bytes) */
    public const string ANALYSIS_CAPTURE = 'capture';

    /** @var string `/healthz` features: the capture analysis and the files action */
    public const string FEATURE_PAGE_CAPTURE = 'pageCapture';

    /** @var string `/healthz` features: the stream route */
    public const string FEATURE_FILE_FETCH = 'fileFetch';

    /** @var string `/healthz` features: the `pageSnapshot` action */
    public const string FEATURE_PAGE_SNAPSHOT = 'pageSnapshot';

    /** @var string `/healthz` features: `assets`, `saveAssets` and asset ids in text snapshots */
    public const string FEATURE_ASSET_LIST = 'assetList';

    /** @var string `/healthz` features: `acceptClickDownloads` of `open`, `downloads[]` of `act` and `navigate` */
    public const string FEATURE_CLICK_DOWNLOADS = 'clickDownloads';

    /** @var string `/healthz` features: the `logo` action and the rebuilt logo ranking */
    public const string FEATURE_LOGO_CANDIDATES = 'logoCandidates';

    /** @var string `/healthz` features: the per-request caps `maxFileBytes`, `maxBytes`, `maxDownloadBytes` and the session's `limits` */
    public const string FEATURE_REQUEST_CAPS = 'requestCaps';

    /** @var string Feature: `upload` and a click's `uploadIds` fill a page's file chooser (a session opened with `allowFileUploads`) */
    public const string FEATURE_FILE_UPLOADS = 'fileUploads';

    /** @var string Feature: the limits come from the environment and `/healthz` names them (`snapshotMaxChars`, `maxTabs`, …) */
    public const string FEATURE_CONFIGURABLE_LIMITS = 'configurableLimits';

    /**
     * @var string Feature: `pictures` and `markPictures`, ids of picture places (`a5#2`) in `saveAssets` (checked
     *      against the listed file), `marks` of `screenshot`
     */
    public const string FEATURE_PICTURE_CONTEXT = 'pictureContext';

    /**
     * @var string Feature of the stateless route: `readWindowValue` (a window property read from the same load as the
     *      image, answered as `windowValue`) and the `viewport` of the capture
     */
    public const string FEATURE_WINDOW_VALUE = 'windowValue';

    /**
     * @var string Feature of the stateless route: `ownPageToken` opens the host's own pages on the non-public hosts the
     *      renderer's `RENDER_OWN_PAGE_HOSTS` names (named only while that list and `RENDER_OWN_PAGE_TOKEN_KEY` are set)
     */
    public const string FEATURE_OWN_PAGE_HOSTS = 'ownPageHosts';

    /** @var string The pattern of a `readWindowValue` property name: an identifier, no dots, brackets or code */
    public const string WINDOW_VALUE_NAME_PATTERN = '/^[A-Za-z_$][A-Za-z0-9_$]*$/';

    /** @var int The longest `readWindowValue` property name */
    public const int WINDOW_VALUE_NAME_MAX_LENGTH = 64;

    /** @var string[] Names the renderer refuses as `readWindowValue` (the prototype chain, the window's own objects) */
    public const array RESERVED_WINDOW_VALUE_NAMES = ['__proto__', 'prototype', 'constructor', 'window', 'self', 'globalThis', 'top', 'parent', 'frames', 'document', 'opener'];

    /** @var string `windowValue.reason`: the property stayed undefined until the wait ended */
    public const string REASON_WINDOW_VALUE_NOT_SET = 'WINDOW_VALUE_NOT_SET';

    /** @var string `windowValue.reason`: its JSON text is larger than the cap */
    public const string REASON_WINDOW_VALUE_TOO_LARGE = 'WINDOW_VALUE_TOO_LARGE';

    /** @var string `windowValue.reason`: no JSON (a function, a symbol, a cycle, a BigInt) */
    public const string REASON_WINDOW_VALUE_NOT_SERIALIZABLE = 'WINDOW_VALUE_NOT_SERIALIZABLE';

    /** @var string `windowValue.reason`: the page did not answer an evaluation in time (a blocked main thread) */
    public const string REASON_WINDOW_VALUE_TIMEOUT = 'WINDOW_VALUE_TIMEOUT';

    /** @var string An own-page request the renderer refused (not configured, token invalid or of another URL, host not listed) */
    public const string REASON_OWN_PAGE_REFUSED = 'OWN_PAGE_REFUSED';

    /** @var string The purpose of the own-page token (`JWTPayload` purpose token; the renderer holds only its derived key) */
    public const string OWN_PAGE_TOKEN_PURPOSE = 'agentbrowser.own-page';

    /** @var int Seconds an own-page token is valid (the renderer refuses one valid for more than 900 s) */
    public const int OWN_PAGE_TOKEN_SECONDS = 120;

    /** @var string[] The kinds `pictures` reads */
    public const array PICTURE_KINDS = ['image', 'background', 'svg'];

    /** @var string `markPictures`: a tile per picture from the file the tab loaded */
    public const string PICTURE_MODE_SHEET = 'sheet';

    /** @var string `markPictures`: each picture's card as the page paints it */
    public const string PICTURE_MODE_CROP = 'crop';

    /** @var string `markPictures`: the page area of the pictures, viewport by viewport, a frame and the id on each */
    public const string PICTURE_MODE_PAGE = 'page';

    /** @var string[] The pictures `markPictures` makes */
    public const array PICTURE_MODES = [self::PICTURE_MODE_SHEET, self::PICTURE_MODE_CROP, self::PICTURE_MODE_PAGE];

    /** @var int Ids one `markPictures` call (and the `marks` of a screenshot) takes */
    public const int MAX_MARKED_PICTURES = 60;

    /** @var int The shortest side `minSize` may ask for */
    public const int MAX_PICTURE_MIN_SIZE = 2000;

    /** @var string The pattern of the id of a picture place (`a5`, the second place of the same file `a5#2`) */
    public const string PICTURE_ID_PATTERN = '/^a\d{1,7}(#\d{1,3})?$/';

    /** @var string `markPictures` before a `pictures` list of the tab's page */
    public const string REASON_NOT_LISTED = 'NOT_LISTED';

    /** @var string A save of a picture place the page swapped or moved, whose listed file could not be fetched */
    public const string SKIP_REASON_MOVED = 'MOVED';

    /** @var int The longest snapshot page a renderer without `configurableLimits` takes (`maxChars`) */
    public const int LEGACY_SNAPSHOT_MAX_CHARS = 20000;

    /** @var int The bytes one `upload` call carries (base64 inside the renderer's 64 KB JSON body) */
    public const int UPLOAD_CHUNK_BYTES = 45000;

    /** @var string The analysis that exports stylesheets, logo, screenshots and fonts with their bytes */
    public const string ANALYSIS_ASSETS = 'assets';

    /** @var string[] The forms `saveAssets` stores an asset in */
    public const array SAVE_ASSET_FORMS = ['source', 'svg', 'png'];

    /** @var string[] The asset kinds `assets` lists */
    public const array ASSET_KINDS = ['image', 'background', 'svg', 'icon', 'stylesheet', 'font', 'media', 'document', 'data'];

    /** @var string[] The regions an asset of `assets` lies in (a file without an element has none) */
    public const array ASSET_REGIONS = ['header', 'nav', 'footer', 'aside', 'main', 'top', 'page'];

    /** @var int Assets one `assets` answer holds at most */
    public const int MAX_ASSET_PAGE_SIZE = 200;

    /** @var string The logo decision of a clear best candidate (stored without a choice) */
    public const string LOGO_DECISION_CLEAR = 'clear';

    /** @var string The logo decision when the best candidate is not clearly ahead */
    public const string LOGO_DECISION_UNSURE = 'unsure';

    /** @var string The logo decision when the page shows no candidate */
    public const string LOGO_DECISION_NONE = 'none';

    /** @var string A logo left out by `analyse assets` or a capture because the best candidate is not clearly ahead */
    public const string SKIP_REASON_UNSURE = 'UNSURE';

    /** @var string The pattern of an asset id (`a3`) */
    public const string ASSET_ID_PATTERN = '/^a\d+$/';

    /** @var string Response header of a stream: `OK` (every other outcome is JSON) */
    public const string FETCH_HEADER_REASON = 'X-Fetch-Reason';
    public const string FETCH_HEADER_FINAL_URL = 'X-Fetch-Final-Url';
    public const string FETCH_HEADER_STATUS = 'X-Fetch-Status';
    public const string FETCH_HEADER_CONTENT_TYPE = 'X-Fetch-Content-Type';
    public const string FETCH_HEADER_OFFSET = 'X-Fetch-Offset';
    public const string FETCH_HEADER_TOTAL_SIZE = 'X-Fetch-Total-Size';

    /**
     * @var string Response header of a stream: the cap of the whole file in force (the request's `maxBytes`, at most the
     * renderer's `RENDER_FETCH_MAX_BYTES`); a stream cut at this many bytes is over the cap (`TOO_LARGE`)
     */
    public const string FETCH_HEADER_MAX_BYTES = 'X-Fetch-Max-Bytes';

    /** Header that carries the caller token (the renderer derives the caller class from it) */
    public const string TOKEN_HEADER = 'X-Render-Token';

    public const string ROLE_STATELESS = 'stateless';
    public const string ROLE_SESSION = 'session';
    public const string ROLE_ALL = 'all';

    /** @var string `act` click `overlay.kind`: a full-viewport iframe appeared (an ad interstitial) */
    public const string OVERLAY_KIND_IFRAME = 'iframe';

    /** @var string `act` click `overlay.kind`: a fixed element, open dialog or `aria-modal` element covers the viewport */
    public const string OVERLAY_KIND_LAYER = 'layer';

    // page outcomes (HTTP 200, data.reason)
    public const string REASON_OK = 'OK';
    public const string REASON_CLOSED = 'CLOSED';
    public const string REASON_SESSION_GONE = 'SESSION_GONE';
    public const string REASON_STALE_REF = 'STALE_REF';
    public const string REASON_FIELD_REFUSED = 'FIELD_REFUSED';
    public const string REASON_CONSENT_REQUIRED = 'CONSENT_REQUIRED';
    public const string REASON_BLOCKED = 'BLOCKED';
    public const string REASON_BOT_CHALLENGE = 'BOT_CHALLENGE';
    public const string REASON_TIMEOUT = 'TIMEOUT';
    public const string REASON_UNRESOLVABLE = 'UNRESOLVABLE';
    public const string REASON_TOO_MANY_REDIRECTS = 'TOO_MANY_REDIRECTS';
    public const string REASON_FETCH_FAILED = 'FETCH_FAILED';
    /** @var string The guarded fetch refused a server whose TLS certificate does not verify (expired, self-signed, incomplete chain, other host) */
    public const string REASON_TLS_INVALID = 'TLS_INVALID';
    public const string REASON_NOT_A_FIELD = 'NOT_A_FIELD';
    public const string REASON_INVALID_OPTION = 'INVALID_OPTION';
    public const string REASON_RELEASE_INVALID = 'RELEASE_INVALID';
    public const string REASON_ACTION_FAILED = 'ACTION_FAILED';
    public const string REASON_ACTION_TIMEOUT = 'ACTION_TIMEOUT';
    public const string REASON_TAB_LIMIT = 'TAB_LIMIT';
    public const string REASON_NO_SUCH_TAB = 'NO_SUCH_TAB';
    public const string REASON_LIMIT_REACHED = 'LIMIT_REACHED';
    public const string REASON_OUT_OF_RANGE = 'OUT_OF_RANGE';
    public const string REASON_NO_PAGE = 'NO_PAGE';
    public const string REASON_UNSUPPORTED_FRAME = 'UNSUPPORTED_FRAME';
    public const string REASON_BUSY = 'BUSY';
    /** @var string `files`: a newer capture replaced the asked one, or the session closed */
    public const string REASON_CAPTURE_GONE = 'CAPTURE_GONE';
    /** @var string A stream: the server answered an error status */
    public const string REASON_HTTP_ERROR = 'HTTP_ERROR';

    /** @var string A ref of a snapshot: `e12`, or with a frame prefix `f3e12` */
    public const string REF_PATTERN = '/^(f\d+)?e\d+$/';

    /**
     * Whether a model-written ref has the renderer's shape.
     * @param string|null $ref
     * @return bool
     */
    public static function isValidRef(?string $ref): bool
    {
        return $ref !== null && preg_match(static::REF_PATTERN, $ref) === 1;
    }

    /**
     * Whether `$name` is a property name the renderer takes as `readWindowValue`: an identifier of at most
     * {@see WINDOW_VALUE_NAME_MAX_LENGTH} characters, not a reserved name. Never a path or an expression.
     * @param string|null $name
     * @return bool
     */
    public static function isValidWindowValueName(?string $name): bool
    {
        return $name !== null && strlen($name) <= static::WINDOW_VALUE_NAME_MAX_LENGTH
            && preg_match(static::WINDOW_VALUE_NAME_PATTERN, $name) === 1
            && !in_array($name, static::RESERVED_WINDOW_VALUE_NAMES, true);
    }

    /**
     * Whether a renderer that reports `$rendererContractVersion` serves this package: at least the minimum, and a major
     * from the minimum's up to this package's own (a renderer of an older major whose protocol this release still
     * speaks keeps working; a renderer of a newer major is refused).
     * @param string|null $rendererContractVersion
     * @return bool
     */
    public static function isCompatibleContractVersion(?string $rendererContractVersion): bool
    {
        if ($rendererContractVersion === null || trim($rendererContractVersion) === '') {
            return false;
        }
        $rendererCoreVersion = (string)preg_replace('/[-+].*$/', '', trim($rendererContractVersion));
        if (!preg_match('/^\d+\.\d+\.\d+$/', $rendererCoreVersion)) {
            return false;
        }
        $rendererMajor = (int)explode('.', $rendererCoreVersion)[0];
        $minimumMajor = (int)explode('.', static::MINIMUM_CONTRACT_VERSION)[0];
        $ownMajor = (int)explode('.', static::CONTRACT_VERSION)[0];
        return $rendererMajor >= $minimumMajor && $rendererMajor <= $ownMajor
            && version_compare($rendererCoreVersion, static::MINIMUM_CONTRACT_VERSION, '>=');
    }
}
