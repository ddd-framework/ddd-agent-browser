<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One Open Graph tag of a captured page (`og:title` → value; third-party text)
 */
class BrowserCaptureMetaTag extends ValueObject
{
    public ?string $name = null;

    public ?string $value = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
