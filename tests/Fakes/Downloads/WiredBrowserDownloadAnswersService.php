<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;

/** The answers service on the rows of a wired job */
class WiredBrowserDownloadAnswersService extends BrowserDownloadAnswersService
{
    public function __construct(public WiredBrowserDownloadsService $wiredBrowserDownloadsService)
    {
    }

    protected function getBrowserDownloadPagesService(): BrowserDownloadPagesService
    {
        return $this->wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadPagesService;
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        return $this->wiredBrowserDownloadsService->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadFilesService;
    }
}
