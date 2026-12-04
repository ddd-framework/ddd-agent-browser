<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs;

use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadReportsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;

/** The provider of `browser.download` on a wired job graph */
class WiredBrowserDownloadBackgroundJobProviderService extends BrowserDownloadBackgroundJobProviderService
{
    public function __construct(public WiredBrowserDownloadsService $wiredBrowserDownloadsService)
    {
    }

    protected function getAgentBackgroundJobsService(): AgentBackgroundJobsService
    {
        return $this->wiredBrowserDownloadsService->recordingAgentBackgroundJobsService;
    }

    protected function getBrowserDownloadsService(): BrowserDownloadsService
    {
        return $this->wiredBrowserDownloadsService;
    }

    protected function getBrowserDownloadReportsService(): BrowserDownloadReportsService
    {
        return new WiredBrowserDownloadReportsService($this->wiredBrowserDownloadsService);
    }
}
