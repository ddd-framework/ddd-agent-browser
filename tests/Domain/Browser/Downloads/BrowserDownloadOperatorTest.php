<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\Base\Repo\DatabaseRepoEntity;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Services\AuthService;
use DDD\Tests\Browser\Fakes\Downloads\OperatorBrowserDownloadsService;
use PHPUnit\Framework\TestCase;

/**
 * A worker slice runs as the job's operator ({@see BrowserDownloadsService::runWorkerSlice()}): without an operator the
 * job ends FAILED and is reported, never DONE with nothing stored; with one the slice reads the job's rows without row
 * rights as that account, and the rights are restored afterwards.
 */
class BrowserDownloadOperatorTest extends TestCase
{
    protected OperatorBrowserDownloadsService $operatorBrowserDownloadsService;

    protected function setUp(): void
    {
        $this->operatorBrowserDownloadsService = new OperatorBrowserDownloadsService();
    }

    protected function tearDown(): void
    {
        $noAccount = null;
        AuthService::instance()->setAccount($noAccount);
    }

    protected function storeRunningJob(?int $accountId): BrowserDownload
    {
        $browserDownload = new BrowserDownload();
        $browserDownload->kind = BrowserDownload::KIND_PAGE;
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->via = BrowserDownload::VIA_URL;
        if ($accountId !== null) {
            $browserDownload->accountId = $accountId;
        }
        return $this->operatorBrowserDownloadsService->saveJob($browserDownload);
    }

    public function testAJobWhoseOperatorIsGoneEndsFailedAndIsReported(): void
    {
        $browserDownload = $this->storeRunningJob(77);

        $browserDownload = $this->operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0);

        $this->assertSame(BrowserDownload::STATE_FAILED, $browserDownload->state);
        $this->assertSame(BrowserDownloadsService::NO_OPERATOR_REASON, $browserDownload->reason);
        $this->assertNotNull($browserDownload->finishedAt ?? null);
        $this->assertSame([], $this->operatorBrowserDownloadsService->rightsDuringSlices, 'no slice runs without an operator');
        $this->assertSame([$browserDownload->getPublicKey()], $this->operatorBrowserDownloadsService->reportedJobs);
    }

    public function testASliceRunsAsTheOperatorWithoutRowRightsAndRestoresThem(): void
    {
        $operatorAccount = new Account();
        $operatorAccount->id = 77;
        $this->operatorBrowserDownloadsService->operatorAccountsById[77] = $operatorAccount;
        $browserDownload = $this->storeRunningJob(77);
        $rightsBefore = DatabaseRepoEntity::getApplyRightsRestrictions();

        $browserDownload = $this->operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0);

        $this->assertSame([false], $this->operatorBrowserDownloadsService->rightsDuringSlices);
        $this->assertSame([77], $this->operatorBrowserDownloadsService->accountIdsDuringSlices);
        $this->assertSame($rightsBefore, DatabaseRepoEntity::getApplyRightsRestrictions(), 'the rights state is restored after the slice');
        $this->assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
    }

    public function testAJobWithoutAnAccountEndsFailedWithoutASlice(): void
    {
        $browserDownload = $this->storeRunningJob(null);

        $browserDownload = $this->operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0);

        $this->assertSame(BrowserDownload::STATE_FAILED, $browserDownload->state);
        $this->assertSame(BrowserDownloadsService::NO_OPERATOR_REASON, $browserDownload->reason);
        $this->assertSame([], $this->operatorBrowserDownloadsService->rightsDuringSlices);
        $this->assertCount(1, $this->operatorBrowserDownloadsService->reportedJobs);
    }
}
