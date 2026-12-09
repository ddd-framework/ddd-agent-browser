<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Files;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What the host's file sink stored: the path the agent can use, or why it did not. A download's file is `stored`, a
 * `duplicate` of bytes the folder holds already (the path of that file), `scanPending` (stored, the malware scan has
 * not decided yet: locked until it is clean), `locked` (stored, too large for the malware scan: unreadable until a
 * scan with a higher limit releases it), `quarantined` (a virus find: kept unreadable) or `failed`; a refusal of the older export path is `refused`.
 */
class BrowserStoredFile extends ValueObject
{
    public const string STATE_STORED = 'stored';
    public const string STATE_DUPLICATE = 'duplicate';
    public const string STATE_SCAN_PENDING = 'scanPending';
    public const string STATE_LOCKED = 'locked';
    public const string STATE_QUARANTINED = 'quarantined';
    public const string STATE_FAILED = 'failed';
    public const string STATE_REFUSED = 'refused';

    /** @var string|null One of the STATE_ constants; null on a sink that does not set it (stored when `path` is set) */
    public ?string $state = null;

    /** @var string|null SHA-256 hex of the stored bytes */
    public ?string $sha256 = null;

    /** @var string|null The path in the workspace (or the host's own reference); null when refused */
    public ?string $path = null;

    /**
     * @var string|null The file's reference in the drive (`drive/812`), when the sink knows one: every answer names it
     *      beside the path, and the agent's file tools (viewImages, showImages, copyFiles) take it as it is
     */
    public ?string $reference = null;

    public ?string $contentType = null;

    public ?int $sizeBytes = null;

    /** @var string|null Why the sink refused the file (executable content, malware, type not allowed) */
    public ?string $refusalReason = null;

    public function isStored(): bool
    {
        return $this->path !== null && $this->refusalReason === null;
    }

    public function getState(): string
    {
        return $this->state ?? ($this->isStored() ? self::STATE_STORED : self::STATE_REFUSED);
    }

    public static function refused(string $refusalReason, string $state = self::STATE_REFUSED): static
    {
        $browserStoredFile = new static();
        $browserStoredFile->refusalReason = $refusalReason;
        $browserStoredFile->state = $state;
        return $browserStoredFile;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
