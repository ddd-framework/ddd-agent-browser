<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;

/** The sinks service with the setting `AI.Browser.downloads.rootFolder` as the test sets it */
class ConfiguredRootBrowserFileSinksService extends BrowserFileSinksService
{
    public function __construct(public ?string $configuredWebRootFolder = null)
    {
    }

    protected function findConfiguredWebRootFolder(): ?string
    {
        return $this->configuredWebRootFolder;
    }
}
