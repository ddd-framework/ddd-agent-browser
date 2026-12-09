<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Packages;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;

/** A save package wired to the in-memory download rows: a fixed detach window and the recording background jobs */
trait WiredAgentWebSavesTrait
{
    public ?WiredBrowserDownloadsService $wiredBrowserDownloadsService = null;

    public int $detachWindowSeconds = 30;

    protected function findDetachWindowSeconds(?AgentToolCallProvenance $callProvenance = null): int
    {
        return $this->detachWindowSeconds;
    }

    protected function getBrowserDownloadBackgroundJobsService(): BrowserDownloadBackgroundJobsService
    {
        return $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService;
    }
}
