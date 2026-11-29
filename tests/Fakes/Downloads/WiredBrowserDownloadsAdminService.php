<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsAdminService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;

/** The downloads admin service on a wired job graph */
class WiredBrowserDownloadsAdminService extends BrowserDownloadsAdminService
{
    public function __construct(public WiredBrowserDownloadsService $wiredBrowserDownloadsService)
    {
    }

    protected function getBrowserDownloadsService(): BrowserDownloadsService
    {
        return $this->wiredBrowserDownloadsService;
    }
}
