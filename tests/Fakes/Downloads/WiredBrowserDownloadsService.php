<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadWorkService;

/**
 * The jobs service of the job tests: rows in memory, queued worker runs and end reports recorded instead of sent.
 * Wires the whole job graph (rows, renderer, sink) from one recording sink.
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

    /** @var string[] The public keys of the jobs whose end was reported */
    public array $reportedJobs = [];

    public function __construct(public RecordingDownloadFileSink $recordingDownloadFileSink = new RecordingDownloadFileSink())
    {
        $this->rows = new InMemoryBrowserDownloadRows();
        $this->scriptedDownloadRendererService = new ScriptedDownloadRendererService();
        $this->browserFileSinksService = new BrowserFileSinksService();
        $this->browserFileSinksService->setFileSinks([$this->recordingDownloadFileSink]);
        $this->wiredBrowserDownloadWorkService = new WiredBrowserDownloadWorkService(
            new InMemoryBrowserDownloadPagesService($this->rows),
            new InMemoryBrowserDownloadFilesService($this->rows),
            $this->browserFileSinksService,
            $this->scriptedDownloadRendererService
        );
        $this->wiredBrowserDownloadWorkService->wiredBrowserDownloadsService = $this;
        $this->scriptedDownloadRendererService->wiredBrowserDownloadWorkService = $this->wiredBrowserDownloadWorkService;
    }

    public function saveJob(BrowserDownload $browserDownload): BrowserDownload
    {
        $browserDownload->id ??= $this->rows->nextId();
        $this->rows->downloads[(int)$browserDownload->id] = $browserDownload;
        return $browserDownload;
    }

    public function findWithoutRights(int $browserDownloadId): ?BrowserDownload
    {
        return $this->rows->downloads[$browserDownloadId] ?? null;
    }

    public function queueJob(BrowserDownload $browserDownload, int $waitSeconds = 0, int $failedSliceCount = 0): void
    {
        $this->queuedWaitSeconds[] = $waitSeconds;
        $this->queuedFailedSliceCounts[] = $failedSliceCount;
    }

    public function reportEndToConversation(BrowserDownload $browserDownload): void
    {
        $this->reportedJobs[] = $browserDownload->getPublicKey();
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
