<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobOutcome;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobReading;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobProviderInterface;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The provider of the background job kind `browser.download` (reference = the id of the {@see BrowserDownload}). The
 * worker ends the job itself when the download is DONE or FAILED
 * ({@see BrowserDownloadBackgroundJobsService::endBackgroundJobOfDownload()}); the reading of ddd-agents' check covers
 * what no worker reports: a download without progress for `AI.Browser.downloads.stallTimeoutSeconds` is marked STALLED
 * here and its job ends FAILED (the notification wakes the conversation), a download stopped elsewhere ends CANCELLED,
 * a purged one LOST. `cancel()` is the stop hook: a stopped, cancelled or deleted conversation and the deadline
 * (`AI.backgroundJobs.maxRunSeconds`: the job ends TIMED_OUT) stop the download, which stays resumable.
 */
class BrowserDownloadBackgroundJobProviderService extends Service implements AgentBackgroundJobProviderInterface
{
    public const string KIND = 'browser.download';

    /** @var string The note of a reading that found the download stalled */
    public const string STALLED_NOTE = 'stalled';

    public function getKind(): string
    {
        return static::KIND;
    }

    /** true: the check reads the download for a stall (the worker ends a DONE or FAILED download itself) */
    public function isObservedByReading(): bool
    {
        return true;
    }

    public function readState(AgentBackgroundJob $agentBackgroundJob): AgentBackgroundJobReading
    {
        $browserDownload = $this->findDownloadOfJob($agentBackgroundJob);
        if ($browserDownload === null) {
            return AgentBackgroundJobReading::ended(AgentBackgroundJob::STATE_LOST, 'the download job no longer exists');
        }
        $browserDownloadsService = $this->getBrowserDownloadsService();
        if ($browserDownload->isRunning() && $browserDownloadsService->markJobStalledIfWithoutProgress($browserDownload)) {
            return AgentBackgroundJobReading::ended(AgentBackgroundJob::STATE_FAILED, static::STALLED_NOTE);
        }
        if ($browserDownload->isRunning()) {
            return AgentBackgroundJobReading::running($this->describeProgress($browserDownload));
        }
        return AgentBackgroundJobReading::ended(static::mapDownloadStateToEndState((string)$browserDownload->state), static::buildEndNote($browserDownload));
    }

    /** The end report of the download (state, counts, folder, reason, how to resume); `fullResultLocation` = its folder */
    public function collectOutcome(AgentBackgroundJob $agentBackgroundJob): AgentBackgroundJobOutcome
    {
        $browserDownload = $this->findDownloadOfJob($agentBackgroundJob);
        if ($browserDownload === null) {
            return AgentBackgroundJobOutcome::create('The download job ' . $agentBackgroundJob->reference . ' no longer exists (its rows were purged); the files it stored stay in the drive.');
        }
        return AgentBackgroundJobOutcome::create(
            $this->getBrowserDownloadReportsService()->buildReportText($browserDownload),
            $browserDownload->folderPath
        );
    }

    /**
     * The stop hook: called by ddd-agents after a stop of the conversation, a run cancel, a deletion, a stop of this one
     * job, or when the deadline passed. The running download is STOPPED (what is stored stays, `resume` continues); one
     * that is no longer running is left as it is, and so is one that a resume gave a newer background job meanwhile (a
     * late hook of an older run section never stops the new one).
     */
    public function cancel(AgentBackgroundJob $agentBackgroundJob): void
    {
        $browserDownload = $this->findDownloadOfJob($agentBackgroundJob);
        if ($browserDownload === null || !$browserDownload->isRunning()) {
            return;
        }
        if ((int)($this->getAgentBackgroundJobsService()->findUnreportedJobOfReference(static::KIND, (string)$agentBackgroundJob->reference)?->id ?? 0) > (int)$agentBackgroundJob->id) {
            return;
        }
        $this->getBrowserDownloadsService()->stopJob($browserDownload, static::buildStopReason($agentBackgroundJob, new DateTime()));
    }

    /**
     * The live note of an ended job: the end state and the final counts (`done: pages 40 of 40, files 304 of 310`). The
     * note of the last check stays on the job row otherwise (the reading's note while it ran), so every end path writes
     * this one: the reading that finds the download ended, and the worker that ends it
     * ({@see BrowserDownloadBackgroundJobsService::endBackgroundJobOfDownload()}).
     */
    public static function buildEndNote(BrowserDownload $browserDownload): string
    {
        return strtolower((string)$browserDownload->state) . ': ' . static::describeProgressOf($browserDownload);
    }

    /** `pages 12 of 40, files 88 of 310` */
    public function describeLive(AgentBackgroundJob $agentBackgroundJob): ?string
    {
        $browserDownload = $this->findDownloadOfJob($agentBackgroundJob);
        return $browserDownload !== null ? $this->describeProgress($browserDownload) : null;
    }

    /** The job state of a download state: DONE → SUCCEEDED, STOPPED → CANCELLED, STALLED and FAILED → FAILED */
    public static function mapDownloadStateToEndState(string $downloadState): string
    {
        return match ($downloadState) {
            BrowserDownload::STATE_DONE => AgentBackgroundJob::STATE_SUCCEEDED,
            BrowserDownload::STATE_STOPPED => AgentBackgroundJob::STATE_CANCELLED,
            default => AgentBackgroundJob::STATE_FAILED,
        };
    }

    /** Why the stop hook stopped the download: the report kind of the stamp, else the deadline, else the job ended */
    public static function buildStopReason(AgentBackgroundJob $agentBackgroundJob, DateTime $now): string
    {
        $reportKind = $agentBackgroundJob->reportKind ?? null;
        $reasonOfReportKind = match ($reportKind) {
            AgentBackgroundJob::REPORT_KIND_TURN_STOP, AgentBackgroundJob::REPORT_KIND_RUN_CANCEL => 'stopped together with the turn of the conversation',
            AgentBackgroundJob::REPORT_KIND_CONVERSATION_DELETED => 'stopped: the conversation was deleted',
            AgentBackgroundJob::REPORT_KIND_OWNER_STOP => 'stopped by the owner',
            AgentBackgroundJob::REPORT_KIND_AGENT_STOP => BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON,
            default => null,
        };
        if ($reasonOfReportKind !== null) {
            return $reasonOfReportKind;
        }
        $deadlineAt = $agentBackgroundJob->deadlineAt ?? null;
        if ($deadlineAt !== null && $deadlineAt->getTimestamp() <= $now->getTimestamp()) {
            $limitSeconds = BrowserDownloadBackgroundJobsService::findLimitSecondsOfJob($agentBackgroundJob);
            return 'stopped after the time limit of its background job (' . $limitSeconds . ' s)';
        }
        return 'stopped with its background job «' . ($agentBackgroundJob->label ?? '') . '»';
    }

    protected function describeProgress(BrowserDownload $browserDownload): string
    {
        return static::describeProgressOf($browserDownload);
    }

    /** `pages 12 of 40, files 88 of 310` */
    public static function describeProgressOf(BrowserDownload $browserDownload): string
    {
        return sprintf('pages %d of %d, files %d of %d', (int)$browserDownload->pagesDone, (int)$browserDownload->pageCount, (int)$browserDownload->filesDone, (int)$browserDownload->fileCount);
    }

    protected function findDownloadOfJob(AgentBackgroundJob $agentBackgroundJob): ?BrowserDownload
    {
        $browserDownloadId = (int)($agentBackgroundJob->reference ?? 0);
        return $browserDownloadId > 0 ? $this->getBrowserDownloadsService()->findWithoutRights($browserDownloadId) : null;
    }

    protected function getAgentBackgroundJobsService(): AgentBackgroundJobsService
    {
        /** @var AgentBackgroundJobsService $agentBackgroundJobsService */
        $agentBackgroundJobsService = DDDService::instance()->getService(AgentBackgroundJobsService::class);
        return $agentBackgroundJobsService;
    }

    protected function getBrowserDownloadsService(): BrowserDownloadsService
    {
        /** @var BrowserDownloadsService $browserDownloadsService */
        $browserDownloadsService = DDDService::instance()->getService(BrowserDownloadsService::class);
        return $browserDownloadsService;
    }

    protected function getBrowserDownloadReportsService(): BrowserDownloadReportsService
    {
        /** @var BrowserDownloadReportsService $browserDownloadReportsService */
        $browserDownloadReportsService = DDDService::instance()->getService(BrowserDownloadReportsService::class);
        return $browserDownloadReportsService;
    }
}
