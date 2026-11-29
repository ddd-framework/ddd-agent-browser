<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Browser\BrowserSessionsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadWorkService;

/** The work service of the job tests, wired to the in-memory rows, the scripted renderer and the recording sink */
class WiredBrowserDownloadWorkService extends BrowserDownloadWorkService
{
    public WiredBrowserDownloadsService $wiredBrowserDownloadsService;

    /** @var float Seconds the test clock runs ahead of the real one (a cut stream used up its slice) */
    public float $clockAheadSeconds = 0.0;

    public function __construct(
        public InMemoryBrowserDownloadPagesService $inMemoryBrowserDownloadPagesService,
        public InMemoryBrowserDownloadFilesService $inMemoryBrowserDownloadFilesService,
        public BrowserFileSinksService $browserFileSinksService,
        public ScriptedDownloadRendererService $scriptedDownloadRendererService,
        public RecordingDownloadSessionsService $recordingDownloadSessionsService = new RecordingDownloadSessionsService()
    ) {
    }

    /** Lets the slice's time run out, as a stream cut by its time limit does */
    public function useUpSlice(): void
    {
        $this->clockAheadSeconds += 3600.0;
    }

    protected function now(): float
    {
        return microtime(true) + $this->clockAheadSeconds;
    }

    protected function getBrowserDownloadsService(): BrowserDownloadsService
    {
        return $this->wiredBrowserDownloadsService;
    }

    protected function getBrowserDownloadPagesService(): BrowserDownloadPagesService
    {
        return $this->inMemoryBrowserDownloadPagesService;
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        return $this->inMemoryBrowserDownloadFilesService;
    }

    protected function getBrowserFileSinksService(): BrowserFileSinksService
    {
        return $this->browserFileSinksService;
    }

    protected function getBrowserRendererService(): BrowserRendererService
    {
        return $this->scriptedDownloadRendererService;
    }

    protected function getBrowserSessionsService(): BrowserSessionsService
    {
        return $this->recordingDownloadSessionsService;
    }
}
