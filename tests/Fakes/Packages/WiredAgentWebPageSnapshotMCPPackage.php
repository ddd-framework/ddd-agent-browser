<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Packages;

use DDD\Presentation\Mcp\Client\Browser\AgentWebPageSnapshotMCPPackage;

/** {@see AgentWebPageSnapshotMCPPackage} on the in-memory download rows */
class WiredAgentWebPageSnapshotMCPPackage extends AgentWebPageSnapshotMCPPackage
{
    use WiredAgentWebSavesTrait;
}
