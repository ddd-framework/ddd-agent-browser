<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Files;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A file that leaves the browser (an exported asset, a design token file, a downloaded page or file), handed to the
 * host's file sink. The bytes are foreign: the sink writes them like an operator's upload (type from the bytes,
 * malware scan) and stores them as untrusted with their origin. The bytes are in memory ({@see setBytes()}) or, for a
 * download of any size, in a local file ({@see setSourceFilePath()}) the sink streams from.
 */
class BrowserFileToStore extends ValueObject
{
    /** @var string|null A file name without a path (already sanitised; the sink may still rename it) */
    public ?string $fileName = null;

    /**
     * @var string|null The folder the file belongs in, relative to the workspace: `<web root>/<domain>` for everything taken
     *      from one site (design-tokens.json and the assets side by side, so the token file's logo paths resolve)
     */
    public ?string $targetFolder = null;

    /** @var string|null The type read from the bytes (never the type a server claimed) */
    public ?string $contentType = null;

    /** @var string|null `design-tokens`, `stylesheets`, `logo`, `screenshots`, `fonts`; a download: `download` */
    public ?string $kind = null;

    /** @var string|null A download: the file's role on the page (`image`, `background`, `logo`, `html`, `media`, …) */
    public ?string $role = null;

    /** @var string|null SHA-256 hex of the bytes (the sink's dedupe key) */
    public ?string $sha256 = null;

    /** @var string[] Every URL the same bytes came from */
    public array $sourceUrls = [];

    /** @var string|null When the bytes were fetched (ISO 8601) */
    public ?string $fetchedAt = null;

    /** @var string|null A tag the sink puts on the file (`web-download`) */
    public ?string $tag = null;

    /** @var string|null The URL the bytes came from; null for a file this package composed (design tokens) */
    public ?string $sourceUrl = null;

    /** @var string|null The page the session showed when the file was made */
    public ?string $pageUrl = null;

    /** @var bool Whether the bytes come from a third party (always, except a file this package composed) */
    public bool $isUntrusted = true;

    /** @var string|null The bytes */
    protected ?string $bytes = null;

    /** @var string|null A local file with the bytes (a download of any size) */
    protected ?string $sourceFilePath = null;

    /** The tag of every downloaded file */
    public const string TAG_WEB_DOWNLOAD = 'web-download';

    public function setBytes(string $bytes): void
    {
        $this->bytes = $bytes;
        $this->sourceFilePath = null;
    }

    public function setSourceFilePath(string $sourceFilePath): void
    {
        $this->sourceFilePath = $sourceFilePath;
        $this->bytes = null;
    }

    public function getSourceFilePath(): ?string
    {
        return $this->sourceFilePath;
    }

    public function hasSourceFile(): bool
    {
        return $this->sourceFilePath !== null;
    }

    /**
     * The bytes in memory; for a file source its whole content (a sink streams large files from
     * {@see getSourceFilePath()} instead).
     */
    public function getBytes(): string
    {
        if ($this->sourceFilePath !== null) {
            return (string)file_get_contents($this->sourceFilePath);
        }
        return (string)$this->bytes;
    }

    /** The first bytes, for the type detection (never the whole file) */
    public function getHeadBytes(int $length = 8192): string
    {
        if ($this->sourceFilePath !== null) {
            $fileHandle = fopen($this->sourceFilePath, 'rb');
            if ($fileHandle === false) {
                return '';
            }
            $head = (string)fread($fileHandle, max(1, $length));
            fclose($fileHandle);
            return $head;
        }
        return substr((string)$this->bytes, 0, $length);
    }

    public function getSizeBytes(): int
    {
        if ($this->sourceFilePath !== null) {
            clearstatcache(true, $this->sourceFilePath);
            return (int)filesize($this->sourceFilePath);
        }
        return strlen((string)$this->bytes);
    }

    /** The SHA-256 of the bytes: the given one, else computed (a file without loading it) */
    public function getOrComputeSha256(): string
    {
        if ($this->sha256 !== null && preg_match('/^[0-9a-f]{64}$/', $this->sha256) === 1) {
            return $this->sha256;
        }
        $this->sha256 = $this->sourceFilePath !== null ? (string)hash_file('sha256', $this->sourceFilePath) : hash('sha256', (string)$this->bytes);
        return $this->sha256;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
