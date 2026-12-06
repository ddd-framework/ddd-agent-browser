<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Integration\BackgroundJobs;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Conversations\AIConversationRunState;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Repo\DB\Conversations\DBAIConversationModel;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Conversations\AIConversationRunClaimsService;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobProvidersService;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\Agents\Fixtures\BackgroundJobs\AgentBackgroundJobsServiceWithRecordedDispatches;
use DDD\Tests\Browser\Integration\Support\BrowserDatabaseTestCase;

/**
 * The download provider on the real background jobs of ddd-agents (MariaDB and PostgreSQL): the provider registered
 * through the core's tag, the admission and start of a detached download under the turn's claim, the end in the worker
 * and its one report, `hasEndedBackgroundJob()` over `hasJobOfReference()` before a slice, a download from before the
 * move getting its job, and the stall pass for RUNNING downloads whose worker chain is gone. Only the check messages and
 * the resume of the root are recorded instead of sent (ddd-agents' {@see AgentBackgroundJobsServiceWithRecordedDispatches}).
 */
class BrowserDownloadBackgroundJobsDatabaseTest extends BrowserDatabaseTestCase
{
    protected const string RUN_TOKEN = 'token-of-this-turn';

    protected AgentBackgroundJobsServiceWithRecordedDispatches $agentBackgroundJobsService;

    protected BrowserDownloadBackgroundJobsService $browserDownloadBackgroundJobsService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertRootConversation(['runState' => AIConversationRunState::RUNNING, 'runToken' => self::RUN_TOKEN]);
        /** @var AgentBackgroundJobProvidersService $agentBackgroundJobProvidersService */
        $agentBackgroundJobProvidersService = DDDService::instance()->getService(AgentBackgroundJobProvidersService::class);
        $browserDownloadProvider = $agentBackgroundJobProvidersService->findProviderOfKind(BrowserDownloadBackgroundJobProviderService::KIND);
        self::assertInstanceOf(BrowserDownloadBackgroundJobProviderService::class, $browserDownloadProvider, 'the provider is registered through the core tag');
        $this->agentBackgroundJobsService = new AgentBackgroundJobsServiceWithRecordedDispatches($browserDownloadProvider);
        $this->replaceService(AgentBackgroundJobsService::class, $this->agentBackgroundJobsService);
        $this->browserDownloadBackgroundJobsService = new BrowserDownloadBackgroundJobsService();
    }

    protected function onTearDown(): void
    {
        AIConversationRunClaimsService::forgetRunTokensClaimedInThisProcess();
    }

    public function testADetachedDownloadIsAdmittedStartedEndedInTheWorkerAndReportedOnce(): void
    {
        $browserDownload = $this->insertDownload();
        DDDService::instance()->getService(AIConversationRunClaimsService::class)
            ->adoptRunTokenOfParentProcess($this->buildConversation(self::PARENT_CONVERSATION_ID), self::RUN_TOKEN);

        $agentBackgroundJob = $this->browserDownloadBackgroundJobsService->detachDownloadIntoBackgroundJob($browserDownload, $this->buildProvenance());

        self::assertNotNull($agentBackgroundJob);
        self::assertSame([(int)$browserDownload->id], $this->browserDownloadsService->queuedDownloadIds, 'the worker run is queued after the start');
        self::assertCount(1, $this->agentBackgroundJobsService->dispatchedCheckMessages, 'the core observes it by reading');

        $this->browserDownloadsService->finishJob($browserDownload, BrowserDownload::STATE_DONE, null);
        $this->browserDownloadsService->endBackgroundJob($browserDownload);
        $this->browserDownloadsService->endBackgroundJob($browserDownload);

        $jobRows = $this->findJobRowsOfDownload($browserDownload);
        self::assertCount(1, $jobRows);
        self::assertSame(AgentBackgroundJob::STATE_SUCCEEDED, $jobRows[0]['state']);
        self::assertSame(AgentBackgroundJob::REPORT_KIND_NOTIFICATION, $jobRows[0]['reportKind']);
        $signalTexts = $this->findSignalTexts(AIConversationMessage::SIGNAL_SOURCE_BACKGROUND_JOB_ENDED);
        self::assertCount(1, $signalTexts, 'one report, however often the end is asked');
        self::assertStringContainsString($browserDownload->getPublicKey(), $signalTexts[0]);
    }

    public function testADownloadWhoseJobWasReportedIsStoppedBeforeItsNextSlice(): void
    {
        $browserDownload = $this->insertDownload();
        $this->insertBackgroundJobOfDownload($browserDownload, [
            'state' => AgentBackgroundJob::STATE_CANCELLED,
            'nextCheckAt' => null,
            'endedAt' => $this->agentBackgroundJobsService->createNow(),
            'reportedAt' => $this->agentBackgroundJobsService->createNow(),
            'reportKind' => AgentBackgroundJob::REPORT_KIND_TURN_STOP,
        ]);

        self::assertFalse($this->browserDownloadsService->ensureBackgroundJob($browserDownload));

        $storedDownload = $this->findStoredDownload((int)$browserDownload->id);
        self::assertSame(BrowserDownload::STATE_STOPPED, $storedDownload->state);
        self::assertSame(BrowserDownloadBackgroundJobsService::BACKGROUND_JOB_ENDED_REASON, $storedDownload->reason);
        self::assertCount(1, $this->findJobRowsOfDownload($browserDownload), 'no new job');
    }

    public function testADownloadFromBeforeTheMoveGetsItsJobAtItsNextSlice(): void
    {
        $browserDownload = $this->insertDownload();

        self::assertTrue($this->browserDownloadsService->ensureBackgroundJob($browserDownload));

        $jobRows = $this->findJobRowsOfDownload($browserDownload);
        self::assertCount(1, $jobRows);
        self::assertSame(AgentBackgroundJob::STATE_RUNNING, $jobRows[0]['state']);
        self::assertNotNull($jobRows[0]['nextCheckAt'], 'observed by reading without a run token');
    }

    public function testTheStallPassReportsARunningDownloadWithoutAJobOnceAndLeavesTheOthers(): void
    {
        $stallSeconds = BrowserDownloadsService::findStallTimeoutSeconds() + 60;
        $brokenChainDownload = $this->insertDownload(['lastProgressAt' => $stallSeconds]);
        $observedDownload = $this->insertDownload(['lastProgressAt' => $stallSeconds]);
        $this->insertBackgroundJobOfDownload($observedDownload);
        $freshDownload = $this->insertDownload();
        $reportedJobDownload = $this->insertDownload(['lastProgressAt' => $stallSeconds]);
        $this->insertBackgroundJobOfDownload($reportedJobDownload, [
            'state' => AgentBackgroundJob::STATE_TIMED_OUT,
            'nextCheckAt' => null,
            'endedAt' => $this->agentBackgroundJobsService->createNow(),
            'reportedAt' => $this->agentBackgroundJobsService->createNow(),
            'reportKind' => AgentBackgroundJob::REPORT_KIND_NOTIFICATION,
        ]);
        $withoutConversationDownload = $this->insertDownload(['lastProgressAt' => $stallSeconds, 'conversationId' => null]);

        self::assertSame(3, $this->browserDownloadsService->markStalledJobsWithoutWorker());

        self::assertSame(BrowserDownload::STATE_STALLED, $this->findStoredDownload((int)$brokenChainDownload->id)->state);
        $jobRows = $this->findJobRowsOfDownload($brokenChainDownload);
        self::assertCount(1, $jobRows, 'a job was started for the report');
        self::assertSame(AgentBackgroundJob::STATE_FAILED, $jobRows[0]['state']);
        self::assertSame(BrowserDownloadBackgroundJobProviderService::STALLED_NOTE, $jobRows[0]['liveNote']);
        self::assertSame(AgentBackgroundJob::REPORT_KIND_NOTIFICATION, $jobRows[0]['reportKind']);
        $signalTexts = $this->findSignalTexts(AIConversationMessage::SIGNAL_SOURCE_BACKGROUND_JOB_ENDED);
        self::assertCount(1, $signalTexts, 'one report: only the download that never had a job');
        self::assertStringContainsString($brokenChainDownload->getPublicKey(), $signalTexts[0]);
        self::assertStringContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $signalTexts[0]);

        self::assertSame(BrowserDownload::STATE_RUNNING, $this->findStoredDownload((int)$observedDownload->id)->state, 'its check reads it');
        self::assertSame(BrowserDownload::STATE_RUNNING, $this->findStoredDownload((int)$freshDownload->id)->state);
        self::assertSame(BrowserDownload::STATE_STALLED, $this->findStoredDownload((int)$reportedJobDownload->id)->state);
        self::assertCount(1, $this->findJobRowsOfDownload($reportedJobDownload), 'its job was reported already: no second report');
        self::assertSame(BrowserDownload::STATE_STALLED, $this->findStoredDownload((int)$withoutConversationDownload->id)->state);
        self::assertSame(0, $this->browserDownloadsService->markStalledJobsWithoutWorker(), 'a second pass finds nothing');
    }

    public function testADownloadOfADeletedConversationIsStalledWithoutAReport(): void
    {
        $browserDownload = $this->insertDownload(['lastProgressAt' => BrowserDownloadsService::findStallTimeoutSeconds() + 60]);
        $this->getDatabaseConnection()->executeStatement(
            'UPDATE `' . DBAIConversationModel::getTableName() . '` SET `deletedAt` = :deletedAt WHERE `id` = :id',
            ['deletedAt' => date('Y-m-d H:i:s'), 'id' => self::PARENT_CONVERSATION_ID]
        );

        self::assertSame(1, $this->browserDownloadsService->markStalledJobsWithoutWorker());

        self::assertSame(BrowserDownload::STATE_STALLED, $this->findStoredDownload((int)$browserDownload->id)->state);
        self::assertSame([], $this->findJobRowsOfDownload($browserDownload));
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        $agentToolCallProvenance = new AgentToolCallProvenance(conversationId: self::PARENT_CONVERSATION_ID, toolName: 'downloadWebsite');
        $agentToolCallProvenance->toolCallId = 'call-1';
        $agentToolCallProvenance->conversationOwnerAccountId = self::ACCOUNT_ID;
        return $agentToolCallProvenance;
    }
}
