<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchedFile;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;

/** One scripted fetch outcome of the download renderer */
class ScriptedFetch
{
    public string $reason = BrowserRendererContract::REASON_OK;

    public string $bytes = '';

    public bool $isComplete = true;

    public ?string $contentType = null;

    public ?int $totalSize = null;

    public ?int $statusCode = null;

    public ?string $interruption = null;

    public ?string $finalUrl = null;

    public static function whole(string $bytes, ?string $contentType = null): static
    {
        $scriptedFetch = new static();
        $scriptedFetch->bytes = $bytes;
        $scriptedFetch->contentType = $contentType;
        return $scriptedFetch;
    }

    /** A stream the time slice cut: the first bytes arrived, the rest follows in the next run */
    public static function cut(string $bytes, int $totalSize): static
    {
        $scriptedFetch = new static();
        $scriptedFetch->bytes = $bytes;
        $scriptedFetch->isComplete = false;
        $scriptedFetch->totalSize = $totalSize;
        return $scriptedFetch;
    }

    /** A dropped connection after some bytes (a worker crash looks the same to the next run) */
    public static function dropped(string $bytes): static
    {
        $scriptedFetch = new static();
        $scriptedFetch->reason = BrowserFetchedFile::REASON_TRANSPORT_FAILED;
        $scriptedFetch->bytes = $bytes;
        $scriptedFetch->interruption = 'connection reset';
        return $scriptedFetch;
    }

    public static function failed(?string $reason, int $statusCode): static
    {
        $scriptedFetch = new static();
        $scriptedFetch->reason = $reason ?? BrowserRendererContract::REASON_HTTP_ERROR;
        $scriptedFetch->statusCode = $statusCode;
        return $scriptedFetch;
    }
}
