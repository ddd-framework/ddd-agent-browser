<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Integration\Support;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;

/**
 * {@see BrowserDownloadsService} on the real database without a worker and without a renderer: a queued worker run is
 * recorded instead of dispatched, and closing the renderer session does nothing.
 */
class BrowserDownloadsServiceWithoutWorker extends BrowserDownloadsService
{
    /** @var int[] The ids of the downloads whose worker run was queued */
    public array $queuedDownloadIds = [];

    public function queueJob(BrowserDownload $browserDownload, int $waitSeconds = 0, int $failedSliceCount = 0, ?int $toolCallWindowEndsAt = null): void
    {
        $this->queuedDownloadIds[] = (int)$browserDownload->id;
    }

    protected function closeRendererSession(BrowserDownload $browserDownload): void
    {
    }
}
