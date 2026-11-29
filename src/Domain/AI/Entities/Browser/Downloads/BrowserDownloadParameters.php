<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\ValueObject;

/** What the operator asked a download job for; site limits only when the operator named them (no defaults) */
class BrowserDownloadParameters extends ValueObject
{
    /** @var string[] The URLs of a page or file job beyond the first */
    public array $urls = [];

    /** @var string[] The parts each page keeps (`text`, `html`, `images`, `screenshots`, `logo`, `stylesheets`, `fonts`, `media`, `all`) */
    public array $parts = [];

    /** @var string `content` or `all` pictures */
    public string $imageSelection = 'content';

    /** @var string `desktop` or `mobile` */
    public string $device = 'desktop';

    /** @var string|null A site: only pages whose path starts with this */
    public ?string $pathPrefix = null;

    /** @var int|null A site: the operator's page count; null = until the site is done */
    public ?int $maxPages = null;

    /** @var int|null A site: the operator's link depth; null = no limit */
    public ?int $maxDepth = null;
}
