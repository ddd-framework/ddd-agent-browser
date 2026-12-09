<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\PageText;

use DDD\Domain\AI\Entities\WebSearch\WebPageMarkdown;
use DDD\Domain\Base\Entities\ValueObject;

/**
 * One read of a page over HTTP: its markdown, and whether it was a document (a PDF read as text), which the browser
 * would only show in its viewer and is never read again there.
 */
class BrowserHttpPageRead extends ValueObject
{
    public WebPageMarkdown $webPageMarkdown;

    /** @var bool Whether the address answered a document (PDF) */
    public bool $isDocument = false;

    public static function of(WebPageMarkdown $webPageMarkdown, bool $isDocument = false): static
    {
        $browserHttpPageRead = new static();
        $browserHttpPageRead->webPageMarkdown = $webPageMarkdown;
        $browserHttpPageRead->isDocument = $isDocument;
        return $browserHttpPageRead;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
