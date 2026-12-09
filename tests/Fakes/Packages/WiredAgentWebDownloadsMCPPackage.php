<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Packages;

use DDD\Presentation\Mcp\Client\Browser\AgentWebDownloadsMCPPackage;

/** {@see AgentWebDownloadsMCPPackage} on the in-memory download rows */
class WiredAgentWebDownloadsMCPPackage extends AgentWebDownloadsMCPPackage
{
    use WiredAgentWebSavesTrait;
}
