<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One asset of the session's page as the renderer lists it (`assets`): its id (`a3`, valid for the tab's page until
 * the next navigation), kind, region, address, type and size. Every string comes from the page (third-party content).
 */
class BrowserPageAsset extends ValueObject
{
    /** @var string|null The asset id (`a3`) */
    public ?string $id = null;

    /** @var string|null `image`, `background`, `svg`, `icon`, `stylesheet`, `font`, `media`, `document`, `data` */
    public ?string $kind = null;

    /** @var string|null `header`, `nav`, `footer`, `aside`, `main`, `top`, `page`; null for a file without an element */
    public ?string $region = null;

    public ?string $url = null;

    /** @var string|null The type the server claimed (a hint) */
    public ?string $mimeType = null;

    /** @var int|null Bytes as the page loaded them; null when unknown */
    public ?int $size = null;

    public ?int $status = null;

    /** @var int|null Rendered width (CSS pixels) */
    public ?int $width = null;

    public ?int $height = null;

    public ?int $naturalWidth = null;

    public ?int $naturalHeight = null;

    public ?string $alt = null;

    /** @var string|null The element's ref in the newest snapshot, when it has one */
    public ?string $ref = null;

    /** @var bool Whether the tab's network buffer holds the bytes (a save as `source` needs them) */
    public bool $isBuffered = false;

    /** @var string|null The largest `srcset` candidate when it differs from `url` */
    public ?string $largestUrl = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)($this->id ?? spl_object_id($this)));
    }
}
