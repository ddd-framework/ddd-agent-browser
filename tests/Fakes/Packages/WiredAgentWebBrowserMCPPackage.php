<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Packages;

use DDD\Presentation\Mcp\Client\Browser\AgentWebBrowserMCPPackage;

/** {@see AgentWebBrowserMCPPackage} on the in-memory download rows */
class WiredAgentWebBrowserMCPPackage extends AgentWebBrowserMCPPackage
{
    use WiredAgentWebSavesTrait;
}
