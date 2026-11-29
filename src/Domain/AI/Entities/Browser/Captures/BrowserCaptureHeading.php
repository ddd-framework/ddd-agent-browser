<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A heading of a captured page (third-party text)
 */
class BrowserCaptureHeading extends ValueObject
{
    /** @var int|null 1 to 6 */
    public ?int $level = null;

    public ?string $text = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
