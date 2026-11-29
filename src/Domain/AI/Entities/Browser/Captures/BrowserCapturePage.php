<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The facts of a captured page (every text is third-party content)
 */
class BrowserCapturePage extends ValueObject
{
    public ?string $url = null;

    public ?int $statusCode = null;

    public ?string $title = null;

    public ?string $language = null;

    public ?string $canonical = null;

    public ?string $description = null;

    public ?BrowserCaptureHeadings $headings = null;

    public ?BrowserCaptureMetaTags $openGraphTags = null;

    /** @var string[] The schema.org types of the page's JSON-LD */
    public array $jsonLdTypes = [];

    public ?BrowserCaptureLinks $links = null;

    public ?int $wordCount = null;
}
