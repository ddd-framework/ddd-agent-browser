<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A download a click (or a navigation) started (`downloads[]` of `act` and `navigate`): stored in the session's capture
 * store (`captureId`, `fileId`; PHP takes the bytes with `files`), or refused with the reason. `name` and
 * `suggestedFilename` come from the site.
 */
class BrowserClickDownload extends ValueObject
{
    public const string STATE_STORED = 'stored';
    public const string STATE_REFUSED = 'refused';

    /** @var string The refusal of a session opened without `acceptClickDownloads` */
    public const string REASON_CLICK_DOWNLOADS_OFF = 'CLICK_DOWNLOADS_OFF';

    /** @var string The refusal of a renderer that cannot watch a download's size while it arrives (fails closed) */
    public const string REASON_SIZE_UNWATCHABLE = 'SIZE_UNWATCHABLE';

    public ?string $tab = null;

    /** @var string|null `stored` or `refused` */
    public ?string $state = null;

    public ?string $captureId = null;

    public ?string $fileId = null;

    public ?string $name = null;

    public ?int $size = null;

    public ?string $sha256 = null;

    /** @var string|null The final address of the download */
    public ?string $url = null;

    public ?string $suggestedFilename = null;

    /** @var string|null `CLICK_DOWNLOADS_OFF`, `BLOCKED`, `UNRESOLVABLE`, `TLS_INVALID`, `TOO_LARGE`, `SESSION_DOWNLOAD_LIMIT`, `CAPTURE_STORE_FULL`, `TIMEOUT`, `FAILED`, `SIZE_UNWATCHABLE` */
    public ?string $reason = null;

    public ?string $message = null;

    public function isStored(): bool
    {
        return $this->state === self::STATE_STORED && $this->captureId !== null && $this->fileId !== null;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
