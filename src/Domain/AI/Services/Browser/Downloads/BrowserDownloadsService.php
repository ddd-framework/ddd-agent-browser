<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Downloads;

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
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Services\AccountsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\AgentBrowser\AgentBrowserModule;
use ReflectionClass;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/**
 * Download jobs: a page (or several), a whole site or files into the own drive of the agent space. A tool call
 * creates the job and works on it for the inline budget; what is left runs in the worker, one time slice per run
 * ({@see BrowserDownloadMessage}). Stop and resume, the counters, the stall check and the purge live here; the work of a
 * slice in {@see BrowserDownloadWorkService}.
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
     * Works on the job for at most `$seconds` (a tool call's inline budget or a worker slice); when work is left and
     * `$queueRest` is set, queues the next worker run. A job that ends in a worker run tells its conversation.
     */
    public function runJob(BrowserDownload $browserDownload, int $seconds, bool $queueRest = true, bool $isWorkerRun = false): BrowserDownload
    {
        if (!$browserDownload->isRunning()) {
            return $browserDownload;
        }
        $browserDownloadSliceResult = $this->getBrowserDownloadWorkService()->runSlice($browserDownload, $seconds, !$isWorkerRun);
        $browserDownload = $this->refreshCounters($browserDownload);
        if ($browserDownloadSliceResult->isFinished) {
            $this->refreshScanStates($browserDownload);
            $browserDownload = $this->finishJob($browserDownload, BrowserDownload::STATE_DONE, null);
            if ($isWorkerRun) {
                $this->reportEndToConversation($browserDownload);
            }
            return $browserDownload;
        }
        if ($queueRest && $browserDownload->isRunning()) {
            $this->queueJob($browserDownload, $browserDownloadSliceResult->waitSeconds);
        }
        return $browserDownload;
    }

    /**
     * Queues the next worker run of the job (after `$waitSeconds`); `$failedSliceCount` counts the worker runs before
     * it that failed in a row (0 after a run that worked)
     */
    public function queueJob(BrowserDownload $browserDownload, int $waitSeconds = 0, int $failedSliceCount = 0): void
    {
        $browserDownloadMessage = new BrowserDownloadMessage((int)$browserDownload->id, $failedSliceCount);
        $browserDownloadMessage->dispatch($waitSeconds > 0 ? [new DelayStamp($waitSeconds * 1000)] : []);
    }

    /**
     * One time slice of a running job in the worker ({@see BrowserDownloadHandler}). The slice runs as the job's
     * operator (the account that started it): the job's own rows are read and written without row rights (they belong
     * to the job, and a cron's message carries no account), while the file sink stores into the drive in the operator's
     * own USER context, never SYSTEM. A job whose operator no longer resolves ends FAILED at once with
     * {@see NO_OPERATOR_REASON} and is reported to its conversation; it never runs on without an operator. A slice that
     * throws goes to {@see handleFailedSlice()} (queued again, or FAILED after the last try).
     *
     * @param int $failedSliceCount the worker runs before this one that failed in a row
     */
    public function runWorkerSlice(BrowserDownload $browserDownload, int $sliceSeconds, int $failedSliceCount): BrowserDownload
    {
        $operatorAccount = $this->findOperatorAccount($browserDownload);
        if (!$operatorAccount instanceof Account) {
            DDDService::instance()->getLogger()->warning("Download job {$browserDownload->id} failed: its operator (account {$browserDownload->accountId}) no longer exists");
            $browserDownload = $this->abortJob($browserDownload, static::NO_OPERATOR_REASON);
            $this->reportEndToConversation($browserDownload);
            return $browserDownload;
        }
        $this->actAsOperator($operatorAccount);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return $this->runJob($browserDownload, $sliceSeconds, queueRest: true, isWorkerRun: true);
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
     * failure in a row ends it FAILED with the reason (the conversation is told). What is stored stays.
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
        $this->reportEndToConversation($browserDownload);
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

    /** Stops a running job (the operator's `stop`); what is stored stays */
    public function stopJob(BrowserDownload $browserDownload): BrowserDownload
    {
        if (!$browserDownload->isRunning()) {
            return $browserDownload;
        }
        $browserDownload->state = BrowserDownload::STATE_STOPPED;
        $browserDownload->reason = 'stopped by the operator';
        $browserDownload = $this->saveJob($browserDownload);
        $this->closeRendererSession($browserDownload);
        return $browserDownload;
    }

    /** Continues a stopped or stalled job where it stood (files at their offset) */
    public function resumeJob(BrowserDownload $browserDownload): BrowserDownload
    {
        if (!in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true)) {
            return $browserDownload;
        }
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->reason = null;
        $browserDownload->lastProgressAt = new DateTime();
        return $this->saveJob($browserDownload);
    }

    /** Ends the job: state, end time, the renderer session closed, the site list and the end report */
    public function finishJob(BrowserDownload $browserDownload, string $state, ?string $reason): BrowserDownload
    {
        $browserDownload->state = $state;
        $browserDownload->reason = $reason !== null ? mb_substr($reason, 0, 1000) : null;
        $browserDownload->finishedAt = new DateTime();
        $browserDownload = $this->saveJob($browserDownload);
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
        if (!$browserDownload->isRunning()) {
            return $browserDownload;
        }
        $browserDownload->state = BrowserDownload::STATE_FAILED;
        $browserDownload->reason = mb_substr($reason, 0, 1000);
        $browserDownload->finishedAt = new DateTime();
        $browserDownload = $this->saveJob($browserDownload);
        if ($browserDownload->via === BrowserDownload::VIA_URL) {
            $this->closeRendererSession($browserDownload);
        }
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

    /** Running jobs without progress for `stallTimeoutSeconds` become STALLED (resumable). Answers how many */
    public function markStalledJobs(): int
    {
        $stallSeconds = max(60, (int)(Config::get('AI.Browser.downloads.stallTimeoutSeconds') ?? 1800));
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.state = :runningState")
            ->andWhere("{$baseModelAlias}.lastProgressAt < :progressBefore")
            ->setParameter('runningState', BrowserDownload::STATE_RUNNING)
            ->setParameter('progressBefore', (new DateTime())->modify('-' . $stallSeconds . ' seconds'))
            ->setMaxResults(500);
        $stalledCount = 0;
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            foreach ($this->getEntitySetRepoClassInstance()->find($queryBuilder, false)->getElements() as $browserDownload) {
                $browserDownload->state = BrowserDownload::STATE_STALLED;
                $browserDownload->reason = sprintf('no progress for %d minutes; resume continues where it stood', intdiv($stallSeconds, 60));
                $this->saveJob($browserDownload);
                $stalledCount++;
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $stalledCount;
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
     * Tells the conversation once that its job ended (beside ddd-agents only; without it nothing is written).
     */
    public function reportEndToConversation(BrowserDownload $browserDownload): void
    {
        if ($browserDownload->reportedAt !== null || $browserDownload->conversationId === null
            || !class_exists(AgentBrowserModule::AGENTS_PACKAGE_CLASS)
        ) {
            return;
        }
        /** @var BrowserDownloadReportsService $browserDownloadReportsService */
        $browserDownloadReportsService = DDDService::instance()->getService(BrowserDownloadReportsService::class);
        if ($browserDownloadReportsService->reportEnd($browserDownload)) {
            $browserDownload->reportedAt = new DateTime();
            $this->saveJob($browserDownload);
        }
    }

    public function saveJob(BrowserDownload $browserDownload): BrowserDownload
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var BrowserDownload $savedDownload */
            $savedDownload = $browserDownload->update();
            return $savedDownload;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /** Closes the job's own renderer session (never the conversation's) */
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
