<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Services\Browser\BrowserAccessService;

/** The access service of a host without ddd-agents: its rights service class does not exist */
class WithoutAgentsBrowserAccessService extends BrowserAccessService
{
    public const string AGENT_ACCOUNT_RIGHTS_SERVICE_CLASS = 'DDD\\Tests\\Browser\\Fakes\\MissingAgentAccountRightsService';
}
