<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobAdmission;
use DDD\Domain\AI\Exceptions\Conversations\AgentRunClaimLostException;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Services\AuthService;
use DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs\RecordingAgentBackgroundJobsService;
use DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs\WiredBrowserDownloadBackgroundJobsService;
use DDD\Tests\Browser\Fakes\Downloads\OperatorBrowserDownloadsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A page or site call whose job runs in the worker from the start: the call queues the first worker run marked with the
 * end of its detach window and only waits in the window, so a page capture (up to 190 s) never holds it longer. Ended
 * in the window: answered in the step, no background job, no notification. Still running: the call starts the
 * background job, the worker run is not queued twice. Ended between the last read and the start: the job is ended and
 * stamped as the call's result. A worker run inside the window starts no background job of its own; after it (and its
 * grace) it does, so a call that died in the window still gets its job reported.
 */
class BrowserDownloadCallInWorkerTest extends TestCase
{
    protected const string PAGE_URL = 'https://www.example.com/about-us';

    protected WiredBrowserDownloadsService $wiredBrowserDownloadsService;

    protected RecordingAgentBackgroundJobsService $recordingAgentBackgroundJobsService;

    protected WiredBrowserDownloadBackgroundJobsService $wiredBrowserDownloadBackgroundJobsService;

    protected function setUp(): void
    {
        $this->wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $this->recordingAgentBackgroundJobsService = $this->wiredBrowserDownloadsService->recordingAgentBackgroundJobsService;
        $this->wiredBrowserDownloadBackgroundJobsService = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService;
    }

    protected function tearDown(): void
    {
        $noAccount = null;
        AuthService::instance()->setAccount($noAccount);
    }

    public function testOnlyAPageOrSiteJobByAddressThatDdAgentsWouldAdmitRunsInTheWorkerFromTheStart(): void
    {
        self::assertTrue($this->wiredBrowserDownloadBackgroundJobsService->mayRunJobOfCallInWorker($this->createJob(BrowserDownload::KIND_PAGE), $this->buildProvenance()));
        self::assertTrue($this->wiredBrowserDownloadBackgroundJobsService->mayRunJobOfCallInWorker($this->createJob(BrowserDownload::KIND_SITE), $this->buildProvenance()));
        self::assertSame([true, true], $this->recordingAgentBackgroundJobsService->askedAdmissions, 'asked as a detach of the running call');

        $fileJob = $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, $this->sinkContext(), ['https://www.example.com/report.pdf'], new BrowserDownloadParameters());
        self::assertFalse($this->wiredBrowserDownloadBackgroundJobsService->mayRunJobOfCallInWorker($fileJob, $this->buildProvenance()), 'a file transfer keeps to the window itself');

        $sessionJob = $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_PAGE, $this->sinkContext(), [], new BrowserDownloadParameters(), 'session-1', static::PAGE_URL);
        self::assertFalse($this->wiredBrowserDownloadBackgroundJobsService->mayRunJobOfCallInWorker($sessionJob, $this->buildProvenance()), 'the session page is captured while the turn waits');

        $this->recordingAgentBackgroundJobsService->agentBackgroundJobAdmission = AgentBackgroundJobAdmission::refused(AgentBackgroundJobAdmission::REFUSAL_REASON_SYNCHRONOUS_DRIVE, 'No background worker here.');
        self::assertFalse($this->wiredBrowserDownloadBackgroundJobsService->mayRunJobOfCallInWorker($this->createJob(BrowserDownload::KIND_PAGE), $this->buildProvenance()), 'a synchronous drive or an evaluation works on the job in the call, as before');
        self::assertSame([], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'asking queues nothing');
        self::assertSame([], $this->recordingAgentBackgroundJobsService->startedJobs, 'asking starts nothing');
    }

    public function testAJobThatEndsInTheWindowIsAnsweredInTheStepWithoutABackgroundJob(): void
    {
        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE);
        $this->wiredBrowserDownloadsService->fakeNow = 1000.0;
        $pauses = 0;
        $this->wiredBrowserDownloadsService->whilePaused = function () use ($browserDownload, &$pauses): void {
            // the worker captures the page and ends the job after 4 s
            if (++$pauses === 8) {
                $workerCopy = $this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id);
                $this->wiredBrowserDownloadsService->finishJob($workerCopy, BrowserDownload::STATE_DONE, null);
                $this->wiredBrowserDownloadsService->endBackgroundJob($workerCopy);
            }
        };

        $browserDownload = $this->wiredBrowserDownloadsService->runJobInWorkerWithinWindow($browserDownload, 30);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame([1030], $this->wiredBrowserDownloadsService->queuedToolCallWindowEndsAt, 'one worker run, queued at once with the end of the window');
        self::assertSame([0], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
        self::assertEqualsWithDelta(1004.0, $this->wiredBrowserDownloadsService->fakeNow, 0.01, 'the call returns as soon as it reads the end');
        self::assertSame([], $this->recordingAgentBackgroundJobsService->startedJobs, 'no background job');
        self::assertSame([], $this->recordingAgentBackgroundJobsService->endedJobs, 'no notification');
        self::assertSame(BrowserDownloadsService::WINDOW_POLL_MILLISECONDS, 500);
    }

    public function testACaptureLongerThanTheWindowLeavesTheCallAtTheWindowsEndAndTheCallStartsTheBackgroundJob(): void
    {
        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE);
        $this->wiredBrowserDownloadsService->fakeNow = 1000.0;

        $browserDownload = $this->wiredBrowserDownloadsService->runJobInWorkerWithinWindow($browserDownload, 30);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertEqualsWithDelta(1030.0, $this->wiredBrowserDownloadsService->fakeNow, 0.01, 'the call waits the window and not a moment of the capture beyond it');

        $agentBackgroundJob = $this->wiredBrowserDownloadBackgroundJobsService->detachDownloadRunningInWorker($browserDownload, $this->buildProvenance());

        self::assertInstanceOf(AgentBackgroundJob::class, $agentBackgroundJob);
        self::assertTrue($agentBackgroundJob->isRunning());
        self::assertSame(['tool:' . $browserDownload->id], $this->recordingAgentBackgroundJobsService->startedJobs);
        self::assertSame([0], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the worker run is not queued a second time');
        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);

        $workerCopy = $this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id);
        $workerCopy = $this->wiredBrowserDownloadsService->finishJob($workerCopy, BrowserDownload::STATE_DONE, null);
        $this->wiredBrowserDownloadsService->endBackgroundJob($workerCopy);
        self::assertSame([$browserDownload->id . ':' . AgentBackgroundJob::STATE_SUCCEEDED], $this->recordingAgentBackgroundJobsService->endedJobs, 'the worker\'s end notifies the conversation once');
    }

    public function testAJobThatEndedRightBeforeTheStartIsEndedAndStampedAsTheCallsResult(): void
    {
        $browserDownload = $this->createJob(BrowserDownload::KIND_SITE);
        // the call read RUNNING at the window's end; the worker ended it before the call's start (its end found no job)
        $workerCopy = $this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id);
        $this->wiredBrowserDownloadsService->finishJob($workerCopy, BrowserDownload::STATE_DONE, null);
        $this->wiredBrowserDownloadsService->endBackgroundJob($workerCopy);
        $browserDownload->state = BrowserDownload::STATE_RUNNING;

        $agentBackgroundJob = $this->wiredBrowserDownloadBackgroundJobsService->detachDownloadRunningInWorker($browserDownload, $this->buildProvenance());

        self::assertNull($agentBackgroundJob, 'the call answers the result in its step');
        $startedJob = $this->recordingAgentBackgroundJobsService->agentBackgroundJobs[1];
        self::assertSame(AgentBackgroundJob::STATE_SUCCEEDED, $startedJob->state);
        self::assertSame(AgentBackgroundJob::REPORT_KIND_TOOL_RESULT, $startedJob->reportKind, 'reported as the call\'s result');
        self::assertNotNull($startedJob->outcome, 'the outcome is stored for the views');
        self::assertStringStartsWith('done: ', (string)$startedJob->liveNote);
        self::assertSame([], $this->recordingAgentBackgroundJobsService->endedJobs, 'no notification');
    }

    public function testAnEndTheWorkerClaimedFirstKeepsItsNotificationAndTheCallAnswersTheBackgroundJob(): void
    {
        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE);
        $agentBackgroundJob = $this->wiredBrowserDownloadBackgroundJobsService->detachDownloadRunningInWorker($browserDownload, $this->buildProvenance());
        $workerCopy = $this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id);
        $workerCopy = $this->wiredBrowserDownloadsService->finishJob($workerCopy, BrowserDownload::STATE_DONE, null);
        $this->wiredBrowserDownloadsService->endBackgroundJob($workerCopy);

        self::assertFalse($this->wiredBrowserDownloadBackgroundJobsService->endBackgroundJobAnsweredByTheCall($agentBackgroundJob, $workerCopy));
        self::assertSame(AgentBackgroundJob::REPORT_KIND_NOTIFICATION, $this->recordingAgentBackgroundJobsService->agentBackgroundJobs[(int)$agentBackgroundJob->id]->reportKind);
        self::assertCount(1, $this->recordingAgentBackgroundJobsService->endedJobs);
    }

    public function testARefusalAtTheWindowsEndStopsTheDownloadResumableAndAStopOfTheTurnGoesOn(): void
    {
        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE);
        $this->recordingAgentBackgroundJobsService->agentBackgroundJobAdmission = AgentBackgroundJobAdmission::refused(AgentBackgroundJobAdmission::REFUSAL_REASON_TOO_MANY_JOBS, 'Too many background jobs.');

        self::assertNull($this->wiredBrowserDownloadBackgroundJobsService->detachDownloadRunningInWorker($browserDownload, $this->buildProvenance()));
        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state, 'the worker run sees the stop and queues no further run');
        self::assertSame('not moved to the background: [TOO_MANY_JOBS] Too many background jobs', $browserDownload->reason, 'with the refusal code, as every refusal since 0.10.3');
        self::assertSame([], $this->recordingAgentBackgroundJobsService->startedJobs);

        $this->recordingAgentBackgroundJobsService->agentBackgroundJobAdmission = null;
        $this->recordingAgentBackgroundJobsService->isClaimLost = true;
        $stoppedTurnDownload = $this->createJob(BrowserDownload::KIND_PAGE);
        try {
            $this->wiredBrowserDownloadBackgroundJobsService->detachDownloadRunningInWorker($stoppedTurnDownload, $this->buildProvenance());
            self::fail('the lost claim reaches the turn');
        } catch (AgentRunClaimLostException) {
        }
        self::assertSame(BrowserDownload::STATE_STOPPED, $stoppedTurnDownload->state);
    }

    public function testAWorkerRunThatCannotBeQueuedStopsTheJobAndTheFailureGoesOn(): void
    {
        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE);
        $this->wiredBrowserDownloadsService->queueFailure = new RuntimeException('the transport is down');

        try {
            $this->wiredBrowserDownloadsService->runJobInWorkerWithinWindow($browserDownload, 30);
            self::fail('the failure reaches the call');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('the transport is down', $runtimeException->getMessage());
        }
        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame(BrowserDownloadsService::NOT_QUEUED_REASON, $browserDownload->reason);
    }

    public function testAWorkerRunInsideTheWindowStartsNoBackgroundJobAndOneAfterItDoes(): void
    {
        $operatorBrowserDownloadsService = $this->createOperatorService();
        $browserDownload = $this->storeRunningDownload($operatorBrowserDownloadsService);
        $windowEndsAt = time() + 30;

        $operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0, $windowEndsAt);

        self::assertSame([], $operatorBrowserDownloadsService->recordingAgentBackgroundJobsService->startedJobs, 'the waiting call starts it at the window\'s end');
        self::assertSame([$windowEndsAt], $operatorBrowserDownloadsService->toolCallWindowsDuringSlices, 'the slice ran and hands the window on');

        $operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0, time() - 30 - BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS);

        self::assertSame(['conversation:' . $browserDownload->id], $operatorBrowserDownloadsService->recordingAgentBackgroundJobsService->startedJobs, 'a call that died in its window still gets its job reported');
    }

    public function testTheNextRunCarriesTheWindowOnlyWhileItHolds(): void
    {
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => BrowserRendererContract::REASON_BUSY]);
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => BrowserRendererContract::REASON_BUSY]);
        $browserDownload = $this->createJob(BrowserDownload::KIND_PAGE);
        $windowEndsAt = time() + 30;

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, true, true, $windowEndsAt);
        $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, true, true, time() - 30 - BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS);

        self::assertSame([30, 30], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the busy renderer lets both runs wait');
        self::assertSame([$windowEndsAt, null], $this->wiredBrowserDownloadsService->queuedToolCallWindowEndsAt);
        self::assertTrue($this->wiredBrowserDownloadsService->isWithinToolCallWindow(time() - BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS + 5));
        self::assertFalse($this->wiredBrowserDownloadsService->isWithinToolCallWindow(null));
    }

    protected function createJob(string $kind): BrowserDownload
    {
        return $this->wiredBrowserDownloadsService->createJob($kind, $this->sinkContext(), [static::PAGE_URL], new BrowserDownloadParameters());
    }

    protected function answer(string $action, object $data): BrowserSessionAnswer
    {
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->action = $action;
        $browserSessionAnswer->fillFromRendererData($data);
        return $browserSessionAnswer;
    }

    protected function sinkContext(): BrowserFileSinkContext
    {
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->conversationId = 7;
        $browserFileSinkContext->accountId = 3;
        $browserFileSinkContext->toolName = 'saveWebPage';
        return $browserFileSinkContext;
    }

    protected function buildProvenance(): AgentToolCallProvenance
    {
        return new AgentToolCallProvenance(conversationId: 7);
    }

    protected function createOperatorService(): OperatorBrowserDownloadsService
    {
        $operatorBrowserDownloadsService = new OperatorBrowserDownloadsService();
        $operatorAccount = new Account();
        $operatorAccount->id = 3;
        $operatorBrowserDownloadsService->operatorAccountsById[3] = $operatorAccount;
        return $operatorBrowserDownloadsService;
    }

    protected function storeRunningDownload(OperatorBrowserDownloadsService $operatorBrowserDownloadsService): BrowserDownload
    {
        $browserDownload = new BrowserDownload();
        $browserDownload->kind = BrowserDownload::KIND_PAGE;
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->via = BrowserDownload::VIA_URL;
        $browserDownload->accountId = 3;
        $browserDownload->conversationId = 7;
        return $operatorBrowserDownloadsService->saveJob($browserDownload);
    }
}
