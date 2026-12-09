<?php

declare(strict_types=1);

namespace DDD\Domain\AI\MessageHandlers\Browser;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs one time slice of a download job: {@see BrowserDownloadsService::runWorkerSlice()} (as the job's operator, its
 * rows without row rights, retries after a failed run). A job that is no longer running (stopped, done, purged) ends the
 * chain. A run the worker loses (killed) is marked STALLED by the check of the job's background job (ddd-agents) after
 * the stall time; `resume` continues it.
 */
#[AsMessageHandler(fromTransport: BrowserDownloadHandler::TRANSPORT)]
class BrowserDownloadHandler extends AppMessageHandler
{
    public const string TRANSPORT = 'agent_browser_downloads';

    public function __invoke(BrowserDownloadMessage $message): void
    {
        $sliceSeconds = max(30, (int)(Config::get('AI.Browser.downloads.workerSliceSeconds') ?? 240));
        set_time_limit($sliceSeconds + 300);
        DDDService::instance()->raiseMemoryLimitToAtLeast('512M');
        $this->setAuthAccountFromMessage($message);
        $browserDownloadsService = $this->getBrowserDownloadsService();
        $browserDownload = $browserDownloadsService->findWithoutRights((int)$message->browserDownloadId);
        if (!$browserDownload instanceof BrowserDownload) {
            $this->getLogger()->warning("Download job {$message->browserDownloadId} skipped: the job does not exist");
            return;
        }
        if (!$browserDownload->isRunning()) {
            return;
        }
        $this->getLogger()->info("Download job {$message->browserDownloadId}: one slice of {$sliceSeconds} s");
        $browserDownloadsService->runWorkerSlice($browserDownload, $sliceSeconds, $message->failedSliceCount, $message->toolCallWindowEndsAt);
    }

    protected function getBrowserDownloadsService(): BrowserDownloadsService
    {
        /** @var BrowserDownloadsService $browserDownloadsService */
        $browserDownloadsService = DDDService::instance()->getService(BrowserDownloadsService::class);
        return $browserDownloadsService;
    }
}
