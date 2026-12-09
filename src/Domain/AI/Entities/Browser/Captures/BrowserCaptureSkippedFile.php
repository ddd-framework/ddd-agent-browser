<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserLogoCandidates;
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

    /** @var string|null `pageSnapshot`: the path the file would have had in the folder */
    public ?string $path = null;

    /** @var string|null `saveAssets`: the asset id or ref asked for */
    public ?string $assetId = null;

    /** @var int|null Bytes, when the renderer knows them */
    public ?int $size = null;

    /** @var string|null The renderer's message for the reason */
    public ?string $message = null;

    /** @var BrowserLogoCandidates|null A logo skipped `UNSURE`: the candidates of the ranking, best first */
    public ?BrowserLogoCandidates $logoCandidates = null;

    /** Whether this is the logo the renderer left out because no candidate is clearly ahead */
    public function isUnsureLogo(): bool
    {
        return $this->reason === BrowserRendererContract::SKIP_REASON_UNSURE;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
