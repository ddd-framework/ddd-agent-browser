<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobAdmission;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobStart;
use DDD\Domain\AI\Exceptions\Conversations\AgentBackgroundJobRefusedException;
use DDD\Domain\AI\Exceptions\Conversations\AgentRunClaimLostException;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Conversations\AIConversationsService;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * A download job ({@see BrowserDownload}) on the background jobs of ddd-agents: each run section of a job in the worker
 * is one `AgentBackgroundJob` of the conversation that started it (kind {@see BrowserDownloadBackgroundJobProviderService::KIND},
 * reference = the id of the download; a resume is a new background job of the same download). `BrowserDownload` keeps
 * the data of the download (pages, files, counters, parameters, its own resumable states STOPPED and STALLED); the
 * lifecycle towards the conversation and the one end notification belong to ddd-agents.
 *
 * | Moment | Here | ddd-agents |
 * |---|---|---|
 * | a page or site call: its job runs in the worker from the start | {@see mayRunJobOfCallInWorker()}, {@see BrowserDownloadsService::runJobInWorkerWithinWindow()} | `decideAdmission(…, detachesRunningCall: true)` asked first; refused: the call works on the job itself as below |
 * | that window ends, the job still runs | {@see detachDownloadRunningInWorker()} | `startJob()`; a job that ended meanwhile: ended and stamped `TOOL_RESULT` (answered in the step, no notification) |
 * | the tool's detach window ends, work is left | {@see detachDownloadIntoBackgroundJob()} | `decideAdmission(…, detachesRunningCall: true)`, `startJob()`; refused: the download stays STOPPED |
 * | `getWebDownload resume` | {@see startBackgroundJobOfResumedDownload()} | `startJob()` |
 * | the admin's resume, a job started before the move | {@see startBackgroundJobOfConversation()} | `startJobOfConversation()` |
 * | DONE or FAILED in the worker | {@see endBackgroundJobOfDownload()} | `endJob()` SUCCEEDED / FAILED, one notification |
 * | `getWebDownload stop` | {@see stopDownloadByAgent()} | `stopJobByAgent()`, no notification |
 * | the admin's stop | {@see stopDownloadByAdministrator()} | `stopJobByOwner()`, notified without waking |
 * | stalled, time limit, a stopped / cancelled / deleted conversation | the provider's reading and `cancel()` | the check, the stamp |
 *
 * Rows stored before the move: a RUNNING download without a background job gets one at its next worker slice
 * ({@see ensureBackgroundJobOfRunningDownload()}); one whose worker chain broke (no slice comes) is marked STALLED by
 * the daily purge run past the stall limit and reported once ({@see markStalledDownloadWithoutBackgroundJob()}); ended
 * downloads stay untouched; their old end signals (`BROWSER_DOWNLOAD_ENDED`) stay readable in the conversations.
 */
class BrowserDownloadBackgroundJobsService extends Service
{
    /** @var string The reason of a download whose conversation no longer exists (a job started before the move) */
    public const string CONVERSATION_GONE_REASON = 'the conversation that started the download no longer exists; what was stored stays';

    /** @var string The reason of a download whose background job ended while the download still ran */
    public const string BACKGROUND_JOB_ENDED_REASON = 'its background job of the conversation ended';

    /** @var string The start of the reason a refused background job leaves on the download, before the refusal text of ddd-agents */
    public const string REFUSAL_REASON_PREFIX = 'not moved to the background: ';

    /**
     * @var string The fact a result states for a refused background job whose refusal reason is unknown (a row stored
     *      before 0.10.3, a reason ddd-agents added later); a known reason states its own fact ({@see REFUSAL_FACTS})
     */
    public const string REFUSED_REASON = 'not moved to the background (ddd-agents refused the background job)';

    /**
     * @var string[] The fact a result states per refusal reason of ddd-agents (`AgentBackgroundJobAdmission::REFUSAL_REASON_*`),
     *      keyed by the reason; the refusal text itself (what to do) goes into the platform note
     */
    public const array REFUSAL_FACTS = [
        AgentBackgroundJobAdmission::REFUSAL_REASON_SYNCHRONOUS_DRIVE => 'not moved to the background: background jobs are not available in this conversation (it runs without a background worker, e.g. a console chat)',
        AgentBackgroundJobAdmission::REFUSAL_REASON_DELEGATION_CHILD => 'not moved to the background: a sub-agent cannot move a running call to the background',
        AgentBackgroundJobAdmission::REFUSAL_REASON_NO_STORED_CONVERSATION => 'not moved to the background: the call belongs to no stored conversation',
        AgentBackgroundJobAdmission::REFUSAL_REASON_SCHEDULE_RUN => 'not moved to the background: this scheduled run has started as many background jobs as it may',
        AgentBackgroundJobAdmission::REFUSAL_REASON_OWNER_TURN_JOBS => 'not moved to the background: the conversation has started as many background jobs as it may since the owner\'s last message',
        AgentBackgroundJobAdmission::REFUSAL_REASON_TOO_MANY_JOBS => 'not moved to the background: too many background jobs of this conversation have not ended and been reported yet',
        AgentBackgroundJobAdmission::REFUSAL_REASON_PROVIDER_MISSING => 'not moved to the background: background downloads are not installed here',
    ];

    /** @var string The pattern of the refusal reason a stored reason carries after {@see REFUSAL_REASON_PREFIX} (`[SYNCHRONOUS_DRIVE] `) */
    public const string REFUSAL_CODE_PATTERN = '/^\[([A-Z_]{1,64})\]\s*/';

    /**
     * The tool's detach window ended and work is left: the download becomes a background job of the conversation and
     * its next worker run is queued. Refused (a sub-agent, a synchronous drive, no stored conversation, too many jobs):
     * no worker run, the download stays STOPPED with the refusal as its reason (resumable), and null is answered.
     *
     * @throws AgentRunClaimLostException the turn was stopped meanwhile: the download is stopped, the exception goes on
     */
    public function detachDownloadIntoBackgroundJob(BrowserDownload $browserDownload, AgentToolCallProvenance $agentToolCallProvenance): ?AgentBackgroundJob
    {
        $agentBackgroundJobsService = $this->getAgentBackgroundJobsService();
        $agentBackgroundJobAdmission = $agentBackgroundJobsService->decideAdmission($agentToolCallProvenance, BrowserDownloadBackgroundJobProviderService::KIND, true);
        if (!$agentBackgroundJobAdmission->isAdmitted) {
            $this->getBrowserDownloadsService()->stopJob($browserDownload, static::buildRefusalReason(
                (string)($agentBackgroundJobAdmission->refusalText ?? $agentBackgroundJobAdmission->refusalReason),
                $agentBackgroundJobAdmission->refusalReason
            ));
            return null;
        }
        return $this->startBackgroundJobOfToolCall($browserDownload, $agentToolCallProvenance);
    }

    /**
     * Whether the job of a tool call runs in the worker from the start, while the call only waits in its detach window
     * ({@see BrowserDownloadsService::runJobInWorkerWithinWindow()}): a page or site job by address whose call ddd-agents
     * would admit to the background (`decideAdmission(…, detachesRunningCall: true)`, which writes nothing). So the call
     * never waits for a page capture (up to {@see \DDD\Domain\AI\Services\Browser\BrowserRendererService::CAPTURE_TIMEOUT_SECONDS})
     * beyond its window. Every other call works on its job itself for the window, as before: a file job (its transfer
     * keeps to the window), a save of the browser session's page (it holds the conversation's session, which the turn
     * must not move while it is captured), and a call ddd-agents refuses (a sub-agent, a synchronous drive or an
     * evaluation, no stored conversation, too many jobs), whose job then stays STOPPED as before.
     */
    public function mayRunJobOfCallInWorker(BrowserDownload $browserDownload, AgentToolCallProvenance $agentToolCallProvenance): bool
    {
        if (!in_array($browserDownload->kind, [BrowserDownload::KIND_PAGE, BrowserDownload::KIND_SITE], true)
            || $browserDownload->via !== BrowserDownload::VIA_URL
            || $browserDownload->conversationId === null
        ) {
            return false;
        }
        return $this->getAgentBackgroundJobsService()->decideAdmission($agentToolCallProvenance, BrowserDownloadBackgroundJobProviderService::KIND, true)->isAdmitted;
    }

    /**
     * The detach window of a call whose job runs in the worker ended ({@see mayRunJobOfCallInWorker()}) and the job
     * still ran: the download becomes a background job of the conversation now. The worker run is not queued again (it
     * runs already; its next runs find this job). Refused (the admission changed within the window): the download is
     * STOPPED with the refusal as its reason, as {@see detachDownloadIntoBackgroundJob()}; the worker run sees the stop
     * and queues no further run. When the worker ended the download between the call's last read and this start, its
     * end found no background job to end: the job is ended here at once and stamped reported as the call's result
     * ({@see endBackgroundJobAnsweredByTheCall()}), null is answered and the call answers the result in its step.
     *
     * @return AgentBackgroundJob|null the running background job; null: refused, or the download ended (re-read it)
     * @throws AgentRunClaimLostException the turn was stopped meanwhile: the download is stopped, the exception goes on
     */
    public function detachDownloadRunningInWorker(BrowserDownload $browserDownload, AgentToolCallProvenance $agentToolCallProvenance): ?AgentBackgroundJob
    {
        $agentBackgroundJobAdmission = $this->getAgentBackgroundJobsService()->decideAdmission($agentToolCallProvenance, BrowserDownloadBackgroundJobProviderService::KIND, true);
        if (!$agentBackgroundJobAdmission->isAdmitted) {
            $this->getBrowserDownloadsService()->stopJob($browserDownload, static::buildRefusalReason(
                (string)($agentBackgroundJobAdmission->refusalText ?? $agentBackgroundJobAdmission->refusalReason),
                $agentBackgroundJobAdmission->refusalReason
            ));
            return null;
        }
        $agentBackgroundJob = $this->startBackgroundJobOfToolCall($browserDownload, $agentToolCallProvenance, false);
        if ($agentBackgroundJob === null) {
            return null;
        }
        $storedDownload = $this->getBrowserDownloadsService()->findWithoutRights((int)$browserDownload->id);
        if ($storedDownload !== null && !$storedDownload->isRunning() && $this->endBackgroundJobAnsweredByTheCall($agentBackgroundJob, $storedDownload)) {
            return null;
        }
        return $agentBackgroundJob;
    }

    /**
     * Ends a background job whose download ended before the starting call answered: the end claimed where the job still
     * runs (with the final counts as its live note), the outcome stored for the views, the job stamped reported as the
     * call's result (`TOOL_RESULT`), so no notification follows. Answers false when the worker's end or a check claimed
     * the end first (its notification follows; the call answers the background job).
     */
    public function endBackgroundJobAnsweredByTheCall(AgentBackgroundJob $agentBackgroundJob, BrowserDownload $browserDownload): bool
    {
        $agentBackgroundJobsService = $this->getAgentBackgroundJobsService();
        $agentBackgroundJob->liveNote = BrowserDownloadBackgroundJobProviderService::buildEndNote($browserDownload);
        if (!$agentBackgroundJobsService->claimEndOfJob($agentBackgroundJob, BrowserDownloadBackgroundJobProviderService::mapDownloadStateToEndState((string)$browserDownload->state))) {
            return false;
        }
        $agentBackgroundJobsService->collectAndStoreOutcomeOfEndedJob($agentBackgroundJob);
        $agentBackgroundJobsService->stampJobReported($agentBackgroundJob, AgentBackgroundJob::REPORT_KIND_TOOL_RESULT, $agentBackgroundJobsService->createNow());
        return true;
    }

    /**
     * `getWebDownload resume` (the download is RUNNING again): a new background job of the same download, then its next
     * worker run. Refused: the download is STOPPED again with the refusal as its reason, null is answered.
     *
     * @throws AgentRunClaimLostException the turn was stopped meanwhile: the download is stopped, the exception goes on
     */
    public function startBackgroundJobOfResumedDownload(BrowserDownload $browserDownload, AgentToolCallProvenance $agentToolCallProvenance): ?AgentBackgroundJob
    {
        return $this->startBackgroundJobOfToolCall($browserDownload, $agentToolCallProvenance);
    }

    /**
     * A background job without a tool call (the admin's resume, a job started before the move): started on the root
     * conversation of the download. Answers null on success, otherwise the refusal text; the download is then STOPPED
     * with it as its reason.
     */
    public function startBackgroundJobOfConversation(BrowserDownload $browserDownload): ?string
    {
        $rootConversation = $this->findRootConversation((int)$browserDownload->conversationId);
        if ($rootConversation === null || $rootConversation->isDeletedByOwner()) {
            $this->getBrowserDownloadsService()->stopJob($browserDownload, static::CONVERSATION_GONE_REASON);
            return static::CONVERSATION_GONE_REASON;
        }
        try {
            $this->getAgentBackgroundJobsService()->startJobOfConversation($rootConversation, $this->buildBackgroundJobStart($browserDownload));
            return null;
        } catch (AgentBackgroundJobRefusedException $agentBackgroundJobRefusedException) {
            $refusalReason = static::buildRefusalReason($agentBackgroundJobRefusedException->getMessage(), $agentBackgroundJobRefusedException->agentBackgroundJobAdmission->refusalReason);
            $this->getBrowserDownloadsService()->stopJob($browserDownload, $refusalReason);
            return $refusalReason;
        }
    }

    /**
     * Before a worker slice of a RUNNING download: whether it may go on. Its background job runs: yes. Its background job
     * has ended (stopped, timed out) and the stop hook did not reach the download: the download is stopped, no. No
     * background job ever (a job started before the move): one is started on the conversation; refused, the download is
     * stopped, no.
     */
    public function ensureBackgroundJobOfRunningDownload(BrowserDownload $browserDownload): bool
    {
        $agentBackgroundJob = $this->findBackgroundJobOfDownload($browserDownload);
        if ($agentBackgroundJob !== null) {
            if ($agentBackgroundJob->isRunning()) {
                return true;
            }
            $this->getBrowserDownloadsService()->stopJob($browserDownload, static::BACKGROUND_JOB_ENDED_REASON);
            return false;
        }
        if ($this->hasEndedBackgroundJob($browserDownload)) {
            $this->getBrowserDownloadsService()->stopJob($browserDownload, static::BACKGROUND_JOB_ENDED_REASON);
            return false;
        }
        return $this->startBackgroundJobOfConversation($browserDownload) === null;
    }

    /**
     * The download ended in the worker (DONE or FAILED): its running background job ends SUCCEEDED or FAILED and
     * ddd-agents notifies the conversation once (the text is the provider's outcome); its live note becomes the end
     * state with the final counts ({@see BrowserDownloadBackgroundJobProviderService::buildEndNote()}), never the
     * progress of the last check. A job that ended already (a stop came first) is left as it is.
     */
    public function endBackgroundJobOfDownload(BrowserDownload $browserDownload): void
    {
        $agentBackgroundJob = $this->findBackgroundJobOfDownload($browserDownload);
        if ($agentBackgroundJob === null || !$agentBackgroundJob->isRunning()) {
            return;
        }
        // the end claim writes the job's live note: the final counts replace the progress of the last check
        $agentBackgroundJob->liveNote = BrowserDownloadBackgroundJobProviderService::buildEndNote($browserDownload);
        $this->getAgentBackgroundJobsService()->endJob($agentBackgroundJob, BrowserDownloadBackgroundJobProviderService::mapDownloadStateToEndState((string)$browserDownload->state));
    }

    /**
     * The maintenance pass for a RUNNING download whose worker chain is gone and that has no unreported background job
     * (a download started before the move whose chain broke, or one whose stop hook never reached it), past the stall
     * limit. A download that never had a background job and whose conversation still exists is reported once: a
     * background job is started on the conversation FIRST, then the download is marked STALLED (conditional on no
     * progress meanwhile) and the job ended FAILED at once (the provider's outcome is the stalled report, resumable).
     * In this order a failure on the way loses nothing: a failed start leaves the download RUNNING for the next pass,
     * a started job whose end failed is ended by its own check (which reads the stall). Without a conversation, with a
     * deleted one, after a reported job, or when the start is refused, it is marked STALLED without a report.
     *
     * @return bool Whether this call marked the download STALLED
     */
    public function markStalledDownloadWithoutBackgroundJob(BrowserDownload $browserDownload): bool
    {
        if ($this->findBackgroundJobOfDownload($browserDownload) !== null) {
            // the check of its background job reads it (and marks a stall there)
            return false;
        }
        $browserDownloadsService = $this->getBrowserDownloadsService();
        $rootConversation = $browserDownload->conversationId !== null && !$this->hasEndedBackgroundJob($browserDownload)
            ? $this->findRootConversation((int)$browserDownload->conversationId)
            : null;
        if ($rootConversation === null || $rootConversation->isDeletedByOwner()) {
            return $browserDownloadsService->markJobStalledIfWithoutProgress($browserDownload);
        }
        try {
            $agentBackgroundJob = $this->getAgentBackgroundJobsService()->startJobOfConversation($rootConversation, $this->buildBackgroundJobStart($browserDownload));
        } catch (AgentBackgroundJobRefusedException) {
            return $browserDownloadsService->markJobStalledIfWithoutProgress($browserDownload);
        }
        if (!$browserDownloadsService->markJobStalledIfWithoutProgress($browserDownload)) {
            // progress came meanwhile (or the job's first check marked the stall): the job observes the download now
            return false;
        }
        $agentBackgroundJob->liveNote = BrowserDownloadBackgroundJobProviderService::STALLED_NOTE;
        $this->getAgentBackgroundJobsService()->endJob($agentBackgroundJob, AgentBackgroundJob::STATE_FAILED);
        return true;
    }

    /**
     * `getWebDownload stop`: the background job is CANCELLED (`AGENT_STOP`, no notification: the tool's answer says it)
     * and its stop hook stops the download; the download is stopped here too when no job stopped it. The stamp comes
     * first: a check that read the download STOPPED before it would end the job CANCELLED with a notification.
     */
    public function stopDownloadByAgent(BrowserDownload $browserDownload): BrowserDownload
    {
        $agentBackgroundJob = $this->findBackgroundJobOfDownload($browserDownload);
        $rootConversation = $agentBackgroundJob !== null ? $this->findRootConversation((int)$agentBackgroundJob->rootConversationId) : null;
        if ($rootConversation !== null) {
            $this->getAgentBackgroundJobsService()->stopJobByAgent($rootConversation, (int)$agentBackgroundJob->id);
        }
        return $this->getBrowserDownloadsService()->stopJob($browserDownload, BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON);
    }

    /**
     * The admin's stop: the background job is CANCELLED and the conversation notified without being woken (ddd-agents'
     * stop of one job by the owner: the agent reads it in its next turn), then the download is STOPPED with the admin's
     * reason. The stamp comes first, as in {@see stopDownloadByAgent()}: a check between the two writes would end the
     * job CANCELLED with a notification that wakes.
     */
    public function stopDownloadByAdministrator(BrowserDownload $browserDownload): BrowserDownload
    {
        $agentBackgroundJob = $this->findBackgroundJobOfDownload($browserDownload);
        $rootConversation = $agentBackgroundJob !== null ? $this->findRootConversation((int)$agentBackgroundJob->rootConversationId) : null;
        $isJobStopped = $rootConversation !== null && $this->getAgentBackgroundJobsService()->stopJobByOwner($rootConversation, $agentBackgroundJob);
        $browserDownloadsService = $this->getBrowserDownloadsService();
        $browserDownload = $browserDownloadsService->stopJob($browserDownload, BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON);
        if ($isJobStopped && $browserDownload->state === BrowserDownload::STATE_STOPPED && $browserDownload->reason !== BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON) {
            // the job's stop hook stopped it first with the reason of an owner's stop
            $browserDownloadsService->changeJobState($browserDownload, [BrowserDownload::STATE_STOPPED], BrowserDownload::STATE_STOPPED, BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON);
        }
        return $browserDownload;
    }

    /** The unreported background job of the download (the running one, or one that ended and waits for its notification) */
    public function findBackgroundJobOfDownload(BrowserDownload $browserDownload): ?AgentBackgroundJob
    {
        if (!isset($browserDownload->id)) {
            return null;
        }
        return $this->getAgentBackgroundJobsService()->findUnreportedJobOfReference(BrowserDownloadBackgroundJobProviderService::KIND, (string)$browserDownload->id);
    }

    /**
     * What ddd-agents stores of a run section: the label the owner and the model read (`site download dl-7 of
     * example.com`), the deadline (start + `AI.backgroundJobs.maxRunSeconds`; then TIMED_OUT, the download STOPPED and
     * resumable), the workspace of the starting call.
     */
    public function buildBackgroundJobStart(BrowserDownload $browserDownload): AgentBackgroundJobStart
    {
        return AgentBackgroundJobStart::create(
            BrowserDownloadBackgroundJobProviderService::KIND,
            (string)$browserDownload->id,
            static::buildBackgroundJobLabel($browserDownload),
            (new DateTime())->modify('+' . static::findMaxRunSeconds() . ' seconds'),
            AgentBackgroundJob::DELIVERY_RESUME,
            null,
            $browserDownload->workspaceKey
        );
    }

    /** `site download dl-7 of example.com` (at most 255 characters) */
    public static function buildBackgroundJobLabel(BrowserDownload $browserDownload): string
    {
        $host = (string)(parse_url((string)$browserDownload->startUrl, PHP_URL_HOST) ?? '');
        $kindName = match ($browserDownload->kind) {
            BrowserDownload::KIND_SITE => 'site',
            BrowserDownload::KIND_FILES, BrowserDownload::KIND_ASSETS => 'file',
            BrowserDownload::KIND_SNAPSHOT => 'page snapshot',
            default => 'page',
        };
        return mb_substr($kindName . ' download ' . $browserDownload->getPublicKey() . ($host !== '' ? ' of ' . $host : ''), 0, 255);
    }

    /** The limit of one run section in seconds (`AI.backgroundJobs.maxRunSeconds`, the cap ddd-agents applies) */
    public static function findMaxRunSeconds(): int
    {
        return max(60, (int)(Config::get('AI.backgroundJobs.maxRunSeconds') ?? 3600));
    }

    /** The limit of a started background job in seconds (its deadline minus its start) */
    public static function findLimitSecondsOfJob(AgentBackgroundJob $agentBackgroundJob): int
    {
        $startedAt = $agentBackgroundJob->startedAt ?? null;
        $deadlineAt = $agentBackgroundJob->deadlineAt ?? null;
        if ($startedAt === null || $deadlineAt === null) {
            return static::findMaxRunSeconds();
        }
        return max(0, $deadlineAt->getTimestamp() - $startedAt->getTimestamp());
    }

    /**
     * The reason a refused background job leaves on the download: {@see REFUSAL_REASON_PREFIX}, the refusal reason of
     * ddd-agents in brackets (`[SYNCHRONOUS_DRIVE] `, when known) and its refusal text. The admin screens show it whole.
     */
    public static function buildRefusalReason(string $refusalText, ?string $refusalCode = null): string
    {
        $codePart = $refusalCode !== null && preg_match('/^[A-Z_]{1,64}$/', $refusalCode) === 1 ? '[' . $refusalCode . '] ' : '';
        return static::REFUSAL_REASON_PREFIX . $codePart . rtrim($refusalText, '. ');
    }

    /** The refusal reason of ddd-agents a stored reason names (`SYNCHRONOUS_DRIVE`); null for any other reason or one stored before 0.10.3 */
    public static function findRefusalCodeOfReason(?string $reason): ?string
    {
        if ($reason === null || !str_starts_with($reason, static::REFUSAL_REASON_PREFIX)) {
            return null;
        }
        return preg_match(static::REFUSAL_CODE_PATTERN, substr($reason, strlen(static::REFUSAL_REASON_PREFIX)), $matches) === 1 ? $matches[1] : null;
    }

    /**
     * The refusal text of ddd-agents a reason quotes ({@see buildRefusalReason()}), or null for any other reason. The
     * text says what to do ("Wait for one to end, or stop one with …"): it belongs into the platform note, never into a
     * screened result.
     */
    public static function findRefusalTextOfReason(?string $reason): ?string
    {
        if ($reason === null || !str_starts_with($reason, static::REFUSAL_REASON_PREFIX)) {
            return null;
        }
        $refusalText = trim((string)preg_replace(static::REFUSAL_CODE_PATTERN, '', substr($reason, strlen(static::REFUSAL_REASON_PREFIX))));
        return $refusalText !== '' ? $refusalText . '.' : null;
    }

    /**
     * The reason of a download as a result or a report states it: a refused background job as the fact of its refusal
     * reason ({@see REFUSAL_FACTS}: "background jobs are not available in this conversation", …; unknown:
     * {@see REFUSED_REASON}; the refusal text of ddd-agents goes into the platform note), any other reason as it is
     */
    public static function buildFactualReason(?string $reason): ?string
    {
        if (static::findRefusalTextOfReason($reason) === null) {
            return $reason;
        }
        return static::REFUSAL_FACTS[static::findRefusalCodeOfReason($reason) ?? ''] ?? static::REFUSED_REASON;
    }

    /**
     * @throws AgentRunClaimLostException
     */
    protected function startBackgroundJobOfToolCall(BrowserDownload $browserDownload, AgentToolCallProvenance $agentToolCallProvenance, bool $queueWorkerRun = true): ?AgentBackgroundJob
    {
        try {
            $agentBackgroundJob = $this->getAgentBackgroundJobsService()->startJob($agentToolCallProvenance, $this->buildBackgroundJobStart($browserDownload));
        } catch (AgentBackgroundJobRefusedException $agentBackgroundJobRefusedException) {
            $this->getBrowserDownloadsService()->stopJob($browserDownload, static::buildRefusalReason($agentBackgroundJobRefusedException->getMessage(), $agentBackgroundJobRefusedException->agentBackgroundJobAdmission->refusalReason));
            return null;
        } catch (AgentRunClaimLostException $agentRunClaimLostException) {
            $this->getBrowserDownloadsService()->stopJob($browserDownload, 'the turn of the conversation was stopped');
            throw $agentRunClaimLostException;
        }
        if ($queueWorkerRun) {
            $this->getBrowserDownloadsService()->queueJob($browserDownload);
        }
        return $agentBackgroundJob;
    }

    /**
     * Whether a background job of the download ended and was reported already (asked when no unreported one is left):
     * any job of the download's kind and reference ({@see AgentBackgroundJobsService::hasJobOfReference()}).
     */
    protected function hasEndedBackgroundJob(BrowserDownload $browserDownload): bool
    {
        return $this->getAgentBackgroundJobsService()->hasJobOfReference(BrowserDownloadBackgroundJobProviderService::KIND, (string)$browserDownload->id);
    }

    /** The conversation, read without rights and without the registry cache; null when it does not exist */
    protected function findRootConversation(int $conversationId): ?AIConversation
    {
        if ($conversationId <= 0) {
            return null;
        }
        /** @var AIConversationsService $aIConversationsService */
        $aIConversationsService = DDDService::instance()->getService(AIConversationsService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $aIConversation = $aIConversationsService->find($conversationId, false);
            return $aIConversation instanceof AIConversation ? $aIConversation : null;
        } catch (NotFoundException) {
            return null;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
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
}
