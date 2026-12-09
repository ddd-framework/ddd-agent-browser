<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Packages;

use DDD\Domain\AI\Services\Conversations\AIConversationMessagesService;
use DDD\Presentation\Mcp\Client\Browser\AgentWebLogoMCPPackage;

/** {@see AgentWebLogoMCPPackage} on the in-memory download rows, writing widgets into a recorder */
class WiredAgentWebLogoMCPPackage extends AgentWebLogoMCPPackage
{
    use WiredAgentWebSavesTrait;

    public RecordingAIConversationMessagesService $recordingAIConversationMessagesService;

    public function __construct()
    {
        $this->recordingAIConversationMessagesService = new RecordingAIConversationMessagesService();
    }

    protected function getAIConversationMessagesService(): AIConversationMessagesService
    {
        return $this->recordingAIConversationMessagesService;
    }
}
