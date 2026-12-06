<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\MCPPackages\ToolResultUntrustedSegments;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The end report of a download job: the outcome text of its background job
 * ({@see BrowserDownloadBackgroundJobProviderService::collectOutcome()}), which ddd-agents puts into the one end
 * notification of the conversation. Facts only (an outcome carries no platform note, so nothing in it reads as an
 * instruction): the job, its state, counts, folder, the exact manifests of the saved pages (or site.json of a site),
 * the reason and, for a stopped or stalled job, that it is resumable; the start URL is third-party text in marks. How
 * to resume or read the details is the agent skill `Agent.Web.Downloads`.
 *
 * Before the move to the background jobs of ddd-agents this service wrote the report itself as the signal
 * `BROWSER_DOWNLOAD_ENDED` ({@see \DDD\Domain\AI\Entities\AI\Conversations\SignalSources\BrowserConversationSignalSource});
 * those stored rows stay readable, no new one is written.
 */
class BrowserDownloadReportsService extends Service
{
    public const string UNTRUSTED_SOURCE = 'web address';

    /**
     * @var string The source named on the marked reason of the report: a failed worker run carries the message of its
     *     error, which can quote addresses, file names and texts of the site
     */
    public const string REASON_SOURCE = 'reason of the download';

    /** The fact on a stopped or stalled job: it is resumable (how: {@see BrowserDownloadAnswersService::RESUME_GUIDANCE}) */
    public const string RESUME_SENTENCE = 'Resumable: it continues where it stood.';

    public function buildReportText(BrowserDownload $browserDownload): string
    {
        $reportText = sprintf(
            'Download %s (%s of %s): %s. Pages %d of %d, files %d of %d, %d failed%s, %s stored in %s.',
            $browserDownload->getPublicKey(),
            strtolower((string)$browserDownload->kind),
            ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, (string)$browserDownload->startUrl),
            strtolower((string)$browserDownload->state),
            (int)$browserDownload->pagesDone,
            (int)$browserDownload->pageCount,
            (int)$browserDownload->filesDone,
            (int)$browserDownload->fileCount,
            (int)$browserDownload->failedCount,
            BrowserDownloadAnswersService::buildLockedCountText($this->getBrowserDownloadFilesService()->countFiles((int)$browserDownload->id, [BrowserDownloadFile::STATE_LOCKED])),
            static::formatBytes((int)$browserDownload->bytesStored),
            (string)$browserDownload->folderPath
        );
        if ($browserDownload->reason !== null) {
            // a refused background job as the fact: the refusal text of ddd-agents says what to do
            $reportText .= ' Reason: ' . ToolResultUntrustedSegments::wrapSingleLine(static::REASON_SOURCE, (string)BrowserDownloadBackgroundJobsService::buildFactualReason($browserDownload->reason)) . '.';
        }
        $pendingScanCount = $this->getBrowserDownloadFilesService()->countFiles((int)$browserDownload->id, [BrowserDownloadFile::STATE_SCAN_PENDING]);
        if ($pendingScanCount > 0) {
            $reportText .= ' ' . sprintf(BrowserDownloadAnswersService::SCAN_PENDING_SENTENCE, $pendingScanCount);
        }
        $reportText .= $this->buildSavedPagesText($browserDownload);
        if (in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true)) {
            $reportText .= ' ' . static::RESUME_SENTENCE;
        }
        return $reportText;
    }

    /**
     * The exact paths of the saved pages, so the next read never builds one from the address: for a finished site job
     * its site.json (every page with its folder), else the manifest of each saved page (at most
     * {@see BrowserDownloadAnswersService::LISTED_SAVED_PAGES}); empty for a file job or a job without a saved page
     */
    public function buildSavedPagesText(BrowserDownload $browserDownload): string
    {
        $browserDownloadAnswersService = $this->getBrowserDownloadAnswersService();
        if ($browserDownload->kind === BrowserDownload::KIND_SITE && $browserDownload->isFinished()) {
            return ' Pages and their folders: ' . $browserDownloadAnswersService->buildSiteListPath($browserDownload) . '.';
        }
        $manifestPaths = $browserDownloadAnswersService->findListedSavedPages($browserDownload)->getManifestPaths();
        return $manifestPaths !== [] ? ' Saved pages (manifest of each): ' . implode(', ', $manifestPaths) . '.' : '';
    }

    /** A size as the drive's file lines show it (binary units: 256 MB, 1 GB), the one formatter of the download answers and of the sink's reasons */
    public static function formatBytes(int $bytes): string
    {
        return AgentDriveFile::formatSize($bytes);
    }

    protected function getBrowserDownloadAnswersService(): BrowserDownloadAnswersService
    {
        /** @var BrowserDownloadAnswersService $browserDownloadAnswersService */
        $browserDownloadAnswersService = DDDService::instance()->getService(BrowserDownloadAnswersService::class);
        return $browserDownloadAnswersService;
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        /** @var BrowserDownloadFilesService $browserDownloadFilesService */
        $browserDownloadFilesService = DDDService::instance()->getService(BrowserDownloadFilesService::class);
        return $browserDownloadFilesService;
    }
}
