<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Agents;

use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadConversationFilesService;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFilesRecorderService;

/** The recording service with the recorder service of the test */
class BrowserDownloadConversationFilesServiceWithRecorder extends BrowserDownloadConversationFilesService
{
    public function __construct(protected AgentConversationFilesRecorderService $testRecorderService)
    {
    }

    protected function getAgentConversationFilesRecorderService(): AgentConversationFilesRecorderService
    {
        return $this->testRecorderService;
    }
}
