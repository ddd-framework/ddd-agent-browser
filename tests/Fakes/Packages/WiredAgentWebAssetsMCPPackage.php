<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Packages;

use DDD\Presentation\Mcp\Client\Browser\AgentWebAssetsMCPPackage;

/** {@see AgentWebAssetsMCPPackage} on the in-memory download rows */
class WiredAgentWebAssetsMCPPackage extends AgentWebAssetsMCPPackage
{
    use WiredAgentWebSavesTrait;
}
