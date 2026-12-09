<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFilesToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFiles;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\SvgSanitizer;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\Attribute\Required;
use Throwable;

/**
 * Hands files to the host's {@see BrowserFileSink} and reads the type of foreign bytes (the type a server claimed is
 * never used).
 */
class BrowserFileSinksService extends Service
{
    /** @var string The setting of the folder the files of sites go under (`<root>/<domain>`) */
    public const string WEB_ROOT_FOLDER_SETTING = 'AI.Browser.downloads.rootFolder';

    /** @var string The web root folder without the setting */
    public const string DEFAULT_WEB_ROOT_FOLDER = 'web';

    /** @var int The most segments the web root folder has (`.agent/web`) */
    public const int MAX_WEB_ROOT_FOLDER_SEGMENTS = 2;

    /**
     * @var string One segment of the web root folder: letters, digits, dot, dash, underscore, at most 120 characters; a
     *      leading dot is allowed (a hidden system folder such as `.agent`), a trailing dot is not (`web.`: drives and
     *      file systems strip or refuse it), nor are `.` and `..`
     */
    public const string WEB_ROOT_FOLDER_SEGMENT_PATTERN = '/^\.?[\p{L}\p{N}_-](?:[\p{L}\p{N}._-]{0,117}[\p{L}\p{N}_-])?$/u';

    /** @var iterable<BrowserFileSink> */
    protected iterable $fileSinks = [];

    /** @param iterable<BrowserFileSink> $fileSinks */
    #[Required]
    public function setFileSinks(
        #[AutowireIterator(BrowserFileSink::TAG)]
        iterable $fileSinks
    ): void {
        $this->fileSinks = $fileSinks;
    }

    public function findFileSink(): ?BrowserFileSink
    {
        foreach ($this->fileSinks as $browserFileSink) {
            return $browserFileSink;
        }
        return null;
    }

    public function hasFileSink(): bool
    {
        return $this->findFileSink() !== null;
    }

    /**
     * Stores the file through the host's sink; a missing sink or a throwing sink is a refusal.
     * @param BrowserFileToStore $browserFileToStore
     * @param BrowserFileSinkContext $browserFileSinkContext
     * @return BrowserStoredFile
     */
    public function storeFile(BrowserFileToStore $browserFileToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFile
    {
        $browserFileSink = $this->findFileSink();
        if ($browserFileSink === null) {
            return BrowserStoredFile::refused('no file sink is set up');
        }
        $svgRefusalReason = $this->sanitizeUntrustedSvg($browserFileToStore);
        if ($svgRefusalReason !== null) {
            return BrowserStoredFile::refused($svgRefusalReason);
        }
        try {
            return $browserFileSink->storeFile($browserFileToStore, $browserFileSinkContext);
        } catch (Throwable $throwable) {
            $this->logFileSinkFailure($throwable);
            return BrowserStoredFile::refused('the file could not be stored');
        }
    }

    /** @var string The type of an SVG ({@see detectContentType()}) */
    public const string SVG_CONTENT_TYPE = 'image/svg+xml';

    /**
     * A foreign SVG goes to the sink only as Core's clean copy ({@see SvgSanitizer::sanitize()}: no scripts, handlers,
     * foreign references, entities or `@import`), whichever way it came (a page's file, a saved asset in the form `svg`,
     * an inline SVG of a snapshot, a logo); the hash is then the clean copy's. Null when the file is no foreign SVG or was
     * cleaned, else why it is refused (too large, not parsable, no SVG root, a DOCTYPE with entities).
     */
    public function sanitizeUntrustedSvg(BrowserFileToStore $browserFileToStore): ?string
    {
        if (!$browserFileToStore->isUntrusted || UntrustedContentHeaders::normalizeContentType((string)$browserFileToStore->contentType) !== static::SVG_CONTENT_TYPE) {
            return null;
        }
        try {
            $cleanSvg = SvgSanitizer::sanitize($browserFileToStore->getBytes());
        } catch (UntrustedContentException $untrustedContentException) {
            return 'the SVG was refused by the SVG sanitiser: ' . mb_substr($untrustedContentException->getMessage(), 0, 200);
        }
        $browserFileToStore->setBytes($cleanSvg);
        $browserFileToStore->sha256 = null;
        return null;
    }

    /**
     * The files the drive holds already under the hashes of the given files; empty without a sink or when the sink
     * fails (the files are then fetched and stored, the drive deduplicates their bytes itself).
     * @param BrowserFilesToStore $browserFilesToStore
     * @param BrowserFileSinkContext $browserFileSinkContext
     * @return BrowserStoredFiles
     */
    public function findStoredFiles(BrowserFilesToStore $browserFilesToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles
    {
        $browserFileSink = $this->findFileSink();
        if ($browserFileSink === null || $browserFilesToStore->count() === 0) {
            return new BrowserStoredFiles();
        }
        try {
            return $browserFileSink->findStoredFiles($browserFilesToStore, $browserFileSinkContext);
        } catch (Throwable $throwable) {
            $this->logFileSinkFailure($throwable);
            return new BrowserStoredFiles();
        }
    }

    /**
     * The current state of stored files by path (the drive's scan decides later); empty without a sink or when the
     * sink fails (the rows keep their state and are asked again later).
     */
    public function findFileStates(BrowserStoredFiles $browserStoredFiles, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles
    {
        $browserFileSink = $this->findFileSink();
        if ($browserFileSink === null || $browserStoredFiles->count() === 0) {
            return new BrowserStoredFiles();
        }
        try {
            return $browserFileSink->findFileStates($browserStoredFiles, $browserFileSinkContext);
        } catch (Throwable $throwable) {
            $this->logFileSinkFailure($throwable);
            return new BrowserStoredFiles();
        }
    }

    /**
     * The folder of one downloaded page below its site folder: the path of the page's final URL, segments joined
     * with `-`, the start page `index`; a query adds `-q<8 hex of its hash>`. Lower case, letters, digits and `-`,
     * at most 120 characters (a longer path keeps its start and a hash).
     * @param string $pageUrl
     * @return string e.g. `produkte-trekkingrad-tour-7`
     */
    public function buildPageSlug(string $pageUrl): string
    {
        $path = (string)parse_url($pageUrl, PHP_URL_PATH);
        $segments = [];
        foreach (explode('/', rawurldecode($path)) as $segment) {
            if ($segment !== '') {
                $segments[] = $segment;
            }
        }
        $slug = strtolower(implode('-', $segments));
        $slug = strtr($slug, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        $slug = $slug === '' ? 'index' : $slug;
        $query = (string)parse_url($pageUrl, PHP_URL_QUERY);
        if ($query !== '') {
            $slug .= '-q' . substr(hash('sha256', $query), 0, 8);
        }
        if (strlen($slug) > 120) {
            $slug = rtrim(substr($slug, 0, 110), '-') . '-' . substr(hash('sha256', $slug), 0, 8);
        }
        return $slug;
    }

    /**
     * The name of a file of a site in `assets/`: its name with the first eight hex digits of its SHA-256 before the
     * extension (`tour7-1600-3fa2b9c1.jpg`), so equal bytes are one file and new bytes under a known name a second one.
     * @param string|null $fileName
     * @param string $sha256
     * @param string $fallbackFileName
     * @return string
     */
    public function buildAssetFileName(?string $fileName, string $sha256, string $fallbackFileName): string
    {
        $safeName = $this->sanitizeFileName($fileName, $fallbackFileName);
        $extensionPosition = strrpos($safeName, '.');
        $stem = $extensionPosition !== false && $extensionPosition > 0 ? substr($safeName, 0, $extensionPosition) : $safeName;
        $extension = $extensionPosition !== false && $extensionPosition > 0 ? substr($safeName, $extensionPosition) : '';
        return mb_substr($stem, 0, 100) . '-' . substr($sha256, 0, 8) . $extension;
    }

    /** A sink that throws refuses the file; the reason goes to the log, never to the model */
    protected function logFileSinkFailure(Throwable $throwable): void
    {
        $reason = $throwable::class . ': ' . mb_substr($throwable->getMessage(), 0, 300);
        try {
            DDDService::instance()->getLogger()->warning('[Browser] file sink failed', ['reason' => $reason]);
        } catch (Throwable) {
            error_log('[Browser] file sink failed: ' . $reason);
        }
    }

    /**
     * The type of foreign bytes read from the bytes: raster images by their magic bytes, SVG and stylesheets by their
     * text, fonts by their signature, anything else as libmagic sees it. Never the claimed type.
     * @param string $bytes
     * @param string|null $claimedMimeType used only to tell a stylesheet from other plain text
     * @return string
     */
    public function detectContentType(string $bytes, ?string $claimedMimeType = null): string
    {
        $rasterMimeType = RasterImageDecoder::detectMimeType($bytes);
        if ($rasterMimeType !== null) {
            return $rasterMimeType;
        }
        $head = substr($bytes, 0, 4);
        if ($head === 'wOF2') {
            return 'font/woff2';
        }
        if ($head === 'wOFF') {
            return 'font/woff';
        }
        if ($head === "\x00\x01\x00\x00" || $head === 'OTTO' || $head === 'true') {
            return $head === 'OTTO' ? 'font/otf' : 'font/ttf';
        }
        $textHead = ltrim(substr($bytes, 0, 2048));
        if (preg_match('/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]/is', $textHead) === 1) {
            return 'image/svg+xml';
        }
        $detectedMimeType = RasterImageDecoder::describeContentType($bytes);
        if ($detectedMimeType === 'text/plain' && UntrustedContentHeaders::normalizeContentType((string)$claimedMimeType) === 'text/css') {
            return 'text/css';
        }
        return $detectedMimeType === 'empty' || $detectedMimeType === 'unknown' ? 'application/octet-stream' : $detectedMimeType;
    }

    /**
     * The folder of files taken from a site: `<web root>/<domain>` (host without `www.`, lower case; the root from
     * {@see getWebRootFolder()}, `web` by default); `<web root>/unknown-site` when the page has no host.
     * @param string|null $pageUrl
     * @return string
     * @throws InternalErrorException When the configured web root folder is invalid
     */
    public function buildWebFolder(?string $pageUrl): string
    {
        $host = strtolower((string)parse_url((string)$pageUrl, PHP_URL_HOST));
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $host = trim((string)preg_replace('/[^a-z0-9.-]+/', '-', $host), '.-');
        return $this->getWebRootFolder() . '/' . ($host !== '' ? $host : 'unknown-site');
    }

    /**
     * The folder the files of sites go under: `AI.Browser.downloads.rootFolder` (default `web`; e.g. `.agent/web`, a
     * hidden system folder of the drive). Every answer and the folder of every download names it; nothing builds
     * `web/` itself.
     * @throws InternalErrorException When the setting is no valid folder ({@see findInvalidWebRootFolderReason()}) or no
     *         string
     */
    public function getWebRootFolder(): string
    {
        $configuredRootFolder = $this->findConfiguredWebRootFolder();
        if ($configuredRootFolder === null || trim($configuredRootFolder) === '') {
            return static::DEFAULT_WEB_ROOT_FOLDER;
        }
        $invalidReason = static::findInvalidWebRootFolderReason($configuredRootFolder);
        if ($invalidReason !== null) {
            throw new InternalErrorException(static::WEB_ROOT_FOLDER_SETTING . ' "' . mb_substr($configuredRootFolder, 0, 200) . '" is no valid folder: ' . $invalidReason . '.');
        }
        return $configuredRootFolder;
    }

    /**
     * Why a web root folder is invalid, or null: a relative path of at most {@see MAX_WEB_ROOT_FOLDER_SEGMENTS} segments,
     * no leading or trailing slash, no empty segment, no `.` or `..`, each segment a plain drive name
     * ({@see WEB_ROOT_FOLDER_SEGMENT_PATTERN}; a leading dot is allowed)
     */
    public static function findInvalidWebRootFolderReason(string $rootFolder): ?string
    {
        if ($rootFolder === '' || str_starts_with($rootFolder, '/') || str_ends_with($rootFolder, '/') || str_contains($rootFolder, '\\')) {
            return 'a relative path without a leading or trailing slash';
        }
        $segments = explode('/', $rootFolder);
        if (count($segments) > static::MAX_WEB_ROOT_FOLDER_SEGMENTS) {
            return 'at most ' . static::MAX_WEB_ROOT_FOLDER_SEGMENTS . ' segments';
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return 'no empty segment, "." or ".."';
            }
            if (preg_match(static::WEB_ROOT_FOLDER_SEGMENT_PATTERN, $segment) !== 1) {
                return 'each segment of letters, digits, ".", "-" and "_" (a leading dot allowed, no trailing dot), at most 120 characters';
            }
        }
        return null;
    }

    /**
     * The configured web root folder as the setting holds it; null without one (a test or a host subclass may answer its
     * own)
     * @throws InternalErrorException When the setting holds a value that is no string (an array, a number, a bool)
     */
    protected function findConfiguredWebRootFolder(): ?string
    {
        $configuredRootFolder = $this->readWebRootFolderSetting();
        if ($configuredRootFolder === null || is_string($configuredRootFolder)) {
            return $configuredRootFolder;
        }
        throw new InternalErrorException(static::WEB_ROOT_FOLDER_SETTING . ' is no valid folder: a string (a relative path such as web or .agent/web), not ' . get_debug_type($configuredRootFolder) . '.');
    }

    /** The raw value of the setting {@see WEB_ROOT_FOLDER_SETTING}, whatever its type (checked by {@see findConfiguredWebRootFolder()}) */
    protected function readWebRootFolderSetting(): mixed
    {
        return Config::get(static::WEB_ROOT_FOLDER_SETTING);
    }

    /**
     * A file name safe for any store: the last path segment of the given name, letters, digits, dot, dash and underscore.
     * @param string|null $fileName
     * @param string $fallbackFileName
     * @return string
     */
    public function sanitizeFileName(?string $fileName, string $fallbackFileName): string
    {
        $baseName = basename(str_replace('\\', '/', (string)$fileName));
        $safeName = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $baseName), '.-');
        return $safeName === '' ? $fallbackFileName : mb_substr($safeName, 0, 120);
    }
}
