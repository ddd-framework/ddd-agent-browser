<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Services\Browser\BrowserOriginRulesService;

/** A host's override of the known hosts of an agent space, as an application writes it in its same-path subclass */
class KnownHostsBrowserOriginRulesService extends BrowserOriginRulesService
{
    /** @var string[] */
    public array $knownHostsOfAgentSpace = [];

    /** @var AgentSpace[] The spaces the hook was asked for */
    public array $askedAgentSpaces = [];

    public function findKnownHostsOfAgentSpace(AgentSpace $agentSpace): array
    {
        $this->askedAgentSpaces[] = $agentSpace;
        return $this->knownHostsOfAgentSpace;
    }
}
