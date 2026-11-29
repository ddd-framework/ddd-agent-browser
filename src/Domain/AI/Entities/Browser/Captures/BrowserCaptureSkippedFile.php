<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A file the renderer did not deliver, with the reason (`CAPTURE_STORE_FULL`, `NOT_BUFFERED`, `FETCH_FAILED`, …)
 */
class BrowserCaptureSkippedFile extends ValueObject
{
    public ?string $role = null;

    public ?string $name = null;

    public ?string $sourceUrl = null;

    public ?string $reason = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
