<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A link of a captured page: target without fragment, its text, whether it stays on the page's host
 */
class BrowserCaptureLink extends ValueObject
{
    public ?string $url = null;

    /** @var string|null The link text (third-party text, ≤ 200 characters) */
    public ?string $text = null;

    /** @var bool Same host as the page (`www.` ignored) */
    public bool $isInternal = false;

    public ?string $rel = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->url);
    }
}
