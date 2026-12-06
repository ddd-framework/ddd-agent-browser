<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;

/** The sinks service with the setting `AI.Browser.downloads.rootFolder` as the test sets it (any type, as a config file may hold it) */
class ConfiguredRootBrowserFileSinksService extends BrowserFileSinksService
{
    public function __construct(public mixed $configuredWebRootFolder = null)
    {
    }

    protected function readWebRootFolderSetting(): mixed
    {
        return $this->configuredWebRootFolder;
    }
}
