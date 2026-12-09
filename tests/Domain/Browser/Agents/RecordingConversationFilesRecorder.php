<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Agents;

use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFiles;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileOrigin;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFilesRecorder;

/** A recorder that keeps what it was asked to record */
class RecordingConversationFilesRecorder implements AgentConversationFilesRecorder
{
    /** @var array<int, array{0: AgentConversationFileOrigin, 1: AgentConversationDownloadedFiles}> */
    public array $recordedCalls = [];

    public function recordDownloadedFiles(AgentConversationFileOrigin $agentConversationFileOrigin, AgentConversationDownloadedFiles $agentConversationDownloadedFiles): int
    {
        $this->recordedCalls[] = [$agentConversationFileOrigin, $agentConversationDownloadedFiles];
        return $agentConversationDownloadedFiles->count();
    }
}
