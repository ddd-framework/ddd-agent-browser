<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Integration\Support;

use DDD\Modules\AgentBrowser\AgentBrowserModule;
use DDD\Tests\Agents\Support\AgentsTestKernel;

/**
 * The kernel of the browser module's database tests: the package kernel of ddd-agents (framework, ddd-argus,
 * ddd-common-money, ddd-ai, ddd-agents; project directory `tests/Support/kernel` of ddd-agents) with this module after
 * it, so the downloads and the background jobs of ddd-agents live in one schema.
 */
class BrowserDatabaseTestKernel extends AgentsTestKernel
{
    /** @return string[] */
    public function getAdditionalModuleClasses(): array
    {
        return [...parent::getAdditionalModuleClasses(), AgentBrowserModule::class];
    }
}
