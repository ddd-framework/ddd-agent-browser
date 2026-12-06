<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;

/** The end report on the rows of a wired job */
class WiredBrowserDownloadReportsService extends BrowserDownloadReportsService
{
    public function __construct(public WiredBrowserDownloadsService $wiredBrowserDownloadsService)
    {
    }

    protected function getBrowserDownloadAnswersService(): BrowserDownloadAnswersService
    {
        return new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        return $this->wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadFilesService;
    }
}
