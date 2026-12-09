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

    /**
     * @var string|null A file job: the browser session's page that showed or linked the files of {@see $refererSourceUrls}
     *      (http(s), without fragment); their fetch sends it as Referer as Chrome would (the renderer keeps only the
     *      origin for another host), so a site's hotlink check lets the fetch through. Never cookies.
     */
    public ?string $refererPageUrl = null;

    /** @var string[] A file job: the addresses the session page showed or linked (they get {@see $refererPageUrl} as Referer) */
    public array $refererSourceUrls = [];

    /** The Referer page of a file's address: {@see $refererPageUrl} when the session page showed or linked it, else null */
    public function findRefererPageUrlOfSourceUrl(?string $sourceUrl): ?string
    {
        if ($sourceUrl === null || $this->refererPageUrl === null) {
            return null;
        }
        return in_array($sourceUrl, $this->refererSourceUrls, true) ? $this->refererPageUrl : null;
    }
}
