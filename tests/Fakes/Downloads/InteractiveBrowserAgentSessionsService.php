<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Tests\Browser\Fakes\WiredBrowserAgentSessionsService;

/** The agent sessions service of the tool tests: interactive browsing is allowed, the origin rule and consents are the real ones */
class InteractiveBrowserAgentSessionsService extends WiredBrowserAgentSessionsService
{
    public function requireInteractiveBrowsing(): void
    {
    }
}
