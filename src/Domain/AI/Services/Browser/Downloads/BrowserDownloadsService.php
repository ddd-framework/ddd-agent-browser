<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcome;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadOutcomesService;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadConversationFilesService;
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapture;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloads;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadSliceResult;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\MessageHandlers\Browser\BrowserDownloadHandler;
use DDD\Domain\AI\MessageHandlers\Browser\BrowserDownloadMessage;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownload;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFile;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadPage;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloads;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Services\AccountsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ConflictException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Modules\AgentBrowser\AgentBrowserModule;
use Psr\Log\LogLevel;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/**
 * Download jobs: a page (or several), a whole site or files into the own drive of the agent space. A tool call
 * creates the job and works on it for the detach window (`AI.backgroundJobs.detachWindowSeconds`); what is left runs in
 * the worker, one time slice per run ({@see BrowserDownloadMessage}). Stop and resume, the counters, the stall mark and
 * the purge live here; the work of a slice in {@see BrowserDownloadWorkService}.
 *
 * Beside ddd-agents each run section of a job in the worker is a background job of the conversation
 * (`AgentBackgroundJob`, kind `browser.download`, reference = the id of this row): its lifecycle towards the
 * conversation and its one end notification belong to ddd-agents
 * ({@see BrowserDownloadBackgroundJobsService}, provider
 * {@see \DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService}).
 *
 * The state of a job (`state`, `reason`, `finishedAt`) changes only through conditional UPDATEs
 * ({@see changeJobState()}): a slice that still holds RUNNING in memory never writes over a stop, a stall mark or an end
 * ({@see saveJob()} leaves these columns out for a stored row).
 *
 * @method BrowserDownload find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method BrowserDownloads findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 * @method DBBrowserDownload getEntityRepoClassInstance()
 * @method DBBrowserDownloads getEntitySetRepoClassInstance()
 */
class BrowserDownloadsService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = BrowserDownload::class;

    /** @var int[] Seconds before the next try after a failed worker run (1st, 2nd, 3rd failure); the 4th ends the job */
    public const array SLICE_RETRY_DELAYS_SECONDS = [60, 300, 900];

    /** @var string Why a job without a resolvable operator ended */
    public const string NO_OPERATOR_REASON = 'the account that started the download no longer exists; what was stored stays';

    /** @var string The reason of the operator's stop (`getWebDownload stop`) */
    public const string STOPPED_BY_OPERATOR_REASON = 'stopped by the operator';

    /**
     * @var string The refusal of a resume that cannot continue: the job saves the page of the conversation's browser
     *      session (`via` session) and that session has ended or shows another page (`%1$s` = the job's key, `%2$s` =
     *      the page's address). Its renderer state is gone, so each open page would only fail; the text names what to
     *      do instead.
     */
    public const string SESSION_ENDED_RESUME_REFUSAL = 'Download %1$s cannot be resumed: it saves the page of a browser session that has ended or shows another page now, and only that session holds the page. Save it again: saveWebPage with url %2$s (or browserNavigate to it, then saveWebPage without url).';

    /**
     * @var int Seconds after the end of a tool call's detach window during which a worker run it queued still starts no
     *      background job of its own: the call starts it as the window ends ({@see runJobInWorkerWithinWindow()})
     */
    public const int TOOL_CALL_WINDOW_GRACE_SECONDS = 30;

    /** @var int The tool call reads its job this often while it waits in the detach window */
    public const int WINDOW_POLL_MILLISECONDS = 500;

    /** @var string The reason of a job whose first worker run could not be queued by the tool call */
    public const string NOT_QUEUED_REASON = 'its worker run could not be queued; resume continues it';

    /** @var string The reason of the admin's stop */
    public const string STOPPED_BY_ADMINISTRATOR_REASON = 'stopped by an administrator';

    /** @var string The reason of a stall (`%d` = minutes without progress) */
    public const string STALLED_REASON_FORMAT = 'no progress for %d minutes';

    /**
     * @var string[] The columns a save of a stored row writes: everything except the state (`state`, `reason`,
     * `finishedAt`), which only {@see changeJobState()} changes
     */
    public const array WORK_COLUMNS = [
        'kind', 'conversationId', 'agentSpaceId', 'accountId', 'workspaceKey', 'toolName', 'startUrl', 'via', 'folderPath',
        'parameters', 'sessionKey', 'pageCount', 'pagesDone', 'fileCount', 'filesDone', 'failedCount', 'bytesStored',
        'lastProgressAt',
    ];

    /**
     * Creates a job and its first rows: a page per URL (a page job), the start page (a site), a file per URL (a file
     * job), or one page for the browser session's page as it is now (`$sessionKey`, no URL).
     * @param string $kind
     * @param BrowserFileSinkContext $browserFileSinkContext
     * @param string[] $urls
     * @param BrowserDownloadParameters $browserDownloadParameters
     * @param string|null $sessionKey the conversation's renderer session (a page of the session)
     * @param string|null $sessionPageUrl that session's current URL
     * @param string|null $folderPath a folder the operator named (file or site job)
     * @return BrowserDownload
     * @throws BadRequestException
     */
    public function createJob(
        string $kind,
        BrowserFileSinkContext $browserFileSinkContext,
        array $urls,
        BrowserDownloadParameters $browserDownloadParameters,
        ?string $sessionKey = null,
        ?string $sessionPageUrl = null,
        ?string $folderPath = null
    ): BrowserDownload {
        $firstUrl = $urls[0] ?? $sessionPageUrl;
        if ($firstUrl === null) {
            throw new BadRequestException('A download needs a URL, or an open browser session for its page.');
        }
        $browserDownload = BrowserDownload::newInstance();
        $browserDownload->kind = $kind;
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->conversationId = $browserFileSinkContext->conversationId;
        $browserDownload->agentSpaceId = $browserFileSinkContext->agentSpaceId;
        $browserDownload->accountId = $browserFileSinkContext->accountId;
        $browserDownload->workspaceKey = $browserFileSinkContext->workspaceKey;
        $browserDownload->toolName = $browserFileSinkContext->toolName;
        $browserDownload->startUrl = mb_substr($firstUrl, 0, 2048);
        $browserDownload->via = $urls === [] ? BrowserDownload::VIA_SESSION : BrowserDownload::VIA_URL;
        $browserDownload->sessionKey = $urls === [] ? $sessionKey : null;
        $browserDownload->parameters = $browserDownloadParameters;
        $browserDownload->folderPath = $folderPath ?? $this->getBrowserFileSinksService()->buildWebFolder($firstUrl) . ($kind === BrowserDownload::KIND_FILES ? '/files' : '');
        $browserDownload->lastProgressAt = new DateTime();
        $browserDownload = $this->saveJob($browserDownload);
        if ($kind === BrowserDownload::KIND_FILES) {
            $browserDownloadFilesService = $this->getBrowserDownloadFilesService();
            foreach ($urls as $url) {
                $browserDownloadFile = BrowserDownloadFile::newInstance();
                $browserDownloadFile->browserDownloadId = (int)$browserDownload->id;
                $browserDownloadFile->accountId = $browserDownload->accountId;
                $browserDownloadFile->sourceUrl = mb_substr($url, 0, 2048);
                $browserDownloadFile->role = 'other';
                $browserDownloadFile->name = $this->getBrowserFileSinksService()->sanitizeFileName(basename((string)parse_url($url, PHP_URL_PATH)), 'download');
                $browserDownloadFilesService->addFile($browserDownloadFile);
            }
        } else {
            $browserDownloadPagesService = $this->getBrowserDownloadPagesService();
            foreach ($urls === [] ? [$firstUrl] : ($kind === BrowserDownload::KIND_SITE ? [$firstUrl] : $urls) as $url) {
                $browserDownloadPagesService->addPageUnlessKnown($browserDownload, $url, 0);
            }
        }
        return $this->refreshCounters($browserDownload);
    }

    /**
     * Creates a job of files the conversation's renderer session holds already (a page snapshot, saved assets, logo
     * files, a click download): one page row, CAPTURED with the capture id and the folder the files go to, and a row
     * per file (the files the renderer left out as failed rows with its reason). {@see runJob()} then takes the held
     * bytes and stores them under their names; nothing is captured again.
     * @param string $kind {@see BrowserDownload::KIND_SNAPSHOT} or {@see BrowserDownload::KIND_ASSETS}
     * @param string $sessionKey the conversation's renderer session
     * @param string $pageUrl the session page the files come from
     * @param BrowserCapture $browserCapture the renderer's answer (capture id, files, skipped files)
     * @param string $folderPath the folder the files go to (a snapshot: its folder; files under their paths below it)
     * @throws BadRequestException
     */
    public function createJobOfHeldFiles(
        string $kind,
        BrowserFileSinkContext $browserFileSinkContext,
        string $sessionKey,
        string $pageUrl,
        BrowserCapture $browserCapture,
        string $folderPath,
        ?string $pageTitle = null
    ): BrowserDownload {
        if (!in_array($kind, BrowserDownload::HELD_FILE_KINDS, true)) {
            throw new BadRequestException('A job of held files is a snapshot or a save of assets.');
        }
        $browserDownload = BrowserDownload::newInstance();
        $browserDownload->kind = $kind;
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->conversationId = $browserFileSinkContext->conversationId;
        $browserDownload->agentSpaceId = $browserFileSinkContext->agentSpaceId;
        $browserDownload->accountId = $browserFileSinkContext->accountId;
        $browserDownload->workspaceKey = $browserFileSinkContext->workspaceKey;
        $browserDownload->toolName = $browserFileSinkContext->toolName;
        $browserDownload->startUrl = mb_substr($pageUrl, 0, 2048);
        $browserDownload->via = BrowserDownload::VIA_SESSION;
        $browserDownload->sessionKey = $sessionKey;
        $browserDownload->parameters = new BrowserDownloadParameters();
        $browserDownload->folderPath = mb_substr($folderPath, 0, 1024);
        $browserDownload->lastProgressAt = new DateTime();
        $browserDownload = $this->saveJob($browserDownload);
        $browserDownloadPage = BrowserDownloadPage::newInstance();
        $browserDownloadPage->browserDownloadId = (int)$browserDownload->id;
        $browserDownloadPage->accountId = $browserDownload->accountId;
        $normalizedUrl = BrowserDownloadPagesService::normalizePageUrl($pageUrl);
        $browserDownloadPage->url = mb_substr($normalizedUrl, 0, 2048);
        $browserDownloadPage->urlHash = hash('sha256', $normalizedUrl);
        $browserDownloadPage->depth = 0;
        $browserDownloadPage->finalUrl = mb_substr((string)($browserCapture->page?->url ?? $pageUrl), 0, 2048);
        $browserDownloadPage->statusCode = $browserCapture->page?->statusCode;
        $pageTitle ??= $browserCapture->page?->title;
        $browserDownloadPage->title = $pageTitle !== null ? mb_substr($pageTitle, 0, 512) : null;
        $browserDownloadPage->folderPath = mb_substr($folderPath, 0, 1024);
        $browserDownloadPage->captureId = $browserCapture->captureId;
        $browserDownloadPage->state = BrowserDownloadPage::STATE_CAPTURED;
        $browserDownloadPage = $this->getBrowserDownloadPagesService()->savePage($browserDownloadPage);
        $this->getBrowserDownloadWorkService()->addFileRowsOfCapture($browserDownload, $browserDownloadPage, $browserCapture->files, $browserCapture);
        return $this->refreshCounters($browserDownload);
    }

    /** The newest download job of a conversation (any state); null when it has none */
    public function findNewestJobOfConversation(?int $conversationId): ?BrowserDownload
    {
        if ($conversationId === null) {
            return null;
        }
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.conversationId = :conversationId")
            ->setParameter('conversationId', $conversationId)
            ->orderBy("{$baseModelAlias}.id", 'DESC')
            ->setMaxResults(1);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $browserDownload = $repoClass->find($queryBuilder, false);
            return $browserDownload instanceof BrowserDownload ? $browserDownload : null;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * Works on the job for at most `$seconds` (a tool call's detach window or a worker slice); when work is left and
     * `$queueRest` is set, queues the next worker run. A job that ends in a worker run ends its background job
     * ({@see endBackgroundJob()}: the conversation is notified once, by ddd-agents).
     *
     * @param int|null $toolCallWindowEndsAt the end of the detach window of the tool call that waits for this run
     *        ({@see BrowserDownloadMessage::$toolCallWindowEndsAt}); handed on to the next run while it holds
     */
    public function runJob(BrowserDownload $browserDownload, int $seconds, bool $queueRest = true, bool $isWorkerRun = false, ?int $toolCallWindowEndsAt = null): BrowserDownload
    {
        if (!$browserDownload->isRunning()) {
            return $browserDownload;
        }
        $browserDownloadSliceResult = $this->getBrowserDownloadWorkService()->runSlice($browserDownload, $seconds, !$isWorkerRun);
        $browserDownload = $this->refreshCounters($browserDownload);
        if ($isWorkerRun) {
            // before the background job may end: what this slice stored goes into the conversation's file list
            $this->recordFilesOfBackgroundJob($browserDownload);
        }
        if ($browserDownloadSliceResult->isFinished) {
            $this->refreshScanStates($browserDownload);
            $browserDownload = $this->finishJob($browserDownload, BrowserDownload::STATE_DONE, null);
            if ($isWorkerRun && $browserDownload->state === BrowserDownload::STATE_DONE) {
                $this->endBackgroundJob($browserDownload);
            }
            return $browserDownload;
        }
        if ($queueRest && $browserDownload->isRunning()) {
            $this->queueJob(
                $browserDownload,
                $browserDownloadSliceResult->waitSeconds,
                0,
                $this->isWithinToolCallWindow($toolCallWindowEndsAt) ? $toolCallWindowEndsAt : null
            );
        }
        return $browserDownload;
    }

    /**
     * Queues the next worker run of the job (after `$waitSeconds`); `$failedSliceCount` counts the worker runs before
     * it that failed in a row (0 after a run that worked)
     *
     * @param int|null $toolCallWindowEndsAt the end of the detach window of the tool call that waits for the run
     *        ({@see BrowserDownloadMessage::$toolCallWindowEndsAt})
     */
    public function queueJob(BrowserDownload $browserDownload, int $waitSeconds = 0, int $failedSliceCount = 0, ?int $toolCallWindowEndsAt = null): void
    {
        $browserDownloadMessage = new BrowserDownloadMessage((int)$browserDownload->id, $failedSliceCount, $toolCallWindowEndsAt);
        $browserDownloadMessage->dispatch($waitSeconds > 0 ? [new DelayStamp($waitSeconds * 1000)] : []);
    }

    /**
     * A tool call's run of the job in the worker: the first worker run is queued at once (marked with the end of the
     * window, so it starts no background job of its own) and the call reads the job every
     * {@see WINDOW_POLL_MILLISECONDS} until it ended or `$seconds` passed. Answers the job as stored: ended (the call
     * answers its result in the step) or still RUNNING (the call starts its background job,
     * {@see BrowserDownloadBackgroundJobsService::detachDownloadRunningInWorker()}). The call itself never waits for a
     * renderer answer, so it returns within the window whatever a page capture takes (up to
     * {@see BrowserRendererService::CAPTURE_TIMEOUT_SECONDS}). A run that cannot be queued stops the job
     * ({@see NOT_QUEUED_REASON}, resumable) and the failure goes on.
     *
     * @throws Throwable the worker run could not be queued
     */
    public function runJobInWorkerWithinWindow(BrowserDownload $browserDownload, int $seconds): BrowserDownload
    {
        if (!$browserDownload->isRunning()) {
            return $browserDownload;
        }
        $windowEndsAt = $this->currentTime() + max(1, $seconds);
        try {
            $this->queueJob($browserDownload, 0, 0, (int)ceil($windowEndsAt));
        } catch (Throwable $queueFailure) {
            $this->stopJob($browserDownload, static::NOT_QUEUED_REASON);
            throw $queueFailure;
        }
        while (true) {
            $storedDownload = $this->findWithoutRights((int)$browserDownload->id);
            if ($storedDownload === null) {
                return $browserDownload;
            }
            $browserDownload = $storedDownload;
            if (!$browserDownload->isRunning() || $this->currentTime() >= $windowEndsAt) {
                return $browserDownload;
            }
            $this->pauseMilliseconds((int)min(static::WINDOW_POLL_MILLISECONDS, max(1, ($windowEndsAt - $this->currentTime()) * 1000)));
        }
    }

    /**
     * Whether a worker run marked with `$toolCallWindowEndsAt` still belongs to the tool call that waits for it: before
     * the end of the window plus {@see TOOL_CALL_WINDOW_GRACE_SECONDS}
     */
    public function isWithinToolCallWindow(?int $toolCallWindowEndsAt): bool
    {
        return $toolCallWindowEndsAt !== null && $this->currentTime() < $toolCallWindowEndsAt + static::TOOL_CALL_WINDOW_GRACE_SECONDS;
    }

    /**
     * One time slice of a running job in the worker ({@see BrowserDownloadHandler}). The slice runs as the job's
     * operator (the account that started it): the job's own rows are read and written without row rights (they belong
     * to the job, and a cron's message carries no account), while the file sink stores into the drive in the operator's
     * own USER context, never SYSTEM. A job whose operator no longer resolves ends FAILED at once with
     * {@see NO_OPERATOR_REASON} and ends its background job; it never runs on without an operator. Before the slice the
     * job's background job is made sure ({@see ensureBackgroundJob()}: a job started before the move to the
     * background jobs of ddd-agents gets one here; a job whose background job was stopped is stopped). A slice that
     * throws goes to {@see handleFailedSlice()} (queued again, or FAILED after the last try).
     *
     * A run queued by a tool call that still waits in its detach window ({@see isWithinToolCallWindow()}) leaves the
     * background job to that call: the call answers a job that ends in the window in its step (no notification), or
     * starts the background job when the window ends; a run after the window (and its grace) makes sure as above, so a
     * call that died in the window still gets its job reported.
     *
     * @param int $failedSliceCount the worker runs before this one that failed in a row
     * @param int|null $toolCallWindowEndsAt the end of the detach window of the tool call that queued the run
     */
    public function runWorkerSlice(BrowserDownload $browserDownload, int $sliceSeconds, int $failedSliceCount, ?int $toolCallWindowEndsAt = null): BrowserDownload
    {
        $operatorAccount = $this->findOperatorAccount($browserDownload);
        if (!$operatorAccount instanceof Account) {
            DDDService::instance()->getLogger()->warning("Download job {$browserDownload->id} failed: its operator (account {$browserDownload->accountId}) no longer exists");
            $browserDownload = $this->abortJob($browserDownload, static::NO_OPERATOR_REASON);
            if ($browserDownload->state === BrowserDownload::STATE_FAILED) {
                $this->endBackgroundJob($browserDownload);
            }
            return $browserDownload;
        }
        if (!$this->isWithinToolCallWindow($toolCallWindowEndsAt) && !$this->ensureBackgroundJob($browserDownload)) {
            return $this->findWithoutRights((int)$browserDownload->id) ?? $browserDownload;
        }
        $this->actAsOperator($operatorAccount);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return $this->runJob($browserDownload, $sliceSeconds, queueRest: true, isWorkerRun: true, toolCallWindowEndsAt: $toolCallWindowEndsAt);
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning("Download job {$browserDownload->id} (failed run {$failedSliceCount}): " . (new ReflectionClass($throwable))->getShortName() . ': ' . mb_substr($throwable->getMessage(), 0, 500));
            // the row as stored: the failed run may have left the object half changed
            $storedDownload = $this->findWithoutRights((int)$browserDownload->id) ?? $browserDownload;
            return $this->handleFailedSlice($storedDownload, $failedSliceCount, $throwable);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * A worker run of the job failed (it threw): the job is queued again after 60 s, 5 min and 15 min; the fourth
     * failure in a row ends it FAILED with the reason (its background job ends FAILED: the conversation is notified).
     * What is stored stays.
     */
    public function handleFailedSlice(BrowserDownload $browserDownload, int $failedSliceCount, Throwable $throwable): BrowserDownload
    {
        if (!$browserDownload->isRunning()) {
            return $browserDownload;
        }
        $failureText = (new ReflectionClass($throwable))->getShortName() . ': ' . mb_substr($throwable->getMessage(), 0, 200);
        if ($failedSliceCount < count(static::SLICE_RETRY_DELAYS_SECONDS)) {
            $browserDownload->reason = mb_substr(sprintf('worker run %d failed (%s); it is tried again', $failedSliceCount + 1, $failureText), 0, 1000);
            $browserDownload = $this->saveJob($browserDownload);
            $this->queueJob($browserDownload, static::SLICE_RETRY_DELAYS_SECONDS[$failedSliceCount], $failedSliceCount + 1);
            return $browserDownload;
        }
        $browserDownload = $this->refreshCounters($browserDownload);
        $browserDownload = $this->finishJob($browserDownload, BrowserDownload::STATE_FAILED, sprintf('%d worker runs in a row failed, the last with %s; what was stored stays', $failedSliceCount + 1, $failureText));
        if ($browserDownload->state === BrowserDownload::STATE_FAILED) {
            $this->endBackgroundJob($browserDownload);
        }
        return $browserDownload;
    }

    /** Asks the drive again for the files whose malware scan was pending and updates the job's counters */
    public function refreshScanStates(BrowserDownload $browserDownload): BrowserDownload
    {
        if ($this->getBrowserDownloadWorkService()->refreshPendingScans($browserDownload) === 0) {
            return $browserDownload;
        }
        return $this->refreshCounters($browserDownload);
    }

    /**
     * Stops a running job; what is stored stays and `resume` continues it. The one stop of every caller: the operator's
     * `getWebDownload stop`, the admin, and the stop hook of its background job
     * ({@see \DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService::cancel()}:
     * a stopped, cancelled or deleted conversation, the time limit). A job that is no longer running is left as it is.
     */
    public function stopJob(BrowserDownload $browserDownload, string $reason = self::STOPPED_BY_OPERATOR_REASON): BrowserDownload
    {
        if (!$this->changeJobState($browserDownload, [BrowserDownload::STATE_RUNNING], BrowserDownload::STATE_STOPPED, $reason)) {
            return $this->findWithoutRights((int)$browserDownload->id) ?? $browserDownload;
        }
        $this->closeRendererSession($browserDownload);
        return $browserDownload;
    }

    /**
     * Continues a stopped or stalled job where it stood (files at their offset). Answers whether this call resumed it
     * (false: it was in another state, nothing changed). Queuing the worker run and starting the background job is the
     * caller's ({@see resumeJobByAdministrator()}, the `getWebDownload resume` of the tool).
     */
    public function resumeJob(BrowserDownload $browserDownload): bool
    {
        return $this->changeJobState($browserDownload, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], BrowserDownload::STATE_RUNNING, null);
    }

    /**
     * Why a resume of the job cannot continue, or null when it can: a job saved from the conversation's browser session
     * (`via` session) with a page still to capture needs that very session showing that page; when the session has ended
     * (no open session, another session, the job's key gone) or shows another address, every open page would only fail.
     * The text names what to do instead ({@see SESSION_ENDED_RESUME_REFUSAL}). A job saved by address opens a new
     * session of its own and is always resumable; so are the files of a page already captured (a file the renderer no
     * longer holds is fetched by its address).
     */
    public function findResumeRefusal(BrowserDownload $browserDownload): ?string
    {
        if ($browserDownload->via !== BrowserDownload::VIA_SESSION
            || $this->getBrowserDownloadPagesService()->countPages((int)$browserDownload->id, [BrowserDownloadPage::STATE_PENDING]) === 0
        ) {
            return null;
        }
        $openSession = $this->getBrowserDownloadWorkService()->findOpenSessionOfJobConversation($browserDownload);
        $isSameSession = $browserDownload->sessionKey !== null && $openSession !== null && $openSession->sessionKey === $browserDownload->sessionKey;
        $showsTheSamePage = $openSession === null || $openSession->currentUrl === null || $openSession->currentUrl === $browserDownload->startUrl;
        if ($isSameSession && $showsTheSamePage) {
            return null;
        }
        return sprintf(static::SESSION_ENDED_RESUME_REFUSAL, $browserDownload->getPublicKey(), (string)$browserDownload->startUrl);
    }

    /**
     * Whether a job has work left: a page still to capture or to finish (PENDING, CAPTURED), or a file still to fetch
     * or to store (PENDING, TRANSFERRING). A job whose files are all stored, failed or held back by the drive has none.
     */
    public function hasOpenWork(BrowserDownload $browserDownload): bool
    {
        $browserDownloadId = (int)$browserDownload->id;
        return $this->getBrowserDownloadPagesService()->countPages($browserDownloadId, [BrowserDownloadPage::STATE_PENDING, BrowserDownloadPage::STATE_CAPTURED]) > 0
            || $this->getBrowserDownloadFilesService()->findOpenFiles($browserDownloadId, null, 1)->count() > 0;
    }

    /**
     * A resumed (RUNNING) job with no work left ends at once instead of running on as a background job that has
     * nothing to do: DONE, its failed pages and files named with their reasons in the answer and the report. Answers
     * the ended job, or null when work is left (or the job is no longer running).
     */
    public function finishJobWithoutOpenWork(BrowserDownload $browserDownload): ?BrowserDownload
    {
        if (!$browserDownload->isRunning() || $this->hasOpenWork($browserDownload)) {
            return null;
        }
        $this->refreshScanStates($browserDownload);
        $browserDownload = $this->refreshCounters($browserDownload);
        return $this->finishJob($browserDownload, BrowserDownload::STATE_DONE, null);
    }

    /**
     * Ends the running job: state, end time, the renderer session closed, the site list. A job that is no longer running
     * (a stop or a stall mark came first) keeps its state: the stored row is answered and nothing else happens.
     */
    public function finishJob(BrowserDownload $browserDownload, string $state, ?string $reason): BrowserDownload
    {
        if (!$this->changeJobState($browserDownload, [BrowserDownload::STATE_RUNNING], $state, $reason)) {
            return $this->findWithoutRights((int)$browserDownload->id) ?? $browserDownload;
        }
        if ($browserDownload->via === BrowserDownload::VIA_URL) {
            $this->closeRendererSession($browserDownload);
        }
        if ($browserDownload->kind === BrowserDownload::KIND_SITE) {
            $this->getBrowserDownloadWorkService()->storeSiteList($browserDownload);
        }
        return $browserDownload;
    }

    /**
     * Ends a running job FAILED without touching the drive (no site list): the job cannot go on at all, e.g. its
     * operator is gone. The renderer session is closed; what was stored stays.
     */
    public function abortJob(BrowserDownload $browserDownload, string $reason): BrowserDownload
    {
        if (!$this->changeJobState($browserDownload, [BrowserDownload::STATE_RUNNING], BrowserDownload::STATE_FAILED, $reason)) {
            return $this->findWithoutRights((int)$browserDownload->id) ?? $browserDownload;
        }
        if ($browserDownload->via === BrowserDownload::VIA_URL) {
            $this->closeRendererSession($browserDownload);
        }
        return $browserDownload;
    }

    /**
     * Marks a running job without progress for `stallTimeoutSeconds` STALLED (resumable). Asked by the reading of its
     * background job and by the stall pass of the purge run ({@see markStalledJobsWithoutWorker()}); the condition on `lastProgressAt` is part of the UPDATE, so a slice that just made progress wins.
     * Answers whether this call marked it.
     */
    public function markJobStalledIfWithoutProgress(BrowserDownload $browserDownload): bool
    {
        $stallSeconds = static::findStallTimeoutSeconds();
        $progressBefore = (new DateTime())->modify('-' . $stallSeconds . ' seconds');
        if (($browserDownload->lastProgressAt ?? null) !== null && $browserDownload->lastProgressAt->getTimestamp() >= $progressBefore->getTimestamp()) {
            return false;
        }
        return $this->changeJobState(
            $browserDownload,
            [BrowserDownload::STATE_RUNNING],
            BrowserDownload::STATE_STALLED,
            sprintf(static::STALLED_REASON_FORMAT, intdiv($stallSeconds, 60)),
            $progressBefore
        );
    }

    /**
     * The maintenance pass of the daily purge run: RUNNING jobs without progress for `stallTimeoutSeconds` whose worker
     * chain is gone (no slice comes to read them). Beside ddd-agents a job of a conversation goes through
     * {@see BrowserDownloadBackgroundJobsService::markStalledDownloadWithoutBackgroundJob()} (one with a running background
     * job is left to its check; one without is marked STALLED and reported once); any other job is marked STALLED.
     * At most `$limit` jobs per run; a job that fails is logged and the others go on.
     *
     * @return int The jobs this run marked STALLED
     */
    public function markStalledJobsWithoutWorker(int $limit = 200): int
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder = $repoClass::createQueryBuilder(true)
            ->andWhere("{$baseModelAlias}.state = :runningState")
            ->andWhere("({$baseModelAlias}.lastProgressAt IS NULL OR {$baseModelAlias}.lastProgressAt < :progressBefore)")
            ->setParameter('runningState', BrowserDownload::STATE_RUNNING)
            ->setParameter('progressBefore', (new DateTime())->modify('-' . static::findStallTimeoutSeconds() . ' seconds'))
            ->orderBy("{$baseModelAlias}.id", 'ASC')
            ->setMaxResults($limit);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $stalledCandidates = $this->getEntitySetRepoClassInstance()->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $markedCount = 0;
        foreach ($stalledCandidates?->getElements() ?? [] as $browserDownload) {
            try {
                $isMarked = $this->hasBackgroundJobs() && $browserDownload->conversationId !== null
                    ? $this->getBrowserDownloadBackgroundJobsService()->markStalledDownloadWithoutBackgroundJob($browserDownload)
                    : $this->markJobStalledIfWithoutProgress($browserDownload);
                $markedCount += $isMarked ? 1 : 0;
            } catch (Throwable $markFailure) {
                $this->logStallMarkFailure($browserDownload, $markFailure);
            }
        }
        return $markedCount;
    }

    /** Seconds without progress after which a running job is STALLED (`AI.Browser.downloads.stallTimeoutSeconds`, at least 60) */
    public static function findStallTimeoutSeconds(): int
    {
        return max(60, (int)(Config::get('AI.Browser.downloads.stallTimeoutSeconds') ?? 1800));
    }

    /**
     * The one writer of a job's state: one conditional UPDATE `SET state, reason, finishedAt WHERE id AND state IN
     * (:fromStates)` (DQL, MariaDB and PostgreSQL), and `lastProgressAt` on a resume. An end state (DONE, FAILED) sets
     * `finishedAt`, every other state clears it. Answers whether this call won the transition; then the object carries
     * the new state (the stored row is forgotten by the entity registry), otherwise the object is unchanged.
     *
     * @param string[] $fromStates
     * @param DateTime|null $progressBefore only a row whose `lastProgressAt` is older (or unset) changes (the stall mark)
     */
    public function changeJobState(BrowserDownload $browserDownload, array $fromStates, string $toState, ?string $reason, ?DateTime $progressBefore = null): bool
    {
        if (!isset($browserDownload->id) || !in_array($browserDownload->state, $fromStates, true)) {
            return false;
        }
        $now = new DateTime();
        $reason = $reason !== null ? mb_substr($reason, 0, 1000) : null;
        $finishedAt = in_array($toState, [BrowserDownload::STATE_DONE, BrowserDownload::STATE_FAILED], true) ? $now : null;
        $repoClass = $this->getEntityRepoClassInstance();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder = $repoClass::createQueryBuilder()
            ->update($repoClass::BASE_ORM_MODEL, $baseModelAlias)
            ->set("{$baseModelAlias}.state", ':toState')
            ->set("{$baseModelAlias}.reason", ':reason')
            ->set("{$baseModelAlias}.finishedAt", ':finishedAt')
            ->andWhere("{$baseModelAlias}.id = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.state IN (:fromStates)")
            ->setParameter('toState', $toState)
            ->setParameter('reason', $reason)
            ->setParameter('finishedAt', $finishedAt)
            ->setParameter('browserDownloadId', (int)$browserDownload->id)
            ->setParameter('fromStates', $fromStates);
        if ($toState === BrowserDownload::STATE_RUNNING) {
            $queryBuilder->set("{$baseModelAlias}.lastProgressAt", ':lastProgressAt')->setParameter('lastProgressAt', $now);
        }
        if ($progressBefore !== null) {
            $queryBuilder->andWhere("({$baseModelAlias}.lastProgressAt IS NULL OR {$baseModelAlias}.lastProgressAt < :progressBefore)")
                ->setParameter('progressBefore', $progressBefore);
        }
        $changedRows = (int)$queryBuilder->getQuery()->execute();
        DoctrineEntityRegistry::getInstance()->forgetEntity($repoClass::class, (int)$browserDownload->id);
        if ($changedRows !== 1) {
            return false;
        }
        $this->applyStateChange($browserDownload, $toState, $reason, $finishedAt, $toState === BrowserDownload::STATE_RUNNING ? $now : null);
        return true;
    }

    /**
     * The admin's stop: beside ddd-agents through the background job (CANCELLED, notified without waking the
     * conversation, {@see BrowserDownloadBackgroundJobsService::stopDownloadByAdministrator()}), otherwise
     * {@see stopJob()}.
     */
    public function stopJobByAdministrator(BrowserDownload $browserDownload): BrowserDownload
    {
        if (!$this->hasBackgroundJobs()) {
            return $this->stopJob($browserDownload, static::STOPPED_BY_ADMINISTRATOR_REASON);
        }
        return $this->getBrowserDownloadBackgroundJobsService()->stopDownloadByAdministrator($browserDownload);
    }

    /**
     * The admin's resume: continues the job, starts its background job of the conversation (beside ddd-agents) and
     * queues its next worker run. A refused background job (the conversation is deleted, too many jobs) leaves the job
     * STOPPED with the refusal as its reason.
     *
     * @throws ConflictException the job is neither stopped nor stalled, it cannot continue ({@see findResumeRefusal()}),
     *         or its background job was refused
     */
    public function resumeJobByAdministrator(BrowserDownload $browserDownload): BrowserDownload
    {
        $resumeRefusal = in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true) ? $this->findResumeRefusal($browserDownload) : null;
        if ($resumeRefusal !== null) {
            throw new ConflictException($resumeRefusal);
        }
        if (!$this->resumeJob($browserDownload)) {
            throw new ConflictException('Only a stopped or stalled download job can be resumed.');
        }
        $finishedDownload = $this->finishJobWithoutOpenWork($browserDownload);
        if ($finishedDownload !== null) {
            return $finishedDownload;
        }
        if ($this->hasBackgroundJobs() && $browserDownload->conversationId !== null) {
            $refusalText = $this->getBrowserDownloadBackgroundJobsService()->startBackgroundJobOfConversation($browserDownload);
            if ($refusalText !== null) {
                throw new ConflictException('The download job was not resumed: ' . $refusalText);
            }
        }
        $this->queueJob($browserDownload);
        return $browserDownload;
    }

    /** The counters from the rows (robust against a lost run) */
    public function refreshCounters(BrowserDownload $browserDownload): BrowserDownload
    {
        $browserDownloadId = (int)$browserDownload->id;
        $browserDownloadPagesService = $this->getBrowserDownloadPagesService();
        $browserDownloadFilesService = $this->getBrowserDownloadFilesService();
        $browserDownload->pageCount = $browserDownloadPagesService->countPages($browserDownloadId);
        $browserDownload->pagesDone = $browserDownloadPagesService->countPages($browserDownloadId, [BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_REPEATED, BrowserDownloadPage::STATE_FAILED]);
        $browserDownload->fileCount = $browserDownloadFilesService->countFiles($browserDownloadId);
        $browserDownload->filesDone = $browserDownloadFilesService->countFiles($browserDownloadId, [BrowserDownloadFile::STATE_STORED, BrowserDownloadFile::STATE_SCAN_PENDING, BrowserDownloadFile::STATE_DUPLICATE, BrowserDownloadFile::STATE_LOCKED, BrowserDownloadFile::STATE_QUARANTINED, BrowserDownloadFile::STATE_FAILED]);
        $browserDownload->failedCount = $browserDownloadPagesService->countPages($browserDownloadId, [BrowserDownloadPage::STATE_FAILED])
            + $browserDownloadFilesService->countFiles($browserDownloadId, [BrowserDownloadFile::STATE_FAILED, BrowserDownloadFile::STATE_QUARANTINED]);
        $browserDownload->bytesStored = $browserDownloadFilesService->sumStoredBytes($browserDownloadId);
        return $this->saveJob($browserDownload);
    }

    /** The job of a conversation by its public key (`dl-42`); null when it is not one of the conversation's */
    public function findJobOfConversation(string $publicKey, ?int $conversationId): ?BrowserDownload
    {
        $browserDownloadId = BrowserDownload::parsePublicKey($publicKey);
        if ($browserDownloadId === null || $conversationId === null) {
            return null;
        }
        $browserDownload = $this->findWithoutRights($browserDownloadId);
        return $browserDownload !== null && (int)$browserDownload->conversationId === $conversationId ? $browserDownload : null;
    }

    public function findWithoutRights(int $browserDownloadId): ?BrowserDownload
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $browserDownload = $this->find($browserDownloadId, false);
            return $browserDownload instanceof BrowserDownload ? $browserDownload : null;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * Deletes the rows of jobs that ended before `$endedBefore` (the files in the drive stay). Answers how many jobs.
     */
    public function purgeJobsEndedBefore(DateTime $endedBefore, bool $isDryRun = false): int
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.state <> :runningState")
            ->andWhere("COALESCE({$baseModelAlias}.finishedAt, {$baseModelAlias}.updated) < :endedBefore")
            ->setParameter('runningState', BrowserDownload::STATE_RUNNING)
            ->setParameter('endedBefore', $endedBefore)
            ->setMaxResults(1000);
        $purgedCount = 0;
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            foreach ($this->getEntitySetRepoClassInstance()->find($queryBuilder, false)->getElements() as $browserDownload) {
                $purgedCount++;
                if ($isDryRun) {
                    continue;
                }
                foreach ([DBBrowserDownloadFile::class, DBBrowserDownloadPage::class] as $rowRepoClass) {
                    $deleteBuilder = $rowRepoClass::createQueryBuilder();
                    $rowAlias = $rowRepoClass::getBaseModelAlias();
                    $deleteBuilder->delete($rowRepoClass::BASE_ORM_MODEL, $rowAlias)
                        ->andWhere("{$rowAlias}.browserDownloadId = :browserDownloadId")
                        ->setParameter('browserDownloadId', (int)$browserDownload->id)
                        ->getQuery()->execute();
                }
                $browserDownload->delete();
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $purgedCount;
    }

    /**
     * Ends the background job of a job that ended in a worker run (DONE or FAILED): ddd-agents ends it once and notifies
     * the conversation ({@see BrowserDownloadBackgroundJobsService::endBackgroundJobOfDownload()}). Without ddd-agents,
     * or for a job without a conversation, nothing happens.
     */
    public function endBackgroundJob(BrowserDownload $browserDownload): void
    {
        if (!$this->hasBackgroundJobs() || $browserDownload->conversationId === null) {
            return;
        }
        $this->getBrowserDownloadBackgroundJobsService()->endBackgroundJobOfDownload($browserDownload);
    }

    /**
     * Before a worker slice: whether the job may go on under its background job
     * ({@see BrowserDownloadBackgroundJobsService::ensureBackgroundJobOfRunningDownload()}). Without ddd-agents, or for a
     * job without a conversation, it always may.
     */
    public function ensureBackgroundJob(BrowserDownload $browserDownload): bool
    {
        if (!$this->hasBackgroundJobs() || $browserDownload->conversationId === null) {
            return true;
        }
        return $this->getBrowserDownloadBackgroundJobsService()->ensureBackgroundJobOfRunningDownload($browserDownload);
    }

    /**
     * Saves the job. A new row is written whole; a stored row gets every column except its state (`state`, `reason`,
     * `finishedAt`), which only {@see changeJobState()} writes, so a slice never writes over a stop. The reason of a
     * running job (a renderer that cannot be reached, a failed run that is tried again) is written only while the stored
     * row is still RUNNING.
     */
    public function saveJob(BrowserDownload $browserDownload): BrowserDownload
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            if (!isset($browserDownload->id)) {
                /** @var BrowserDownload $savedDownload */
                $savedDownload = $browserDownload->update();
                return $savedDownload;
            }
            $browserDownload->updatePartialIgnoringRights(...static::WORK_COLUMNS);
            if ($browserDownload->isRunning()) {
                $this->writeReasonWhileRunning($browserDownload);
            }
            return $browserDownload;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /** Writes the reason of a running job, conditional on the stored row still being RUNNING */
    protected function writeReasonWhileRunning(BrowserDownload $browserDownload): void
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $repoClass::createQueryBuilder()
            ->update($repoClass::BASE_ORM_MODEL, $baseModelAlias)
            ->set("{$baseModelAlias}.reason", ':reason')
            ->andWhere("{$baseModelAlias}.id = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.state = :runningState")
            ->setParameter('reason', $browserDownload->reason !== null ? mb_substr($browserDownload->reason, 0, 1000) : null)
            ->setParameter('browserDownloadId', (int)$browserDownload->id)
            ->setParameter('runningState', BrowserDownload::STATE_RUNNING)
            ->getQuery()->execute();
        DoctrineEntityRegistry::getInstance()->forgetEntity($repoClass::class, (int)$browserDownload->id);
    }

    /** A job the stall pass could not mark: logged to the issues log, the pass goes on with the next job */
    protected function logStallMarkFailure(BrowserDownload $browserDownload, Throwable $markFailure): void
    {
        /** @var IssuesLogService $issuesLogService */
        $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
        $issuesLogService->logThrowable(
            new RuntimeException('Browser downloads: the stall pass could not mark ' . $browserDownload->getPublicKey() . ' — ' . $markFailure->getMessage(), 0, $markFailure),
            LogLevel::WARNING,
            ['browserDownloadId' => $browserDownload->id ?? null, 'conversationId' => $browserDownload->conversationId ?? null],
            false,
            IssuesLogService::LOG_MESSAGE_SECTION_CLI
        );
    }

    /** The object after a won state change */
    protected function applyStateChange(BrowserDownload $browserDownload, string $toState, ?string $reason, ?DateTime $finishedAt, ?DateTime $lastProgressAt): void
    {
        $browserDownload->state = $toState;
        $browserDownload->reason = $reason;
        $browserDownload->finishedAt = $finishedAt;
        if ($lastProgressAt !== null) {
            $browserDownload->lastProgressAt = $lastProgressAt;
        }
    }

    /** The clock of the detach window (seconds, as `microtime(true)`) */
    protected function currentTime(): float
    {
        return microtime(true);
    }

    /** The pause between two reads of the job while a tool call waits in its detach window */
    protected function pauseMilliseconds(int $milliseconds): void
    {
        usleep(max(1, $milliseconds) * 1000);
    }

    /** Beside ddd-agents (its background jobs): the agent part of this module is registered */
    protected function hasBackgroundJobs(): bool
    {
        return class_exists(AgentBrowserModule::AGENTS_PACKAGE_CLASS);
    }

    /**
     * The files a worker slice stored, recorded in the conversation's file list under the download's background job
     * ({@see BrowserDownloadConversationFilesService::recordFilesOfBackgroundJob()}); a slice inside the call's window
     * (no background job yet) leaves them to the call. Without ddd-agents or a conversation nothing happens.
     */
    protected function recordFilesOfBackgroundJob(BrowserDownload $browserDownload): void
    {
        if (!$this->hasBackgroundJobs() || $browserDownload->conversationId === null) {
            return;
        }
        $this->getBrowserDownloadConversationFilesService()->recordFilesOfBackgroundJob(
            $browserDownload,
            $this->getBrowserDownloadBackgroundJobsService(),
            $this->getBrowserDownloadFilesService()
        );
    }

    /**
     * The files the download stored until now, recorded in the conversation's file list under the tool call that
     * started or saved it; a status check records nothing.
     */
    public function recordFilesOfCall(BrowserDownload $browserDownload, AgentToolCallProvenance $agentToolCallProvenance): int
    {
        if (!$this->hasBackgroundJobs()) {
            return 0;
        }
        return $this->getBrowserDownloadConversationFilesService()->recordFilesOfCall($browserDownload, $agentToolCallProvenance, $this->getBrowserDownloadFilesService());
    }

    /** The outcome of the download for the conversation view ({@see BrowserDownloadOutcomesService::buildOutcome()}) */
    public function buildOutcomeOfDownload(BrowserDownload $browserDownload, string $toolName, ?int $agentBackgroundJobId = null): ToolCallOutcome
    {
        $browserDownloadFiles = isset($browserDownload->id)
            ? $this->getBrowserDownloadFilesService()->findFiles((int)$browserDownload->id, null, BrowserDownloadOutcomesService::MAX_ROWS_READ)
            : new BrowserDownloadFiles();
        $browserDownloadPages = isset($browserDownload->id) && in_array($browserDownload->kind, [BrowserDownload::KIND_PAGE, BrowserDownload::KIND_SITE], true)
            ? $this->getBrowserDownloadPagesService()->findPagesOfDownload((int)$browserDownload->id, BrowserDownloadOutcomesService::MAX_ROWS_READ)
            : new BrowserDownloadPages();
        return BrowserDownloadOutcomesService::buildOutcome($browserDownload, $browserDownloadFiles, $browserDownloadPages, $toolName, $agentBackgroundJobId);
    }

    protected function getBrowserDownloadConversationFilesService(): BrowserDownloadConversationFilesService
    {
        /** @var BrowserDownloadConversationFilesService $browserDownloadConversationFilesService */
        $browserDownloadConversationFilesService = DDDService::instance()->getService(BrowserDownloadConversationFilesService::class);
        return $browserDownloadConversationFilesService;
    }

    protected function getBrowserDownloadBackgroundJobsService(): BrowserDownloadBackgroundJobsService
    {
        /** @var BrowserDownloadBackgroundJobsService $browserDownloadBackgroundJobsService */
        $browserDownloadBackgroundJobsService = DDDService::instance()->getService(BrowserDownloadBackgroundJobsService::class);
        return $browserDownloadBackgroundJobsService;
    }

    /** The job's operator (the account that started it), read without rights; null when it is gone or never set */
    protected function findOperatorAccount(BrowserDownload $browserDownload): ?Account
    {
        $accountId = (int)($browserDownload->accountId ?? 0);
        if ($accountId <= 0) {
            return null;
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var AccountsService $accountsService */
            $accountsService = DDDService::instance()->getService(AccountsService::class);
            $operatorAccount = $accountsService->find($accountId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $operatorAccount instanceof Account ? $operatorAccount : null;
    }

    /** The slice acts as the job's operator, whatever account the message carried (a resume from a cron carries none) */
    protected function actAsOperator(Account $operatorAccount): void
    {
        AuthService::instance()->setAccount($operatorAccount);
    }

    /** Closes the job's own renderer session (never the conversation's) */
    protected function closeRendererSession(BrowserDownload $browserDownload): void
    {
        if ($browserDownload->via !== BrowserDownload::VIA_URL || $browserDownload->sessionKey === null) {
            return;
        }
        $this->getBrowserRendererService()->runSessionAction(BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_CLOSE, $browserDownload->sessionKey));
        $browserDownload->sessionKey = null;
        $this->saveJob($browserDownload);
    }

    protected function getBrowserDownloadWorkService(): BrowserDownloadWorkService
    {
        /** @var BrowserDownloadWorkService $browserDownloadWorkService */
        $browserDownloadWorkService = DDDService::instance()->getService(BrowserDownloadWorkService::class);
        return $browserDownloadWorkService;
    }

    protected function getBrowserDownloadPagesService(): BrowserDownloadPagesService
    {
        /** @var BrowserDownloadPagesService $browserDownloadPagesService */
        $browserDownloadPagesService = DDDService::instance()->getService(BrowserDownloadPagesService::class);
        return $browserDownloadPagesService;
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        /** @var BrowserDownloadFilesService $browserDownloadFilesService */
        $browserDownloadFilesService = DDDService::instance()->getService(BrowserDownloadFilesService::class);
        return $browserDownloadFilesService;
    }

    protected function getBrowserFileSinksService(): BrowserFileSinksService
    {
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        return $browserFileSinksService;
    }

    protected function getBrowserRendererService(): BrowserRendererService
    {
        /** @var BrowserRendererService $browserRendererService */
        $browserRendererService = DDDService::instance()->getService(BrowserRendererService::class);
        return $browserRendererService;
    }
}
