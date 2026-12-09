<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadWorkService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs\RecordingAgentBackgroundJobsService;
use DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs\WiredBrowserDownloadBackgroundJobProviderService;
use DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs\WiredBrowserDownloadBackgroundJobsService;

/**
 * The jobs service of the job tests: rows in memory, queued worker runs recorded instead of sent, ddd-agents'
 * background jobs in memory ({@see RecordingAgentBackgroundJobsService}). Wires the whole job graph (rows, renderer,
 * sink, background jobs) from one recording sink. The stored state of a row (`state`, `reason`, `finishedAt`) is kept
 * apart from the objects, as in the table: only {@see changeJobState()} writes it, and a save of a stored row leaves it.
 */
class WiredBrowserDownloadsService extends BrowserDownloadsService
{
    public InMemoryBrowserDownloadRows $rows;

    public WiredBrowserDownloadWorkService $wiredBrowserDownloadWorkService;

    public ScriptedDownloadRendererService $scriptedDownloadRendererService;

    public BrowserFileSinksService $browserFileSinksService;

    /** @var int[] The wait seconds of every queued worker run */
    public array $queuedWaitSeconds = [];

    /** @var int[] The failed-run count each queued worker run carries */
    public array $queuedFailedSliceCounts = [];

    /** @var array<int|null> The end of the tool call's detach window each queued worker run carries */
    public array $queuedToolCallWindowEndsAt = [];

    /** @var float|null The clock of the detach window; null = the real clock */
    public ?float $fakeNow = null;

    /** @var \Closure|null Runs at every pause of a call waiting in its window (the worker's work meanwhile), with the clock moved on */
    public ?\Closure $whilePaused = null;

    /** @var \Throwable|null What queueJob() throws (the transport refused the message) */
    public ?\Throwable $queueFailure = null;

    /** @var string[] The public keys of the jobs whose background job was ended (DONE or FAILED in a worker run) */
    public array $endedJobs = [];

    /** @var array<int, array{state: string, reason: ?string, finishedAt: ?DateTime}> The stored state of each row */
    public array $storedStates = [];

    public RecordingAgentBackgroundJobsService $recordingAgentBackgroundJobsService;

    public WiredBrowserDownloadBackgroundJobsService $wiredBrowserDownloadBackgroundJobsService;

    public WiredBrowserDownloadBackgroundJobProviderService $wiredBrowserDownloadBackgroundJobProviderService;

    public function __construct(
        public RecordingDownloadFileSink $recordingDownloadFileSink = new RecordingDownloadFileSink(),
        ?BrowserFileSinksService $browserFileSinksService = null
    ) {
        $this->rows = new InMemoryBrowserDownloadRows();
        $this->scriptedDownloadRendererService = new ScriptedDownloadRendererService();
        $this->browserFileSinksService = $browserFileSinksService ?? new BrowserFileSinksService();
        $this->browserFileSinksService->setFileSinks([$this->recordingDownloadFileSink]);
        $this->wiredBrowserDownloadWorkService = new WiredBrowserDownloadWorkService(
            new InMemoryBrowserDownloadPagesService($this->rows),
            new InMemoryBrowserDownloadFilesService($this->rows),
            $this->browserFileSinksService,
            $this->scriptedDownloadRendererService
        );
        $this->wiredBrowserDownloadWorkService->wiredBrowserDownloadsService = $this;
        $this->scriptedDownloadRendererService->wiredBrowserDownloadWorkService = $this->wiredBrowserDownloadWorkService;
        $this->recordingAgentBackgroundJobsService = new RecordingAgentBackgroundJobsService();
        $this->wiredBrowserDownloadBackgroundJobsService = new WiredBrowserDownloadBackgroundJobsService($this, $this->recordingAgentBackgroundJobsService);
        $this->wiredBrowserDownloadBackgroundJobProviderService = new WiredBrowserDownloadBackgroundJobProviderService($this);
        $this->recordingAgentBackgroundJobsService->agentBackgroundJobProvider = $this->wiredBrowserDownloadBackgroundJobProviderService;
    }

    public function saveJob(BrowserDownload $browserDownload): BrowserDownload
    {
        if (!isset($browserDownload->id)) {
            $browserDownload->id = $this->rows->nextId();
            $this->storedStates[(int)$browserDownload->id] = ['state' => (string)$browserDownload->state, 'reason' => $browserDownload->reason, 'finishedAt' => $browserDownload->finishedAt ?? null];
        } elseif ($browserDownload->isRunning() && ($this->storedStates[(int)$browserDownload->id]['state'] ?? null) === BrowserDownload::STATE_RUNNING) {
            $this->storedStates[(int)$browserDownload->id]['reason'] = $browserDownload->reason;
        }
        $this->rows->downloads[(int)$browserDownload->id] = $browserDownload;
        return $browserDownload;
    }

    public function findNewestJobOfConversation(?int $conversationId): ?BrowserDownload
    {
        $newestDownload = null;
        foreach ($this->rows->downloads as $browserDownload) {
            if ((int)$browserDownload->conversationId === $conversationId && ($newestDownload === null || (int)$browserDownload->id > (int)$newestDownload->id)) {
                $newestDownload = $browserDownload;
            }
        }
        return $newestDownload !== null ? $this->findWithoutRights((int)$newestDownload->id) : null;
    }

    /** The row as stored: the object of the row with the stored state */
    public function findWithoutRights(int $browserDownloadId): ?BrowserDownload
    {
        $browserDownload = $this->rows->downloads[$browserDownloadId] ?? null;
        $storedState = $this->storedStates[$browserDownloadId] ?? null;
        if ($browserDownload === null || $storedState === null) {
            return $browserDownload;
        }
        $browserDownload->state = $storedState['state'];
        $browserDownload->reason = $storedState['reason'];
        $browserDownload->finishedAt = $storedState['finishedAt'];
        return $browserDownload;
    }

    /** @var array<int, string|null> per write that stopped a download: the state of its newest background job at that moment (what a check would read) */
    public array $backgroundJobStatesAtStop = [];

    public function changeJobState(BrowserDownload $browserDownload, array $fromStates, string $toState, ?string $reason, ?DateTime $progressBefore = null): bool
    {
        $storedState = $this->storedStates[(int)($browserDownload->id ?? 0)] ?? null;
        if ($storedState === null || !in_array($browserDownload->state, $fromStates, true) || !in_array($storedState['state'], $fromStates, true)) {
            return false;
        }
        $storedDownload = $this->rows->downloads[(int)$browserDownload->id];
        if ($progressBefore !== null && ($storedDownload->lastProgressAt ?? null) !== null && $storedDownload->lastProgressAt->getTimestamp() >= $progressBefore->getTimestamp()) {
            return false;
        }
        $now = new DateTime();
        $finishedAt = in_array($toState, [BrowserDownload::STATE_DONE, BrowserDownload::STATE_FAILED], true) ? $now : null;
        $this->storedStates[(int)$browserDownload->id] = ['state' => $toState, 'reason' => $reason, 'finishedAt' => $finishedAt];
        if ($toState === BrowserDownload::STATE_STOPPED && $storedState['state'] === BrowserDownload::STATE_RUNNING) {
            $newestJobState = null;
            foreach ($this->recordingAgentBackgroundJobsService->agentBackgroundJobs as $agentBackgroundJob) {
                if ($agentBackgroundJob->reference === (string)$browserDownload->id) {
                    $newestJobState = $agentBackgroundJob->state;
                }
            }
            $this->backgroundJobStatesAtStop[] = $newestJobState;
        }
        $this->applyStateChange($browserDownload, $toState, $reason, $finishedAt, $toState === BrowserDownload::STATE_RUNNING ? $now : null);
        return true;
    }

    /** A second object of the same row, as another process loads it (its stop must win over this process's slice) */
    public function loadCopyOfRow(int $browserDownloadId): BrowserDownload
    {
        $browserDownloadCopy = clone $this->rows->downloads[$browserDownloadId];
        $storedState = $this->storedStates[$browserDownloadId];
        $browserDownloadCopy->state = $storedState['state'];
        $browserDownloadCopy->reason = $storedState['reason'];
        $browserDownloadCopy->finishedAt = $storedState['finishedAt'];
        return $browserDownloadCopy;
    }

    public function queueJob(BrowserDownload $browserDownload, int $waitSeconds = 0, int $failedSliceCount = 0, ?int $toolCallWindowEndsAt = null): void
    {
        if ($this->queueFailure !== null) {
            throw $this->queueFailure;
        }
        $this->queuedWaitSeconds[] = $waitSeconds;
        $this->queuedFailedSliceCounts[] = $failedSliceCount;
        $this->queuedToolCallWindowEndsAt[] = $toolCallWindowEndsAt;
    }

    protected function currentTime(): float
    {
        return $this->fakeNow ?? parent::currentTime();
    }

    protected function pauseMilliseconds(int $milliseconds): void
    {
        if ($this->fakeNow === null) {
            $this->fakeNow = microtime(true);
        }
        $this->fakeNow += $milliseconds / 1000;
        if ($this->whilePaused !== null) {
            ($this->whilePaused)();
        }
    }

    public function endBackgroundJob(BrowserDownload $browserDownload): void
    {
        $this->endedJobs[] = $browserDownload->getPublicKey();
        parent::endBackgroundJob($browserDownload);
    }

    protected function getBrowserDownloadBackgroundJobsService(): BrowserDownloadBackgroundJobsService
    {
        return $this->wiredBrowserDownloadBackgroundJobsService;
    }

    protected function getBrowserDownloadWorkService(): BrowserDownloadWorkService
    {
        return $this->wiredBrowserDownloadWorkService;
    }

    protected function getBrowserDownloadPagesService(): BrowserDownloadPagesService
    {
        return $this->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadPagesService;
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        return $this->wiredBrowserDownloadWorkService->inMemoryBrowserDownloadFilesService;
    }

    protected function getBrowserFileSinksService(): BrowserFileSinksService
    {
        return $this->browserFileSinksService;
    }

    protected function getBrowserRendererService(): BrowserRendererService
    {
        return $this->scriptedDownloadRendererService;
    }
}
