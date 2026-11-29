<?php

declare(strict_types=1);

namespace DDD\Domain\AI\MessageHandlers\Browser;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Runs one time slice of a download job ({@see BrowserDownloadsService::runJob()}). A job that is no longer running
 * (stopped, done, purged) ends the chain. A run that throws is queued again after 60 s, 5 min and 15 min; the fourth
 * failure in a row ends the job FAILED with its reason ({@see BrowserDownloadsService::handleFailedSlice()}). A run
 * the worker loses (killed) is continued by `resume` after the stall time. The job is a system job: it runs without
 * row rights for the account of the message.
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
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var BrowserDownloadsService $browserDownloadsService */
            $browserDownloadsService = DDDService::instance()->getService(BrowserDownloadsService::class);
            $browserDownload = $browserDownloadsService->findWithoutRights((int)$message->browserDownloadId);
            if (!$browserDownload instanceof BrowserDownload) {
                $this->getLogger()->warning("Download job {$message->browserDownloadId} skipped: the job does not exist");
                return;
            }
            if (!$browserDownload->isRunning()) {
                return;
            }
            $this->getLogger()->info("Download job {$message->browserDownloadId}: one slice of {$sliceSeconds} s");
            try {
                $browserDownloadsService->runJob($browserDownload, $sliceSeconds, queueRest: true, isWorkerRun: true);
            } catch (Throwable $throwable) {
                $this->logShortException($this->getLogger(), "Download job {$message->browserDownloadId} (failed run {$message->failedSliceCount})", $throwable);
                // the row as stored: the failed run may have left the object half changed
                $storedDownload = $browserDownloadsService->findWithoutRights((int)$message->browserDownloadId) ?? $browserDownload;
                $browserDownloadsService->handleFailedSlice($storedDownload, $message->failedSliceCount, $throwable);
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }
}
