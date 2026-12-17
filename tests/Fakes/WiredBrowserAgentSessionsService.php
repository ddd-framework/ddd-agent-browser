<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\AIConversations;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\BrowserOriginRulesService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Browser\BrowserSessionsService;

/** The agent sessions service wired to fakes */
class WiredBrowserAgentSessionsService extends BrowserAgentSessionsService
{
    public function __construct(
        public ScriptedBrowserRendererService $scriptedBrowserRendererService = new ScriptedBrowserRendererService(),
        public InMemoryBrowserSessionsService $inMemoryBrowserSessionsService = new InMemoryBrowserSessionsService(),
        public RecordingOwnerConsentsService $recordingOwnerConsentsService = new RecordingOwnerConsentsService(),
        public BrowserOriginRulesService $browserOriginRulesService = new BrowserOriginRulesService()
    ) {
    }

    /** @var AIConversation[] The delegation children by the id of the tool-call message that started them */
    public array $delegationChildrenByMessageId = [];

    protected function findDelegationChildrenOfMessages(array $toolCallMessageIds): AIConversations
    {
        $delegationChildren = AIConversations::newInstance();
        foreach ($toolCallMessageIds as $toolCallMessageId) {
            if (isset($this->delegationChildrenByMessageId[$toolCallMessageId])) {
                $delegationChildren->add($this->delegationChildrenByMessageId[$toolCallMessageId]);
            }
        }
        return $delegationChildren;
    }

    protected function getBrowserRendererService(): BrowserRendererService
    {
        return $this->scriptedBrowserRendererService;
    }

    protected function getBrowserSessionsService(): BrowserSessionsService
    {
        return $this->inMemoryBrowserSessionsService;
    }

    protected function getBrowserOriginRulesService(): BrowserOriginRulesService
    {
        return $this->browserOriginRulesService;
    }

    protected function getOwnerConsentsService(): OwnerConsentsService
    {
        return $this->recordingOwnerConsentsService;
    }
}
