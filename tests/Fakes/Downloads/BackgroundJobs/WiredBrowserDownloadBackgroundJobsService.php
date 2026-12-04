<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;

/** The bridge to the background jobs on a wired job graph and ddd-agents in memory; conversations by id */
class WiredBrowserDownloadBackgroundJobsService extends BrowserDownloadBackgroundJobsService
{
    /** @var int[] The ids of the conversations that exist */
    public array $existingConversationIds = [7];

    /** @var int[] The ids of the conversations their owner deleted */
    public array $deletedConversationIds = [];

    public function __construct(
        public WiredBrowserDownloadsService $wiredBrowserDownloadsService,
        public RecordingAgentBackgroundJobsService $recordingAgentBackgroundJobsService
    ) {
    }

    protected function hasEndedBackgroundJob(BrowserDownload $browserDownload): bool
    {
        return $this->recordingAgentBackgroundJobsService->hasReportedJobOfReference(BrowserDownloadBackgroundJobProviderService::KIND, (string)$browserDownload->id);
    }

    protected function findRootConversation(int $conversationId): ?AIConversation
    {
        if (!in_array($conversationId, $this->existingConversationIds, true)) {
            return null;
        }
        $aIConversation = AIConversation::newInstance();
        $aIConversation->id = $conversationId;
        if (in_array($conversationId, $this->deletedConversationIds, true)) {
            $aIConversation->deletedAt = new DateTime();
        }
        return $aIConversation;
    }

    protected function getAgentBackgroundJobsService(): AgentBackgroundJobsService
    {
        return $this->recordingAgentBackgroundJobsService;
    }

    protected function getBrowserDownloadsService(): BrowserDownloadsService
    {
        return $this->wiredBrowserDownloadsService;
    }
}
