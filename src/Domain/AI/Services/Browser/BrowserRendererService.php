<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchedFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchFailureCause;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchStreamWriter;
use DDD\Domain\AI\Entities\Browser\Pages\BrowserOwnPageRenderRequest;
use DDD\Domain\AI\Entities\Browser\Pages\BrowserPageScreenshot;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererDeploymentCheck;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererDeploymentChecks;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererHealth;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot;
use DDD\Domain\AI\Repo\Argus\Browser\Renderer\ArgusBrowserRendererHealth;
use DDD\Domain\AI\Repo\Argus\Browser\Sessions\ArgusBrowserSessionAnswer;
use DDD\Domain\Base\Repo\Argus\Utils\ArgusCache;
use DDD\Infrastructure\Http\PublicUrlGuard;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * The browser renderer as seen from PHP: where its deployments are (`AI.Browser.renderer`), the caller token, the calls of
 * the session routes and the health probe. A navigation target is checked here first (a private or unresolvable host
 * is never sent); the renderer checks every request and redirect hop again.
 */
class BrowserRendererService extends Service
{
    /** @var int Seconds PHP waits for one session action by default: above the renderer's deadlines (navigate 45 s, analyse 60 s) */
    public const int DEFAULT_SESSION_ACTION_TIMEOUT_SECONDS = 65;

    /** @var int Seconds PHP waits for one page screenshot by default */
    public const int DEFAULT_SCREENSHOT_TIMEOUT_SECONDS = 40;

    /**
     * The absolute base URL of the stateless deployment; null when none is configured.
     * @return string|null
     */
    public function getBaseUrl(): ?string
    {
        return $this->readConfiguredUrl('endpointEnv', 'endpoint');
    }

    /**
     * The absolute base URL of the sessions deployment (`sessionEndpoint`, else the stateless one); null when none.
     * @return string|null
     */
    public function getSessionBaseUrl(): ?string
    {
        return $this->readConfiguredUrl('sessionEndpointEnv', 'sessionEndpoint') ?? $this->getBaseUrl();
    }

    public function isSessionEndpointConfigured(): bool
    {
        return $this->getSessionBaseUrl() !== null;
    }

    /**
     * The caller token (it names the caller class on the renderer); null when none is configured.
     * @return string|null
     */
    public function getCallerToken(): ?string
    {
        $tokenEnv = Config::get('AI.Browser.renderer.tokenEnv');
        $token = is_string($tokenEnv) && $tokenEnv !== '' ? $this->readEnv($tokenEnv) : '';
        return $token !== '' ? $token : null;
    }

    /**
     * The headers of a gateway in front of the renderer (`AI.Browser.renderer.extraHeaders`, replaced by the JSON object
     * in the env variable `extraHeadersEnv` names), sent with every call. A name outside `[A-Za-z0-9-]` or a value that
     * is no scalar is left out.
     * @return array<string, string> header name => value
     */
    public function getExtraHeaders(): array
    {
        $extraHeadersEnv = Config::get('AI.Browser.renderer.extraHeadersEnv');
        $extraHeadersEnvValue = is_string($extraHeadersEnv) && $extraHeadersEnv !== '' ? $this->readEnv($extraHeadersEnv) : '';
        $extraHeadersSetting = $extraHeadersEnvValue !== ''
            ? json_decode($extraHeadersEnvValue, true)
            : Config::get('AI.Browser.renderer.extraHeaders');
        $extraHeaders = [];
        foreach (is_array($extraHeadersSetting) ? $extraHeadersSetting : [] as $headerName => $headerValue) {
            if (!is_string($headerName) || preg_match('/^[A-Za-z0-9-]+$/', $headerName) !== 1 || !is_scalar($headerValue)) {
                continue;
            }
            $extraHeaders[$headerName] = (string)$headerValue;
        }
        return $extraHeaders;
    }

    /**
     * The package's own headers of a call plus the gateway headers; a gateway header whose name (in any case) is one
     * of the own headers is left out.
     * @param array<string, string> $ownHeaders
     * @param array<string, string> $extraHeaders
     * @return array<string, string>
     */
    public static function addExtraHeaders(array $ownHeaders, array $extraHeaders): array
    {
        $ownHeaderNames = array_map('strtolower', array_keys($ownHeaders));
        foreach ($extraHeaders as $headerName => $headerValue) {
            if (!in_array(strtolower((string)$headerName), $ownHeaderNames, true)) {
                $ownHeaders[$headerName] = $headerValue;
            }
        }
        return $ownHeaders;
    }

    /**
     * Runs one session route. A navigation (or a tab opened with a URL) whose host is not public is answered as
     * `BLOCKED` without a call.
     * @param BrowserSessionRequest $browserSessionRequest
     * @return BrowserSessionAnswer
     */
    public function runSessionAction(BrowserSessionRequest $browserSessionRequest): BrowserSessionAnswer
    {
        $sessionBaseUrl = $this->getSessionBaseUrl();
        if ($sessionBaseUrl === null) {
            $browserSessionAnswer = new BrowserSessionAnswer();
            $browserSessionAnswer->action = $browserSessionRequest->action;
            $browserSessionAnswer->error = 'no browser renderer is configured (AI.Browser.renderer)';
            return $browserSessionAnswer;
        }
        if ($browserSessionRequest->url !== null && !$this->isPublicHttpUrl($browserSessionRequest->url)) {
            $browserSessionAnswer = new BrowserSessionAnswer();
            $browserSessionAnswer->action = $browserSessionRequest->action;
            $browserSessionAnswer->httpStatusCode = 200;
            $browserSessionAnswer->sessionKey = $browserSessionRequest->sessionKey;
            $browserSessionAnswer->reason = BrowserRendererContract::REASON_BLOCKED;
            return $browserSessionAnswer;
        }
        $this->prepareSessionRequest($browserSessionRequest);
        $argusBrowserSessionAnswer = $this->createSessionAnswerCall();
        $argusBrowserSessionAnswer->call(
            $browserSessionRequest,
            $sessionBaseUrl,
            $this->getCallerToken(),
            $this->findSessionActionTimeoutSeconds($browserSessionRequest),
            $this->getExtraHeaders()
        );
        $this->rememberSessionLimits($argusBrowserSessionAnswer);
        return $argusBrowserSessionAnswer;
    }

    /**
     * The host's settings a call carries, set unless the caller set them: a call that opens a session (`open`, a
     * `navigate` without key) the click downloads (`AI.Browser.downloads.acceptClickDownloads`, default off, and
     * `maxDownloadBytes`, default 50 MiB); a call that stores files of the page (`analyse assets|capture`,
     * `saveAssets`, `logo`) the per-file cap `AI.Browser.files.maxFileBytes`; an opening call also the file uploads
     * switch (`AI.Browser.sessions.allowFileUploads`); a snapshot page is shortened to the renderer's
     * `snapshotMaxChars`. The renderer caps every byte value at its own limit and ignores fields it does not know (an
     * image before the web tooling routes).
     */
    public function prepareSessionRequest(BrowserSessionRequest $browserSessionRequest): void
    {
        if ($browserSessionRequest->opensSession()) {
            $browserSessionRequest->acceptClickDownloads ??= $this->acceptsClickDownloads();
            if ($browserSessionRequest->acceptClickDownloads) {
                $browserSessionRequest->maxDownloadBytes ??= $this->getMaxDownloadBytes();
            }
        }
        if ($browserSessionRequest->opensSession()) {
            $browserSessionRequest->allowFileUploads ??= $this->allowsFileUploads();
        }
        if ($browserSessionRequest->storesFilesUnderFileCap()) {
            $browserSessionRequest->maxFileBytes ??= $this->getMaxFileBytes();
        }
        // a snapshot page never longer than the renderer takes (an older renderer answers 400 above 20,000)
        if ($browserSessionRequest->maxChars !== null) {
            $browserSessionRequest->maxChars = min($browserSessionRequest->maxChars, $this->findRendererSnapshotMaxCharacters());
        }
    }

    /** `AI.Browser.downloads.acceptClickDownloads` (default false): a session stores the downloads a click starts */
    public function acceptsClickDownloads(): bool
    {
        return (bool)(Config::get('AI.Browser.downloads.acceptClickDownloads') ?? false);
    }

    /** `AI.Browser.downloads.maxDownloadBytes` (default 50 MiB): bytes of one click download and of one streamed file */
    public function getMaxDownloadBytes(): int
    {
        return max(1, (int)(Config::get('AI.Browser.downloads.maxDownloadBytes') ?? static::DEFAULT_MAX_DOWNLOAD_BYTES));
    }

    /** `AI.Browser.files.maxFileBytes` (default 25 MiB): bytes of one file the renderer stores or exports */
    public function getMaxFileBytes(): int
    {
        return max(1, (int)(Config::get('AI.Browser.files.maxFileBytes') ?? static::DEFAULT_MAX_FILE_BYTES));
    }

    /** @var int Default of `AI.Browser.downloads.maxDownloadBytes` */
    public const int DEFAULT_MAX_DOWNLOAD_BYTES = 52428800;

    /** @var int Default of `AI.Browser.files.maxFileBytes` */
    public const int DEFAULT_MAX_FILE_BYTES = 26214400;

    /** @var string The renderer limit `maxTypedChars` (one typed text) */
    public const string RENDERER_LIMIT_MAX_TYPED_CHARS = 'maxTypedChars';

    /** @var string The renderer limit `snapshotMaxChars` (the longest snapshot page) */
    public const string RENDERER_LIMIT_SNAPSHOT_MAX_CHARS = 'snapshotMaxChars';

    /** @var array<string, int> The renderer's limits per sessions deployment and limit name, as an answer named them */
    protected array $rendererLimitsByKey = [];

    /**
     * Keeps the limits an opening answer (or `/healthz`) names (`maxTypedChars`, `snapshotMaxChars`) for the sessions
     * deployment, shared for ten minutes: a call the renderer would refuse is shortened or refused before it.
     */
    public function rememberSessionLimits(BrowserSessionAnswer $browserSessionAnswer): void
    {
        $browserSessionLimits = $browserSessionAnswer->sessionLimits;
        if ($browserSessionLimits === null) {
            return;
        }
        $this->rememberRendererLimit(static::RENDERER_LIMIT_MAX_TYPED_CHARS, $browserSessionLimits->maxTypedCharacters);
        $this->rememberRendererLimit(static::RENDERER_LIMIT_SNAPSHOT_MAX_CHARS, $browserSessionLimits->snapshotMaxCharacters);
    }

    protected function rememberRendererLimit(string $limitName, ?int $limitValue): void
    {
        $sessionBaseUrl = $this->getSessionBaseUrl();
        if ($limitValue === null || $sessionBaseUrl === null) {
            return;
        }
        $limitKey = 'browser.renderer.' . $limitName . '.' . hash('sha256', $sessionBaseUrl);
        $this->rendererLimitsByKey[$limitKey] = $limitValue;
        try {
            Cache::instance(Cache::CACHE_GROUP_APC)->set($limitKey, $limitValue, Cache::CACHE_TTL_TEN_MINUTES);
        } catch (Throwable) {
            // without APCu the limit holds for this process
        }
    }

    /** One limit the sessions deployment named in the last ten minutes; null when none did */
    public function findRendererLimit(string $limitName): ?int
    {
        $sessionBaseUrl = $this->getSessionBaseUrl();
        if ($sessionBaseUrl === null) {
            return null;
        }
        $limitKey = 'browser.renderer.' . $limitName . '.' . hash('sha256', $sessionBaseUrl);
        if (isset($this->rendererLimitsByKey[$limitKey])) {
            return $this->rendererLimitsByKey[$limitKey];
        }
        try {
            $cachedLimit = Cache::instance(Cache::CACHE_GROUP_APC)->get($limitKey);
        } catch (Throwable) {
            return null;
        }
        return is_int($cachedLimit) && $cachedLimit > 0 ? $cachedLimit : null;
    }

    /**
     * The characters one typed text may have at the renderer (`limits.maxTypedChars` of an opening answer); null when
     * no answer named it yet (a renderer before `requestCaps`, or none opened a session in the last ten minutes).
     */
    public function findRendererMaxTypedCharacters(): ?int
    {
        return $this->findRendererLimit(static::RENDERER_LIMIT_MAX_TYPED_CHARS);
    }

    /**
     * The longest snapshot page the renderer takes: its `snapshotMaxChars` (`RENDER_SNAPSHOT_MAX_CHARS`, 60,000 from
     * 0.10.0), else the 20,000 of a renderer before `configurableLimits`.
     */
    public function findRendererSnapshotMaxCharacters(): int
    {
        return $this->findRendererLimit(static::RENDERER_LIMIT_SNAPSHOT_MAX_CHARS) ?? BrowserRendererContract::LEGACY_SNAPSHOT_MAX_CHARS;
    }

    /** Whether a session fills a page's file chooser with files of the owner's drive (`AI.Browser.sessions.allowFileUploads`) */
    public function allowsFileUploads(): bool
    {
        return (bool)(Config::get('AI.Browser.sessions.allowFileUploads') ?? false);
    }

    /**
     * How long PHP waits for a session action: a page capture and a files packet above the renderer's own deadlines
     * (180 s and 60 s), every other action the configured time.
     */
    public function findSessionActionTimeoutSeconds(BrowserSessionRequest $browserSessionRequest): int
    {
        $configuredSeconds = max(5, (int)(Config::get('AI.Browser.renderer.sessionActionTimeoutSeconds') ?? static::DEFAULT_SESSION_ACTION_TIMEOUT_SECONDS));
        if ($browserSessionRequest->action === BrowserRendererContract::SESSION_ACTION_ANALYSE && $browserSessionRequest->analysisName === BrowserRendererContract::ANALYSIS_CAPTURE) {
            return max($configuredSeconds, static::CAPTURE_TIMEOUT_SECONDS);
        }
        if ($browserSessionRequest->action === BrowserRendererContract::SESSION_ACTION_PAGE_SNAPSHOT) {
            return max($configuredSeconds, static::CAPTURE_TIMEOUT_SECONDS);
        }
        if ($browserSessionRequest->action === BrowserRendererContract::SESSION_ACTION_FILES) {
            return max($configuredSeconds, static::FILES_TIMEOUT_SECONDS);
        }
        return $configuredSeconds;
    }

    /** @var int Seconds PHP waits for a files packet: above the renderer's deadline (60 s) */
    public const int FILES_TIMEOUT_SECONDS = 70;

    /** @var int Seconds PHP waits for a page capture: above the renderer's deadline (180 s) */
    public const int CAPTURE_TIMEOUT_SECONDS = 190;

    /** @var array<string, string[]> The features of each deployment, per process (probed once) */
    protected array $featuresByBaseUrl = [];

    /**
     * The features the sessions deployment names in `/healthz` (`pageCapture`, `fileFetch`), probed once per process and
     * shared for ten minutes; empty when no deployment is configured or it does not answer.
     * @return string[]
     */
    public function getSessionFeatures(): array
    {
        $sessionBaseUrl = $this->getSessionBaseUrl();
        return $sessionBaseUrl === null ? [] : $this->findFeaturesOfDeployment($sessionBaseUrl, true);
    }

    /**
     * The features the stateless deployment names in `/healthz` (`windowValue`, `ownPageHosts`), probed once per process
     * and shared for ten minutes like {@see getSessionFeatures()}; empty when none is configured or it does not answer.
     * @return string[]
     */
    public function getStatelessFeatures(): array
    {
        $baseUrl = $this->getBaseUrl();
        return $baseUrl === null ? [] : $this->findFeaturesOfDeployment($baseUrl, false);
    }

    public function hasStatelessFeature(string $feature): bool
    {
        return in_array($feature, $this->getStatelessFeatures(), true);
    }

    /**
     * The `/healthz` features of one deployment: per process, then APCu for ten minutes, then a probe. With
     * `$rememberSessionLimits` the limits the answer names are kept for the session calls.
     * @param string $baseUrl
     * @param bool $rememberSessionLimits
     * @return string[]
     */
    protected function findFeaturesOfDeployment(string $baseUrl, bool $rememberSessionLimits): array
    {
        if (array_key_exists($baseUrl, $this->featuresByBaseUrl)) {
            return $this->featuresByBaseUrl[$baseUrl];
        }
        // shared for ten minutes (APCu): offering a tool must not cost a renderer call per request
        $cache = Cache::instance(Cache::CACHE_GROUP_APC);
        $cacheKey = 'browser.renderer.features.' . hash('sha256', $baseUrl);
        $cachedFeatures = $cache->get($cacheKey);
        if (is_array($cachedFeatures)) {
            $this->featuresByBaseUrl[$baseUrl] = $cachedFeatures;
            return $cachedFeatures;
        }
        $browserRendererHealth = $this->probeHealth($baseUrl);
        if ($browserRendererHealth->httpStatusCode === null) {
            return [];
        }
        $this->featuresByBaseUrl[$baseUrl] = $browserRendererHealth->features;
        $cache->set($cacheKey, $browserRendererHealth->features, Cache::CACHE_TTL_TEN_MINUTES);
        if ($rememberSessionLimits && $browserRendererHealth->limits !== null) {
            $browserSessionAnswer = new BrowserSessionAnswer();
            $browserSessionAnswer->sessionLimits = $browserRendererHealth->limits;
            $this->rememberSessionLimits($browserSessionAnswer);
        }
        return $browserRendererHealth->features;
    }

    public function hasSessionFeature(string $feature): bool
    {
        return in_array($feature, $this->getSessionFeatures(), true);
    }

    /**
     * Streams one public URL through the renderer's `POST /browser/fetch` into a local file, from `$offset` on (the
     * file is appended to; at offset 0 it is written anew). Memory stays constant: the bytes go straight to the file.
     * A host that is not public is answered `BLOCKED` without a call; the renderer checks every hop again.
     * @param string $url
     * @param int $offset bytes the file holds already
     * @param string $targetPath the local file
     * @param int $maxSeconds the longest this call may take (the time slice); the next call continues at the new offset
     * @param int $idleSeconds a stream without progress for this long stops
     * @param string|null $referer the page that showed or linked the file (http(s); the fragment is dropped); the renderer
     *      sends it as Referer under Chrome's default policy strict-origin-when-cross-origin (the origin only for another
     *      host, none from https to http), never cookies
     * @param int|null $maxBytes the cap of the whole file (default `AI.Browser.downloads.maxDownloadBytes`, the cap of a
     *      click download), sent as `maxBytes`; the renderer caps it at its own `RENDER_FETCH_MAX_BYTES`. A file announced
     *      over it, or a stream cut at it, is `TOO_LARGE`; this side never writes more than the cap either
     * @return BrowserFetchedFile
     */
    public function fetchToFile(string $url, int $offset, string $targetPath, int $maxSeconds, int $idleSeconds, ?string $referer = null, ?int $maxBytes = null): BrowserFetchedFile
    {
        $maxBytes = max(1, $maxBytes ?? $this->getMaxDownloadBytes());
        $browserFetchedFile = new BrowserFetchedFile();
        $browserFetchedFile->url = $url;
        $browserFetchedFile->offset = $offset;
        $browserFetchedFile->maxBytes = $maxBytes;
        $baseUrl = $this->getSessionBaseUrl() ?? $this->getBaseUrl();
        if ($baseUrl === null) {
            $browserFetchedFile->reason = BrowserFetchedFile::REASON_TRANSPORT_FAILED;
            $browserFetchedFile->interruption = 'no browser renderer is configured (AI.Browser.renderer)';
            return $browserFetchedFile;
        }
        if (!$this->isPublicHttpUrl($url)) {
            $browserFetchedFile->reason = BrowserRendererContract::REASON_BLOCKED;
            return $browserFetchedFile;
        }
        if ($offset > $maxBytes) {
            $browserFetchedFile->reason = BrowserFetchedFile::REASON_TOO_LARGE;
            return $browserFetchedFile;
        }
        $fileHandle = fopen($targetPath, $offset > 0 ? 'ab' : 'wb');
        if ($fileHandle === false) {
            $browserFetchedFile->reason = BrowserFetchedFile::REASON_TRANSPORT_FAILED;
            $browserFetchedFile->interruption = 'the local file could not be opened';
            return $browserFetchedFile;
        }
        $curlHandle = curl_init(rtrim($baseUrl, '/') . BrowserRendererContract::ROUTE_FETCH);
        $requestHeaders = ['Content-Type: application/json', 'Accept: application/octet-stream, application/json'];
        $callerToken = $this->getCallerToken();
        if ($callerToken !== null) {
            $requestHeaders[] = BrowserRendererContract::TOKEN_HEADER . ': ' . $callerToken;
        }
        foreach ($this->getExtraHeaders() as $headerName => $headerValue) {
            if (!in_array(strtolower($headerName), ['content-type', 'accept', strtolower(BrowserRendererContract::TOKEN_HEADER)], true)) {
                $requestHeaders[] = $headerName . ': ' . $headerValue;
            }
        }
        $requestBody = ['url' => $url, 'offset' => $offset, 'maxBytes' => $maxBytes];
        if ($referer !== null && preg_match('~^https?://~i', $referer) === 1) {
            // never the fragment; the renderer sends it as Chrome would (the origin only for another host)
            $fragmentPosition = strpos($referer, '#');
            $requestBody['referer'] = mb_substr($fragmentPosition === false ? $referer : substr($referer, 0, $fragmentPosition), 0, 2048);
        }
        $streamHeaderCollector = new BrowserFetchStreamWriter($fileHandle, $maxBytes - $offset);
        curl_setopt_array($curlHandle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(5, $maxSeconds),
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => max(5, $idleSeconds),
            CURLOPT_HEADERFUNCTION => [$streamHeaderCollector, 'collectHeader'],
            CURLOPT_WRITEFUNCTION => [$streamHeaderCollector, 'writeChunk'],
        ]);
        $curlSucceeded = curl_exec($curlHandle) !== false;
        $curlError = curl_error($curlHandle);
        $httpStatusCode = (int)curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE);
        curl_close($curlHandle);
        fclose($fileHandle);
        $responseHeaders = $streamHeaderCollector->headers;
        $jsonBody = $streamHeaderCollector->jsonBody;
        $browserFetchedFile->bytesWritten = $streamHeaderCollector->bytesWritten;
        if (($responseHeaders[strtolower(BrowserRendererContract::FETCH_HEADER_REASON)] ?? null) === BrowserRendererContract::REASON_OK) {
            $browserFetchedFile->reason = BrowserRendererContract::REASON_OK;
            $browserFetchedFile->finalUrl = rawurldecode((string)($responseHeaders[strtolower(BrowserRendererContract::FETCH_HEADER_FINAL_URL)] ?? $url));
            $browserFetchedFile->statusCode = is_numeric($responseHeaders[strtolower(BrowserRendererContract::FETCH_HEADER_STATUS)] ?? null) ? (int)$responseHeaders[strtolower(BrowserRendererContract::FETCH_HEADER_STATUS)] : null;
            $claimedContentType = trim((string)($responseHeaders[strtolower(BrowserRendererContract::FETCH_HEADER_CONTENT_TYPE)] ?? ''));
            $browserFetchedFile->claimedContentType = $claimedContentType !== '' ? $claimedContentType : null;
            $totalSize = $responseHeaders[strtolower(BrowserRendererContract::FETCH_HEADER_TOTAL_SIZE)] ?? null;
            $browserFetchedFile->totalSize = is_numeric($totalSize) ? (int)$totalSize : null;
            $receivedTo = $offset + $browserFetchedFile->bytesWritten;
            $rendererMaxBytes = $responseHeaders[strtolower(BrowserRendererContract::FETCH_HEADER_MAX_BYTES)] ?? null;
            $browserFetchedFile->maxBytes = is_numeric($rendererMaxBytes) && (int)$rendererMaxBytes > 0 ? min($maxBytes, (int)$rendererMaxBytes) : $maxBytes;
            // over the cap: this side stopped the stream, or the renderer cut it at its cap (never a complete answer).
            // Without an announced size a stream that reaches the cap counts as cut even when it ended cleanly: a proxy
            // between here and the renderer may close the renderer's cut answer as complete
            $reachedCap = $receivedTo >= $browserFetchedFile->maxBytes;
            if ($streamHeaderCollector->isOverCap || ($reachedCap && (!$curlSucceeded || $browserFetchedFile->totalSize === null))) {
                $browserFetchedFile->reason = BrowserFetchedFile::REASON_TOO_LARGE;
                $browserFetchedFile->isComplete = false;
                return $browserFetchedFile;
            }
            $browserFetchedFile->isComplete = $curlSucceeded && ($browserFetchedFile->totalSize === null || $receivedTo >= $browserFetchedFile->totalSize);
            if (!$browserFetchedFile->isComplete) {
                $browserFetchedFile->interruption = $curlError !== '' ? $curlError : 'the stream ended before the announced size';
            }
            return $browserFetchedFile;
        }
        // not a stream: the renderer's JSON outcome, or a fault of the renderer itself
        $decodedBody = json_decode($jsonBody);
        if (is_object($decodedBody) && is_object($decodedBody->data ?? null) && is_string($decodedBody->data->reason ?? null)) {
            $browserFetchedFile->reason = $decodedBody->data->reason;
            $browserFetchedFile->finalUrl = is_string($decodedBody->data->finalUrl ?? null) ? $decodedBody->data->finalUrl : null;
            $browserFetchedFile->statusCode = is_numeric($decodedBody->data->statusCode ?? null) ? (int)$decodedBody->data->statusCode : null;
            if (is_int($decodedBody->data->maxBytes ?? null) && $decodedBody->data->maxBytes > 0) {
                $browserFetchedFile->maxBytes = $decodedBody->data->maxBytes;
            }
            if (is_int($decodedBody->data->totalSize ?? null) && $decodedBody->data->totalSize >= 0) {
                $browserFetchedFile->totalSize = $decodedBody->data->totalSize;
            }
            $browserFetchedFile->cause = BrowserFetchFailureCause::fromRendererData($decodedBody->data->cause ?? null);
            return $browserFetchedFile;
        }
        $browserFetchedFile->reason = BrowserFetchedFile::REASON_TRANSPORT_FAILED;
        $browserFetchedFile->interruption = $curlError !== ''
            ? $curlError
            : 'renderer HTTP ' . $httpStatusCode . (is_object($decodedBody) && is_scalar($decodedBody->error ?? null) ? ': ' . $decodedBody->error : '');
        return $browserFetchedFile;
    }

    /**
     * Probes a deployment's `/healthz`.
     * @param string $baseUrl
     * @return BrowserRendererHealth
     */
    public function probeHealth(string $baseUrl): BrowserRendererHealth
    {
        $argusBrowserRendererHealth = $this->createHealthProbe();
        $argusBrowserRendererHealth->probe(
            $baseUrl,
            max(2, (int)(Config::get('AI.Browser.renderer.healthTimeoutSeconds') ?? 10)),
            $this->getExtraHeaders()
        );
        return $argusBrowserRendererHealth;
    }

    /** @var string The check row of an application's own page screenshot call */
    public const string DEPLOYMENT_PAGE_SCREENSHOTS = 'pageScreenshots';

    /**
     * Checks every configured deployment against this package: `/healthz` answers ready, the contract version fits,
     * and the deployment of the session routes serves sessions (role `session` or `all`). One deployment configured for
     * both is checked once, as `stateless+sessions`. With an application's own page screenshot call one more row
     * names it ({@see checkPageScreenshotCall()}). Empty when nothing is configured.
     * @return BrowserRendererDeploymentChecks
     */
    public function checkDeployments(): BrowserRendererDeploymentChecks
    {
        $browserRendererDeploymentChecks = new BrowserRendererDeploymentChecks();
        $pageScreenshotCallCheck = $this->checkPageScreenshotCall();
        if ($pageScreenshotCallCheck !== null) {
            $browserRendererDeploymentChecks->add($pageScreenshotCallCheck);
        }
        $baseUrl = $this->getBaseUrl();
        $sessionBaseUrl = $this->getSessionBaseUrl();
        if ($baseUrl !== null && $sessionBaseUrl === $baseUrl) {
            $browserRendererDeploymentCheck = $this->checkDeployment('stateless+sessions', $baseUrl, true);
            $browserRendererDeploymentChecks->add($browserRendererDeploymentCheck);
            return $browserRendererDeploymentChecks;
        }
        if ($baseUrl !== null) {
            $browserRendererDeploymentCheck = $this->checkDeployment('stateless', $baseUrl, false);
            $browserRendererDeploymentChecks->add($browserRendererDeploymentCheck);
        }
        if ($sessionBaseUrl !== null) {
            $browserRendererDeploymentCheck = $this->checkDeployment('sessions', $sessionBaseUrl, true);
            $browserRendererDeploymentChecks->add($browserRendererDeploymentCheck);
        }
        return $browserRendererDeploymentChecks;
    }

    /**
     * The check row of the page screenshot call when it is an application's own class (a same-path subclass of
     * {@see ArgusBrowserPageScreenshot}): not probed — no request is sent — only whether it says it is available; null
     * for the package's own call (its deployment is the stateless one). A host overrides this to probe its service.
     */
    public function checkPageScreenshotCall(): ?BrowserRendererDeploymentCheck
    {
        $argusBrowserPageScreenshot = $this->createPageScreenshotLoader();
        if ($argusBrowserPageScreenshot::class === ArgusBrowserPageScreenshot::class) {
            return null;
        }
        $browserRendererDeploymentCheck = new BrowserRendererDeploymentCheck();
        $browserRendererDeploymentCheck->deployment = static::DEPLOYMENT_PAGE_SCREENSHOTS;
        $browserRendererDeploymentCheck->note = 'application call class ' . $argusBrowserPageScreenshot::class . ', not probed';
        if ($argusBrowserPageScreenshot->isRenderingAvailable()) {
            $argusBrowserPageScreenshot->prepareCall($this->getBaseUrl(), null, static::DEFAULT_SCREENSHOT_TIMEOUT_SECONDS);
            $loadEndpoint = $argusBrowserPageScreenshot->getArgusSettings()->argusLoad->loadEndpoint;
            $browserRendererDeploymentCheck->baseUrl = is_string($loadEndpoint) ? $loadEndpoint : null;
        } else {
            $browserRendererDeploymentCheck->problems = ['the page screenshot call ' . $argusBrowserPageScreenshot::class . ' is not available (its configuration)'];
        }
        return $browserRendererDeploymentCheck;
    }

    /**
     * Probes one deployment and names each cause that does not fit this package with its own problem: no answer, not
     * ready, the contract version (the answering pod's, with the range this package needs), the role, unreachable
     * peers. With several session pods behind one service a random pod answers: a pod that drains (a rollout) is asked
     * again up to {@see MAX_HEALTH_PROBES_FOR_A_SERVING_POD} times so that a serving pod's answer counts; when only
     * draining pods answer, the row says so (its contract version is likely the previous release's). Peers that drain
     * or have just ended after their drain are a note, never a problem; peers the answering pod cannot reach otherwise
     * are ({@see BrowserRendererHealth::missesPeers()}): their sessions' requests through another pod would answer
     * `SESSION_GONE` (`podGone`).
     * @param string $deploymentName
     * @param string $baseUrl
     * @param bool $mustServeSessions
     * @return BrowserRendererDeploymentCheck
     */
    public function checkDeployment(string $deploymentName, string $baseUrl, bool $mustServeSessions): BrowserRendererDeploymentCheck
    {
        $browserRendererHealth = $this->probeHealthPreferringAServingPod($baseUrl);
        $isAnsweredByADrainingPod = $browserRendererHealth->isDraining === true;
        $problems = [];
        if ($browserRendererHealth->httpStatusCode === null) {
            $problems[] = 'no answer (' . ($browserRendererHealth->failureReason ?? 'unreachable') . ')';
        } elseif (!$browserRendererHealth->isReady()) {
            $problems[] = 'not ready (HTTP ' . $browserRendererHealth->httpStatusCode . ', status ' . ($browserRendererHealth->status ?? '?') . ')';
        }
        if ($browserRendererHealth->httpStatusCode !== null && !BrowserRendererContract::isCompatibleContractVersion($browserRendererHealth->contractVersion)) {
            $problems[] = 'contract ' . ($browserRendererHealth->contractVersion ?? 'unknown') . ' of the answering pod does not serve this package (package '
                . BrowserRendererContract::CONTRACT_VERSION . ' needs ' . BrowserRendererContract::MINIMUM_CONTRACT_VERSION . ' or newer within the major)'
                . ($isAnsweredByADrainingPod ? '; the pod drains: likely the previous release, run again after the rollout' : '');
        }
        if ($mustServeSessions && $browserRendererHealth->httpStatusCode !== null && !$browserRendererHealth->servesSessions()) {
            $problems[] = 'role ' . ($browserRendererHealth->role ?? 'unknown') . ' answers no session routes (needs RENDER_ROLE=session or all)';
        }
        if ($browserRendererHealth->missesPeers()) {
            $problems[] = $browserRendererHealth->unreachablePeers === null
                ? 'the answering pod reaches ' . $browserRendererHealth->peersReachable . ' of ' . $browserRendererHealth->peersSeen . ' peers (NetworkPolicy or token on the peer port, or a pod is starting)'
                : 'the answering pod reaches ' . $browserRendererHealth->countLivePeersReachable() . ' of ' . $browserRendererHealth->countLivePeersSeen()
                    . ' live peers; unreachable: ' . implode(', ', $browserRendererHealth->unreachablePeers) . ' (NetworkPolicy or token on the peer port, or a pod is starting)'
                    . ($browserRendererHealth->hasDrainingPeers() ? '; draining (not counted): ' . implode(', ', $browserRendererHealth->drainingPeers) : '');
        }
        $browserRendererDeploymentCheck = new BrowserRendererDeploymentCheck();
        $browserRendererDeploymentCheck->deployment = $deploymentName;
        $browserRendererDeploymentCheck->baseUrl = $baseUrl;
        $browserRendererDeploymentCheck->health = $browserRendererHealth;
        $browserRendererDeploymentCheck->problems = $problems;
        if ($isAnsweredByADrainingPod) {
            $browserRendererDeploymentCheck->addNote('only draining pods answered (' . static::MAX_HEALTH_PROBES_FOR_A_SERVING_POD . ' tries): their contract and peer counts are those of the pods that leave; run again after the rollout');
        }
        if ($browserRendererHealth->hasDrainingPeers() && !$browserRendererHealth->missesPeers()) {
            $browserRendererDeploymentCheck->addNote('reaches ' . $browserRendererHealth->countLivePeersReachable() . ' of ' . $browserRendererHealth->countLivePeersSeen()
                . ' live peers; draining (not counted): ' . implode(', ', $browserRendererHealth->drainingPeers));
        }
        return $browserRendererDeploymentCheck;
    }

    /** @var int How often {@see checkDeployment()} asks a deployment whose answering pod drains */
    public const int MAX_HEALTH_PROBES_FOR_A_SERVING_POD = 3;

    /**
     * The health answer of a pod that does not drain: through a service a random pod answers, and during a rollout that
     * may be an old pod that drains (its contract version and peer counts are the previous release's). Asks up to
     * {@see MAX_HEALTH_PROBES_FOR_A_SERVING_POD} times and returns the first answer of a pod that does not drain, else
     * the last answer. A renderer without the field `draining` counts as not draining.
     * @param string $baseUrl
     * @return BrowserRendererHealth
     */
    public function probeHealthPreferringAServingPod(string $baseUrl): BrowserRendererHealth
    {
        $browserRendererHealth = $this->probeHealth($baseUrl);
        for ($probeNumber = 2; $probeNumber <= static::MAX_HEALTH_PROBES_FOR_A_SERVING_POD && $browserRendererHealth->isDraining === true; $probeNumber++) {
            $browserRendererHealth = $this->probeHealth($baseUrl);
        }
        return $browserRendererHealth;
    }

    /** @var string The setting of the backend's own non-public hosts (exact host names or IP literals, optional port, no wildcards) */
    public const string SETTING_BACKEND_ALLOWED_PRIVATE_HOSTS = 'AI.Browser.renderer.backendAllowedPrivateHosts';

    /** @var string The setting of how long PHP waits for one own-page render */
    public const string SETTING_OWN_PAGE_TIMEOUT_SECONDS = 'AI.Browser.renderer.ownPageTimeoutSeconds';

    /** @var int Default of `AI.Browser.renderer.ownPageTimeoutSeconds`: page load, the value's wait and a tall capture */
    public const int DEFAULT_OWN_PAGE_TIMEOUT_SECONDS = 90;

    /** @var int[] The ports an allowed private host without a port of its own is reached on */
    public const array BACKEND_ALLOWED_PRIVATE_HOST_DEFAULT_PORTS = [80, 443];

    /**
     * The non-public hosts the backend may render its OWN pages on (`AI.Browser.renderer.backendAllowedPrivateHosts`),
     * each in its canonical form: a host name lower case without a trailing dot, an IP literal as `inet_ntop()` writes
     * it, and an explicit port when the entry names one (`host:port`, `[ipv6]:port`). `host` is reached on 80 and 443,
     * `host:port` on that port alone. An entry with a wildcard, a scheme, a path or an invalid port is left out.
     * Honoured only by {@see renderOwnPage()}; every other path (sessions, page tools, downloads) keeps refusing them.
     * @return string[]
     */
    public function getBackendAllowedPrivateHosts(): array
    {
        $configuredHosts = Config::getSetting(static::SETTING_BACKEND_ALLOWED_PRIVATE_HOSTS);
        $allowedHosts = [];
        foreach (is_array($configuredHosts) ? $configuredHosts : [] as $configuredHost) {
            $allowedHost = is_string($configuredHost) ? static::parseAllowedPrivateHostEntry($configuredHost) : null;
            if ($allowedHost !== null) {
                $allowedHosts[] = $allowedHost;
            }
        }
        return array_values(array_unique($allowedHosts));
    }

    /**
     * Whether `$url` is http(s) on one of {@see getBackendAllowedPrivateHosts()}: the exact host (any case, an IP
     * literal in any spelling) on the port of its entry, or on 80 / 443 for an entry without a port.
     * @param string $url
     * @return bool
     */
    public function isBackendAllowedPrivateHost(string $url): bool
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = static::normaliseHost((string)parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        $explicitPort = parse_url($url, PHP_URL_PORT);
        $port = is_int($explicitPort) ? $explicitPort : ($scheme === 'https' ? 443 : 80);
        $matchingEntries = [static::formatAllowedPrivateHostEntry($host, $port)];
        if (in_array($port, static::BACKEND_ALLOWED_PRIVATE_HOST_DEFAULT_PORTS, true)) {
            $matchingEntries[] = static::formatAllowedPrivateHostEntry($host, null);
        }
        return array_intersect($matchingEntries, $this->getBackendAllowedPrivateHosts()) !== [];
    }

    /**
     * One entry of `AI.Browser.renderer.backendAllowedPrivateHosts` in its canonical form, else null: `host`,
     * `host:port`, an IP literal, `[ipv6]:port` (a bare IPv6 literal has no port). The renderer's `RENDER_OWN_PAGE_HOSTS`
     * reads the same forms.
     * @param string $entry
     * @return string|null
     */
    protected static function parseAllowedPrivateHostEntry(string $entry): ?string
    {
        $text = strtolower(trim($entry));
        $port = null;
        if (preg_match('/^\[([^\]]+)\](?::([^:]*))?$/', $text, $bracketedMatch) === 1) {
            $hostText = $bracketedMatch[1];
            $portText = $bracketedMatch[2] ?? null;
            if (filter_var($hostText, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
        } elseif (filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $hostText = $text;
            $portText = null;
        } elseif (preg_match('/^([^:]+)(?::([^:]*))?$/', $text, $hostMatch) === 1) {
            $hostText = $hostMatch[1];
            $portText = $hostMatch[2] ?? null;
        } else {
            return null;
        }
        if ($portText !== null) {
            if (preg_match('/^\d{1,5}$/', $portText) !== 1 || (int)$portText < 1 || (int)$portText > 65535) {
                return null;
            }
            $port = (int)$portText;
        }
        $host = static::normaliseHost($hostText);
        $isHostName = preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) === 1;
        if ($host === '' || (!$isHostName && filter_var($host, FILTER_VALIDATE_IP) === false)) {
            return null;
        }
        return static::formatAllowedPrivateHostEntry($host, $port);
    }

    /** A canonical host with an optional port as an allow-list entry (`host`, `host:port`, `[ipv6]:port`) */
    protected static function formatAllowedPrivateHostEntry(string $host, ?int $port): string
    {
        if ($port === null) {
            return $host;
        }
        return (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
    }

    /** A host lower case, without IPv6 brackets and a trailing dot; an IP literal in its canonical form (`inet_ntop()`) */
    protected static function normaliseHost(string $host): string
    {
        $host = rtrim(trim(strtolower(trim($host)), '[]'), '.');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $packedAddress = inet_pton($host);
            $canonicalAddress = $packedAddress === false ? false : inet_ntop($packedAddress);
            return $canonicalAddress === false ? $host : strtolower($canonicalAddress);
        }
        return $host;
    }

    /**
     * Renders a page of the host's OWN backend (a draft preview) in ONE load: the full-page PNG and, when
     * `readWindowValue` names a property, the value the page writes into it (feature `windowValue`), with the
     * `window.innerWidth` of the capture. For host code only, never for a URL of a conversation, a tool argument or a
     * model: a host of `AI.Browser.renderer.backendAllowedPrivateHosts` is reached only here, with an own-page token
     * ({@see createOwnPageToken()}) the renderer checks against its own `RENDER_OWN_PAGE_HOSTS` (feature
     * `ownPageHosts`); any other host must be public. Never cached (a draft changes between renders).
     *
     * Failure reasons: `INVALID_OPTION`, `CAPABILITY_OFF` (no renderer), `BLOCKED` (a private host not listed),
     * {@see BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE} (the renderer lacks `windowValue` or `ownPageHosts`), the
     * renderer's reasons (`OWN_PAGE_REFUSED`, `TIMEOUT`, …).
     * @param BrowserOwnPageRenderRequest $browserOwnPageRenderRequest
     * @return BrowserPageScreenshot
     * @throws InternalErrorException The own-page token cannot be signed (APP_SECURITY_JWT_SIGNING_KEY missing or shorter than 16 characters)
     */
    public function renderOwnPage(BrowserOwnPageRenderRequest $browserOwnPageRenderRequest): BrowserPageScreenshot
    {
        $pageScreenshot = BrowserPageScreenshot::newInstance();
        if ($browserOwnPageRenderRequest->findInvalidOptionMessage() !== null) {
            $pageScreenshot->failureReason = BrowserRendererContract::REASON_INVALID_OPTION;
            return $pageScreenshot;
        }
        $url = trim((string)$browserOwnPageRenderRequest->url);
        $argusBrowserPageScreenshot = $this->createPageScreenshotLoader();
        $argusBrowserPageScreenshot->prepareCall(
            $this->getBaseUrl(),
            $this->getCallerToken(),
            max(10, (int)(Config::getSetting(static::SETTING_OWN_PAGE_TIMEOUT_SECONDS) ?? static::DEFAULT_OWN_PAGE_TIMEOUT_SECONDS)),
            $this->getExtraHeaders()
        );
        // nothing of a draft is kept: no cache level, no cached answer
        $argusBrowserPageScreenshot->getArgusSettings()->argusLoad->cacheLevel = ArgusCache::CACHELEVEL_NONE;
        if (!$argusBrowserPageScreenshot->isRenderingAvailable()) {
            $pageScreenshot->failureReason = BrowserPageScreenshot::REASON_CAPABILITY_OFF;
            return $pageScreenshot;
        }
        $isOwnPrivateHost = $this->isBackendAllowedPrivateHost($url);
        if (!$isOwnPrivateHost && !$this->isPublicHttpUrl($url)) {
            $pageScreenshot->failureReason = BrowserRendererContract::REASON_BLOCKED;
            return $pageScreenshot;
        }
        if (($isOwnPrivateHost && !$this->hasStatelessFeature(BrowserRendererContract::FEATURE_OWN_PAGE_HOSTS))
            || ($browserOwnPageRenderRequest->readWindowValue !== null && !$this->hasStatelessFeature(BrowserRendererContract::FEATURE_WINDOW_VALUE))
        ) {
            $pageScreenshot->failureReason = BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE;
            return $pageScreenshot;
        }
        $argusBrowserPageScreenshot->url = $url;
        $argusBrowserPageScreenshot->viewportWidth = $browserOwnPageRenderRequest->viewportWidth;
        $argusBrowserPageScreenshot->viewportHeight = $browserOwnPageRenderRequest->viewportHeight;
        $argusBrowserPageScreenshot->fullPage = $browserOwnPageRenderRequest->fullPage;
        $argusBrowserPageScreenshot->isMobile = false;
        $argusBrowserPageScreenshot->maxPageHeight = $browserOwnPageRenderRequest->maxPageHeight;
        $argusBrowserPageScreenshot->domTimeoutSeconds = $browserOwnPageRenderRequest->domTimeoutSeconds;
        $argusBrowserPageScreenshot->minWaitSeconds = $browserOwnPageRenderRequest->minWaitSeconds;
        $argusBrowserPageScreenshot->readWindowValue = $browserOwnPageRenderRequest->readWindowValue;
        $argusBrowserPageScreenshot->readWindowValueTimeoutMilliseconds = $browserOwnPageRenderRequest->readWindowValueTimeoutMilliseconds;
        $argusBrowserPageScreenshot->readWindowValueMaxBytes = $browserOwnPageRenderRequest->readWindowValueMaxBytes;
        $argusBrowserPageScreenshot->setOwnPageToken($isOwnPrivateHost ? $this->createOwnPageToken($url) : null);
        try {
            $this->loadOwnPageScreenshotCall($argusBrowserPageScreenshot);
        } catch (Throwable $throwable) {
            $pageScreenshot->failureReason = $argusBrowserPageScreenshot::findFailureReasonOfTransportError($throwable);
            return $pageScreenshot;
        }
        $pageScreenshot->content = ($argusBrowserPageScreenshot->content ?? '') !== '' ? $argusBrowserPageScreenshot->content : null;
        $pageScreenshot->failureReason = $pageScreenshot->content === null
            ? ($argusBrowserPageScreenshot->failureReason ?? BrowserRendererContract::REASON_FETCH_FAILED)
            : null;
        $pageScreenshot->finalUrl = $argusBrowserPageScreenshot->finalUrl;
        $pageScreenshot->title = $argusBrowserPageScreenshot->title;
        $pageScreenshot->pageHttpStatusCode = $argusBrowserPageScreenshot->pageHttpStatusCode;
        $pageScreenshot->windowValueJson = $argusBrowserPageScreenshot->windowValueJson;
        $pageScreenshot->windowValueReason = $argusBrowserPageScreenshot->windowValueReason;
        $pageScreenshot->viewportInnerWidth = $argusBrowserPageScreenshot->viewportInnerWidth;
        $pageScreenshot->devicePixelRatio = $argusBrowserPageScreenshot->devicePixelRatio;
        // the image is what the renderer sends: a PNG by its magic bytes, else nothing
        $imageBlob = $pageScreenshot->getImageBlob();
        if ($pageScreenshot->content !== null && ($imageBlob === null || RasterImageDecoder::detectFormat($imageBlob) !== RasterImageDecoder::FORMAT_PNG)) {
            $pageScreenshot->content = null;
            $pageScreenshot->failureReason = BrowserPageScreenshot::REASON_UNSUPPORTED_TYPE;
        }
        return $pageScreenshot;
    }

    /**
     * The own-page token of one URL: a `JWTPayload` purpose token ({@see BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE},
     * claim `url`, {@see BrowserRendererContract::OWN_PAGE_TOKEN_SECONDS} seconds). The renderer verifies it with the
     * purpose's derived key (`RENDER_OWN_PAGE_TOKEN_KEY`) and opens the URL's host only when its own list names it.
     * @param string $url
     * @return string
     * @throws InternalErrorException APP_SECURITY_JWT_SIGNING_KEY missing or shorter than 16 characters
     */
    protected function createOwnPageToken(string $url): string
    {
        return JWTPayload::createJWTFromParameters(['url' => $url], BrowserRendererContract::OWN_PAGE_TOKEN_SECONDS, purpose: BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE);
    }

    /** The call of an own-page render: never cached (a draft changes between renders) */
    protected function loadOwnPageScreenshotCall(ArgusBrowserPageScreenshot $argusBrowserPageScreenshot): void
    {
        $argusBrowserPageScreenshot->argusLoad(useArgusEntityCache: false, useApiACallCache: false);
    }

    /**
     * An http(s) URL whose host resolves only to public addresses.
     * @param string $url
     * @return bool
     */
    public function isPublicHttpUrl(string $url): bool
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        return PublicUrlGuard::classifyHost($url) === PublicUrlGuard::HOST_PUBLIC;
    }

    /** Whether a stateless renderer deployment is configured (`AI.Browser.renderer.endpoint` / `endpointEnv`) */
    public function isStatelessEndpointConfigured(): bool
    {
        return $this->getBaseUrl() !== null;
    }

    /**
     * Whether the page tools can render: the page screenshot call says so
     * ({@see ArgusBrowserPageScreenshot::isRenderingAvailable()}; by default a stateless endpoint is configured, an
     * application's same-path subclass of the call decides by its own configuration).
     */
    public function isPageRenderingAvailable(): bool
    {
        return $this->createPageScreenshotLoader()->isRenderingAvailable();
    }

    /**
     * The page screenshot call, prepared with the configured stateless deployment, the caller token and the timeout
     * (`AI.Browser.renderer.screenshotTimeoutSeconds`); null when page rendering is not available.
     * @return ArgusBrowserPageScreenshot|null
     */
    public function createPageScreenshotCall(): ?ArgusBrowserPageScreenshot
    {
        $argusBrowserPageScreenshot = $this->createPageScreenshotLoader();
        if (!$argusBrowserPageScreenshot->isRenderingAvailable()) {
            return null;
        }
        $argusBrowserPageScreenshot->prepareCall(
            $this->getBaseUrl(),
            $this->getCallerToken(),
            max(5, (int)(Config::get('AI.Browser.renderer.screenshotTimeoutSeconds') ?? static::DEFAULT_SCREENSHOT_TIMEOUT_SECONDS)),
            $this->getExtraHeaders()
        );
        return $argusBrowserPageScreenshot;
    }

    /**
     * A new page screenshot call: an application's same-path subclass of {@see ArgusBrowserPageScreenshot} when there
     * is one (`newInstance()`), the package's class otherwise.
     */
    protected function createPageScreenshotLoader(): ArgusBrowserPageScreenshot
    {
        return ArgusBrowserPageScreenshot::newInstance();
    }

    protected function createSessionAnswerCall(): ArgusBrowserSessionAnswer
    {
        return new ArgusBrowserSessionAnswer();
    }

    protected function createHealthProbe(): ArgusBrowserRendererHealth
    {
        return new ArgusBrowserRendererHealth();
    }

    protected function readConfiguredUrl(string $envKey, string $urlKey): ?string
    {
        $envName = Config::get('AI.Browser.renderer.' . $envKey);
        $url = is_string($envName) && $envName !== '' ? $this->readEnv($envName) : '';
        if ($url === '') {
            $configuredUrl = Config::get('AI.Browser.renderer.' . $urlKey);
            $url = is_string($configuredUrl) ? $configuredUrl : '';
        }
        $url = trim($url);
        return preg_match('~^https?://~i', $url) === 1 ? rtrim($url, '/') : null;
    }

    /**
     * An environment variable as text: the framework's env (Dotenv), else the process environment; '' when unset.
     * @param string $envName
     * @return string
     */
    protected function readEnv(string $envName): string
    {
        $value = Config::getEnv($envName);
        if ($value === null || $value === false || $value === '') {
            $value = getenv($envName);
        }
        return is_scalar($value) && $value !== false ? trim((string)$value) : '';
    }
}
