<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Integration\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Tests\Browser\Integration\Support\BrowserDatabaseTestCase;

/**
 * The conditional writes of a download on MariaDB and PostgreSQL: the one state writer (`changeJobState()`: of two
 * transitions from RUNNING one wins, an end state sets `finishedAt`, a resume refreshes `lastProgressAt`, the stall
 * mark loses to progress stored meanwhile), and the save of a slice (`saveJob()` over `WORK_COLUMNS` and the reason
 * written only while the stored row is RUNNING) that never writes over a stop.
 */
class BrowserDownloadStateWritesDatabaseTest extends BrowserDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->insertRootConversation();
    }

    public function testOfTwoTransitionsFromRunningOneWinsAndAResumeRefreshesTheProgress(): void
    {
        $firstHolder = $this->insertDownload(['lastProgressAt' => 3600]);
        $secondHolder = $this->findStoredDownload((int)$firstHolder->id);

        self::assertTrue($this->browserDownloadsService->changeJobState($firstHolder, [BrowserDownload::STATE_RUNNING], BrowserDownload::STATE_STOPPED, 'stopped by the operator'));
        self::assertFalse($this->browserDownloadsService->changeJobState($secondHolder, [BrowserDownload::STATE_RUNNING], BrowserDownload::STATE_DONE, null));

        $storedDownload = $this->findStoredDownload((int)$firstHolder->id);
        self::assertSame(BrowserDownload::STATE_STOPPED, $storedDownload->state);
        self::assertSame('stopped by the operator', $storedDownload->reason);
        self::assertNull($storedDownload->finishedAt ?? null);
        self::assertSame(BrowserDownload::STATE_RUNNING, $secondHolder->state, 'the losing object stays as it was');

        self::assertTrue($this->browserDownloadsService->resumeJob($storedDownload));
        $resumedDownload = $this->findStoredDownload((int)$firstHolder->id);
        self::assertSame(BrowserDownload::STATE_RUNNING, $resumedDownload->state);
        self::assertNull($resumedDownload->reason);
        self::assertGreaterThan(time() - 60, $resumedDownload->lastProgressAt->getTimestamp());
        self::assertFalse($this->browserDownloadsService->resumeJob($resumedDownload), 'a running download is not resumed again');
    }

    public function testAnEndStateSetsTheEndTime(): void
    {
        $browserDownload = $this->insertDownload();

        self::assertTrue($this->browserDownloadsService->changeJobState($browserDownload, [BrowserDownload::STATE_RUNNING], BrowserDownload::STATE_DONE, null));

        self::assertNotNull($this->findStoredDownload((int)$browserDownload->id)->finishedAt ?? null);
    }

    public function testTheStallMarkLosesToProgressStoredMeanwhile(): void
    {
        $freshDownload = $this->insertDownload();
        $staleHolder = $this->findStoredDownload((int)$freshDownload->id);
        $staleHolder->lastProgressAt = $staleHolder->lastProgressAt->modify('-3 hours');

        self::assertFalse($this->browserDownloadsService->markJobStalledIfWithoutProgress($staleHolder), 'the stored progress is fresh');
        self::assertSame(BrowserDownload::STATE_RUNNING, $this->findStoredDownload((int)$freshDownload->id)->state);

        $stalledDownload = $this->insertDownload(['lastProgressAt' => BrowserDownloadsService::findStallTimeoutSeconds() + 60]);
        self::assertTrue($this->browserDownloadsService->markJobStalledIfWithoutProgress($stalledDownload));
        $storedDownload = $this->findStoredDownload((int)$stalledDownload->id);
        self::assertSame(BrowserDownload::STATE_STALLED, $storedDownload->state);
        self::assertStringStartsWith('no progress for ', (string)$storedDownload->reason);
    }

    public function testTheSaveOfASliceNeverWritesOverAStop(): void
    {
        $browserDownload = $this->insertDownload();
        $sliceHolder = $this->findStoredDownload((int)$browserDownload->id);
        $this->browserDownloadsService->stopJob($browserDownload, BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON);

        $sliceHolder->pagesDone = 5;
        $sliceHolder->reason = 'the renderer could not be reached';
        $this->browserDownloadsService->saveJob($sliceHolder);

        $storedDownload = $this->findStoredDownload((int)$browserDownload->id);
        self::assertSame(5, $storedDownload->pagesDone, 'the work columns are written');
        self::assertSame(BrowserDownload::STATE_STOPPED, $storedDownload->state, 'the state is never written by a save');
        self::assertSame(BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON, $storedDownload->reason, 'the reason of the stop stays');
    }

    public function testTheReasonOfARunningDownloadIsWritten(): void
    {
        $browserDownload = $this->insertDownload();
        $browserDownload->reason = 'the renderer could not be reached';

        $this->browserDownloadsService->saveJob($browserDownload);

        self::assertSame('the renderer could not be reached', $this->findStoredDownload((int)$browserDownload->id)->reason);
    }
}
