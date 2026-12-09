<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobAdmission;
use DDD\Domain\AI\Exceptions\Conversations\AgentRunClaimLostException;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobProviderService;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadReportsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\ConflictException;
use DDD\Infrastructure\Services\AuthService;
use DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs\RecordingAgentBackgroundJobsService;
use DDD\Tests\Browser\Fakes\Downloads\OperatorBrowserDownloadsService;
use DDD\Tests\Browser\Fakes\Downloads\ScriptedFetch;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadAnswersService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadReportsService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsAdminService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use PHPUnit\Framework\TestCase;

/**
 * A download job on the background jobs of ddd-agents (kind `browser.download`, reference = the download's id), with
 * ddd-agents in memory ({@see RecordingAgentBackgroundJobsService}): the detach after the window and its refusals, the
 * one end through ddd-agents, the stall mark of the reading, the stop hook with its reasons, the agent's and the admin's
 * stop, the admin's resume, a slice that never writes over a stop, rows from before the move.
 */
class BrowserDownloadBackgroundJobTest extends TestCase
{
    protected const string FILE_URL = 'https://www.example.com/files/report.pdf';

    protected WiredBrowserDownloadsService $wiredBrowserDownloadsService;

    protected RecordingAgentBackgroundJobsService $recordingAgentBackgroundJobsService;

    protected function setUp(): void
    {
        $this->wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $this->recordingAgentBackgroundJobsService = $this->wiredBrowserDownloadsService->recordingAgentBackgroundJobsService;
    }

    protected function tearDown(): void
    {
        $noAccount = null;
        AuthService::instance()->setAccount($noAccount);
    }

    public function testAJobLeftAfterTheWindowBecomesABackgroundJobOfTheConversationAndIsQueued(): void
    {
        $browserDownload = $this->createSiteJob();

        $agentBackgroundJob = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->detachDownloadIntoBackgroundJob($browserDownload, $this->buildProvenance());

        self::assertInstanceOf(AgentBackgroundJob::class, $agentBackgroundJob);
        self::assertSame([true], $this->recordingAgentBackgroundJobsService->askedAdmissions, 'the admission is asked as a detach of the running call');
        self::assertSame(BrowserDownloadBackgroundJobProviderService::KIND, $agentBackgroundJob->kind);
        self::assertSame((string)$browserDownload->id, $agentBackgroundJob->reference, 'the reference is the id of the download');
        self::assertSame('site download ' . $browserDownload->getPublicKey() . ' of www.example.com', $agentBackgroundJob->label);
        self::assertSame(AgentBackgroundJob::DELIVERY_RESUME, $agentBackgroundJob->delivery);
        self::assertEqualsWithDelta(time() + 3600, $agentBackgroundJob->deadlineAt->getTimestamp(), 5, 'the deadline is the start plus AI.backgroundJobs.maxRunSeconds');
        self::assertSame([0], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'the worker run is queued after the job exists');
        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        $answersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
        $answer = $answersService->buildSiteAnswer($browserDownload, $agentBackgroundJob);
        self::assertStringContainsString(sprintf(BrowserDownloadAnswersService::BACKGROUND_JOB_SENTENCE, $browserDownload->getPublicKey(), 3600), $answer, 'the result names the background job as a fact, by the download\'s id');
        self::assertStringNotContainsString('Progress: getWebDownload', $answer, 'no invitation to poll beside it');
        $detachedAnswerText = $agentBackgroundJob->buildDetachedAnswerText(3600);
        self::assertStringNotContainsString($detachedAnswerText, $answer, 'the sentence of ddd-agents says what to do: never in the screened result');
        foreach (['do not wait', 'do not check on it', 'Never report it as finished'] as $instructionMark) {
            self::assertStringNotContainsString($instructionMark, $answer);
        }
        $guidanceLines = $answersService->buildGuidanceLines($browserDownload, $agentBackgroundJob);
        self::assertContains(sprintf(BrowserDownloadAnswersService::DETACHED_GUIDANCE, $browserDownload->getPublicKey(), 3600), $guidanceLines, 'the sentence of ddd-agents, with the download\'s id, goes into the platform note');
        self::assertNotContains($detachedAnswerText, $guidanceLines, 'never with the number of the background job');
        self::assertContains(BrowserDownloadAnswersService::STOP_GUIDANCE, $guidanceLines);
        self::assertNotContains(BrowserDownloadAnswersService::RUNNING_GUIDANCE, $guidanceLines, 'no "getWebDownload shows its progress" beside "do not check on it"');
        self::assertStringNotContainsString($detachedAnswerText, $answersService->buildProgressAnswer($browserDownload, $agentBackgroundJob));
        self::assertStringNotContainsString($detachedAnswerText, $answersService->buildSiteAnswer($browserDownload, $detachedAnswerText), 'a string of a caller from before 0.9.2 is never quoted');
    }

    public function testARefusedBackgroundJobLeavesTheDownloadStoppedAndResumable(): void
    {
        $this->recordingAgentBackgroundJobsService->agentBackgroundJobAdmission = AgentBackgroundJobAdmission::refused(AgentBackgroundJobAdmission::REFUSAL_REASON_DELEGATION_CHILD, 'A sub-agent does not move work to the background.');
        $browserDownload = $this->createSiteJob();

        $agentBackgroundJob = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->detachDownloadIntoBackgroundJob($browserDownload, $this->buildProvenance());

        self::assertNull($agentBackgroundJob);
        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame('not moved to the background: [DELEGATION_CHILD] A sub-agent does not move work to the background', $browserDownload->reason, 'the stored reason names the refusal reason of ddd-agents');
        self::assertSame([], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'no worker run');
        self::assertSame([], $this->recordingAgentBackgroundJobsService->startedJobs);
        $answersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
        $answer = $answersService->buildSiteAnswer($browserDownload);
        self::assertStringContainsString('Reason: ' . BrowserDownloadBackgroundJobsService::REFUSAL_FACTS[AgentBackgroundJobAdmission::REFUSAL_REASON_DELEGATION_CHILD], $answer, 'the result states the fact of its reason');
        self::assertStringContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $answer, 'the answer says it is resumable');
        self::assertStringNotContainsString('runs on in the background', $answer);
        self::assertStringNotContainsString('A sub-agent does not move work', $answer, 'the refusal text of ddd-agents stays out of the result');
        self::assertContains('A sub-agent does not move work to the background.', $answersService->buildGuidanceLines($browserDownload), 'it goes into the platform note');
    }

    /**
     * A refusal of ddd-agents says what to do ("Wait for one to end, or stop one with …"): the progress answer and the
     * end report state the fact, the platform note carries the text; any other reason stays as it is
     */
    public function testARefusalReasonIsAFactInTheResultAndTheReportAndItsTextGuidance(): void
    {
        $refusalText = 'Not run in the background: 5 background jobs of this conversation have not ended and been reported yet. Wait for one to end, or stop one with stop_background_job.';
        $this->recordingAgentBackgroundJobsService->agentBackgroundJobAdmission = AgentBackgroundJobAdmission::refused(AgentBackgroundJobAdmission::REFUSAL_REASON_TOO_MANY_JOBS, $refusalText);
        $browserDownload = $this->createFileJob();
        self::assertNull($this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->detachDownloadIntoBackgroundJob($browserDownload, $this->buildProvenance()));
        $answersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);

        $progressAnswer = $answersService->buildProgressAnswer($browserDownload);
        $reportText = (new WiredBrowserDownloadReportsService($this->wiredBrowserDownloadsService))->buildReportText($browserDownload);
        foreach ([$progressAnswer, $reportText] as $screenedText) {
            self::assertStringContainsString(BrowserDownloadBackgroundJobsService::REFUSAL_FACTS[AgentBackgroundJobAdmission::REFUSAL_REASON_TOO_MANY_JOBS], $screenedText);
            self::assertStringNotContainsString('Wait for one to end', $screenedText);
            self::assertStringNotContainsString('stop_background_job', $screenedText);
        }
        self::assertSame(1, substr_count($progressAnswer, 'Reason: '), 'the progress answer names the reason once');
        self::assertContains($refusalText, $answersService->buildGuidanceLines($browserDownload));
        self::assertContains(BrowserDownloadAnswersService::RESUME_GUIDANCE, $answersService->buildGuidanceLines($browserDownload));

        self::assertSame($refusalText, BrowserDownloadBackgroundJobsService::findRefusalTextOfReason(BrowserDownloadBackgroundJobsService::buildRefusalReason($refusalText)));
        self::assertNull(BrowserDownloadBackgroundJobsService::findRefusalTextOfReason(BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON));
        self::assertNull(BrowserDownloadBackgroundJobsService::findRefusalTextOfReason(BrowserDownloadBackgroundJobsService::REFUSED_REASON));
        self::assertSame(BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON, BrowserDownloadBackgroundJobsService::buildFactualReason(BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON));
        self::assertNull(BrowserDownloadBackgroundJobsService::buildFactualReason(null));
    }

    /**
     * A console chat (`app:ai-agent:chat`) runs without a background worker: ddd-agents refuses the detach with
     * SYNCHRONOUS_DRIVE. The result says exactly that background jobs are not available in this conversation, never
     * "another background job"; every refusal reason of ddd-agents has its own fact, an unknown one the general fact.
     */
    public function testARefusalOfAConsoleChatSaysThatBackgroundJobsAreNotAvailableInThisConversation(): void
    {
        $refusalText = 'Not detached: this conversation runs without a background worker, so the call is waited for in the foreground.';
        $this->recordingAgentBackgroundJobsService->agentBackgroundJobAdmission = AgentBackgroundJobAdmission::refused(AgentBackgroundJobAdmission::REFUSAL_REASON_SYNCHRONOUS_DRIVE, $refusalText);
        $browserDownload = $this->createFileJob();

        self::assertNull($this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->detachDownloadIntoBackgroundJob($browserDownload, $this->buildProvenance()));

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame(AgentBackgroundJobAdmission::REFUSAL_REASON_SYNCHRONOUS_DRIVE, BrowserDownloadBackgroundJobsService::findRefusalCodeOfReason($browserDownload->reason));
        self::assertSame($refusalText, BrowserDownloadBackgroundJobsService::findRefusalTextOfReason($browserDownload->reason), 'the code is no part of the refusal text');
        $answersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
        $answer = $answersService->buildFilesAnswer($browserDownload);
        self::assertStringContainsString('Reason: not moved to the background: background jobs are not available in this conversation', $answer);
        self::assertStringNotContainsString('another background job', $answer);
        self::assertStringNotContainsString('[SYNCHRONOUS_DRIVE]', $answer, 'the code stays out of the result');
        self::assertContains($refusalText, $answersService->buildGuidanceLines($browserDownload));

        foreach (AgentBackgroundJobAdmission::REFUSAL_REASONS as $refusalReason) {
            $fact = BrowserDownloadBackgroundJobsService::buildFactualReason(BrowserDownloadBackgroundJobsService::buildRefusalReason('Some text.', $refusalReason));
            self::assertSame(BrowserDownloadBackgroundJobsService::REFUSAL_FACTS[$refusalReason] ?? null, $fact, $refusalReason . ' has its own fact');
            self::assertStringNotContainsString('another background job', (string)$fact);
        }
        self::assertSame(BrowserDownloadBackgroundJobsService::REFUSED_REASON, BrowserDownloadBackgroundJobsService::buildFactualReason('not moved to the background: Wait for one to end'), 'a reason stored before 0.10.3 (no code)');
        self::assertNull(BrowserDownloadBackgroundJobsService::findRefusalCodeOfReason('not moved to the background: Wait for one to end'));
    }

    /**
     * A stopped download whose only file failed (the drive's largest file) has nothing left: `resume` ends it DONE at
     * once with the failed file named, never a background job "running · files 1 of 1, 1 failed" that has no work.
     */
    public function testAResumedDownloadWhoseOnlyFileFailedEndsDoneInsteadOfRunningOn(): void
    {
        $browserDownload = $this->createFileJob();
        $failedFile = $this->wiredBrowserDownloadsService->rows->files[array_key_first($this->wiredBrowserDownloadsService->rows->files)];
        $failedFile->state = BrowserDownloadFile::STATE_FAILED;
        $failedFile->reason = 'drive max 50 MB';
        $this->wiredBrowserDownloadsService->stopJob($browserDownload, 'not moved to the background: [SYNCHRONOUS_DRIVE] Not detached');
        self::assertTrue($this->wiredBrowserDownloadsService->resumeJob($browserDownload));
        self::assertFalse($this->wiredBrowserDownloadsService->hasOpenWork($browserDownload));

        $finishedDownload = $this->wiredBrowserDownloadsService->finishJobWithoutOpenWork($browserDownload);

        self::assertNotNull($finishedDownload);
        self::assertSame(BrowserDownload::STATE_DONE, $finishedDownload->state);
        self::assertSame(BrowserDownload::STATE_DONE, $this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id)->state, 'the stored row ended');
        self::assertSame([], $this->recordingAgentBackgroundJobsService->startedJobs, 'no background job without work');
        self::assertSame([], $this->wiredBrowserDownloadsService->queuedWaitSeconds, 'no worker run');
        $answer = (new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService))->buildProgressAnswer($finishedDownload);
        self::assertStringContainsString(': done.', $answer);
        self::assertStringContainsString('1 failed', $answer);
        self::assertStringContainsString('drive max 50 MB', $answer, 'the failed file is named with its reason');
        self::assertStringNotContainsString('runs on in the background', $answer);
        self::assertStringNotContainsString(BrowserDownloadAnswersService::RUNNING_SENTENCE, $answer);

        // the admin's resume of the same kind of job ends it as well, without a background job
        $secondDownload = $this->createFileJob();
        foreach ($this->wiredBrowserDownloadsService->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === (int)$secondDownload->id) {
                $browserDownloadFile->state = BrowserDownloadFile::STATE_FAILED;
            }
        }
        $this->wiredBrowserDownloadsService->stopJob($secondDownload);
        $resumedDownload = (new WiredBrowserDownloadsAdminService($this->wiredBrowserDownloadsService))->resumeDownload($secondDownload);
        self::assertSame(BrowserDownload::STATE_DONE, $resumedDownload->state);
        self::assertSame([], $this->recordingAgentBackgroundJobsService->startedJobs);

        // work left: the resume does not end it
        $thirdDownload = $this->createFileJob();
        $this->wiredBrowserDownloadsService->stopJob($thirdDownload);
        self::assertTrue($this->wiredBrowserDownloadsService->resumeJob($thirdDownload));
        self::assertNull($this->wiredBrowserDownloadsService->finishJobWithoutOpenWork($thirdDownload));
        self::assertSame(BrowserDownload::STATE_RUNNING, $thirdDownload->state);
    }

    public function testAStopOfTheTurnInTheWindowStopsTheDownloadAndTheExceptionGoesOn(): void
    {
        $this->recordingAgentBackgroundJobsService->isClaimLost = true;
        $browserDownload = $this->createSiteJob();

        try {
            $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->detachDownloadIntoBackgroundJob($browserDownload, $this->buildProvenance());
            self::fail('the lost claim reaches the turn');
        } catch (AgentRunClaimLostException) {
        }

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state, 'no download runs on unobserved after a stop');
        self::assertSame([], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
    }

    public function testADownloadThatEndsInTheWorkerEndsItsBackgroundJobOnceWithTheReportAsOutcome(): void
    {
        $browserDownload = $this->createFileJob();
        $agentBackgroundJob = $this->detach($browserDownload);
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch(static::FILE_URL, ScriptedFetch::whole('%PDF-1.7 report', 'application/pdf'));

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, true, true);

        self::assertSame(BrowserDownload::STATE_DONE, $browserDownload->state);
        self::assertSame([$browserDownload->id . ':' . AgentBackgroundJob::STATE_SUCCEEDED], $this->recordingAgentBackgroundJobsService->endedJobs);
        self::assertStringStartsWith('Download ' . $browserDownload->getPublicKey() . ' (files of ', (string)$agentBackgroundJob->outcome->text);
        self::assertStringContainsString('): done. Pages 0 of 0, files 1 of 1', (string)$agentBackgroundJob->outcome->text);
        self::assertSame('web/example.com/files', $agentBackgroundJob->outcome->fullResultLocation, 'the whole result is the folder');
        self::assertSame('done: pages 0 of 0, files 1 of 1', $agentBackgroundJob->liveNote, 'the end replaces the progress of the last check');

        $this->wiredBrowserDownloadsService->endBackgroundJob($browserDownload);
        self::assertCount(1, $this->recordingAgentBackgroundJobsService->endedJobs, 'a second end finds no running job');
    }

    public function testTheFourthFailedWorkerRunEndsTheBackgroundJobFailed(): void
    {
        $browserDownload = $this->createFileJob();
        $this->detach($browserDownload);

        $browserDownload = $this->wiredBrowserDownloadsService->handleFailedSlice($browserDownload, 3, new \RuntimeException('renderer down'));

        self::assertSame(BrowserDownload::STATE_FAILED, $browserDownload->state);
        self::assertSame([$browserDownload->id . ':' . AgentBackgroundJob::STATE_FAILED], $this->recordingAgentBackgroundJobsService->endedJobs);
    }

    public function testTheReadingMarksADownloadWithoutProgressStalledAndItsJobEndsFailedWithTheResumeSentence(): void
    {
        $browserDownload = $this->createFileJob();
        $agentBackgroundJob = $this->detach($browserDownload);
        $provider = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobProviderService;

        $runningReading = $provider->readState($agentBackgroundJob);
        self::assertTrue($runningReading->isRunning(), 'progress within the stall time: it runs');
        self::assertSame('pages 0 of 0, files 0 of 1', $runningReading->note);
        self::assertSame('pages 0 of 0, files 0 of 1', $provider->describeLive($agentBackgroundJob));

        $browserDownload->lastProgressAt = (new DateTime())->modify('-31 minutes');
        $stalledReading = $provider->readState($agentBackgroundJob);

        self::assertTrue($stalledReading->hasEnded());
        self::assertSame(AgentBackgroundJob::STATE_FAILED, $stalledReading->endState, 'a stall is reported as FAILED (it wakes)');
        self::assertSame(BrowserDownloadBackgroundJobProviderService::STALLED_NOTE, $stalledReading->note);
        self::assertSame(BrowserDownload::STATE_STALLED, $browserDownload->state);
        $outcomeText = (string)$provider->collectOutcome($agentBackgroundJob)->text;
        self::assertStringContainsString('): stalled.', $outcomeText);
        self::assertStringContainsString('Reason: <untrusted-content source="reason of the download">no progress for 30 minutes</untrusted-content>.', $outcomeText, 'the reason can quote the site (an error message): a marked passage the screening reads');
        self::assertStringContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $outcomeText);
    }

    public function testTheReadingOfAPurgedDownloadIsLostAndAStoppedOneIsCancelled(): void
    {
        $browserDownload = $this->createFileJob();
        $agentBackgroundJob = $this->detach($browserDownload);
        $provider = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobProviderService;

        $this->wiredBrowserDownloadsService->stopJob($this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id));
        $stoppedReading = $provider->readState($agentBackgroundJob);
        self::assertSame(AgentBackgroundJob::STATE_CANCELLED, $stoppedReading->endState);
        self::assertSame('stopped: pages 0 of 0, files 0 of 1', $stoppedReading->note, 'the end note names the state and the final counts');

        unset($this->wiredBrowserDownloadsService->rows->downloads[(int)$browserDownload->id]);
        self::assertSame(AgentBackgroundJob::STATE_LOST, $provider->readState($agentBackgroundJob)->endState);
    }

    public function testTheStopHookStopsTheDownloadWithTheReasonOfTheStopAndKeepsItResumable(): void
    {
        $provider = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobProviderService;
        $browserDownload = $this->createFileJob();
        $agentBackgroundJob = $this->detach($browserDownload);
        $agentBackgroundJob->state = AgentBackgroundJob::STATE_CANCELLED;
        $agentBackgroundJob->reportKind = AgentBackgroundJob::REPORT_KIND_TURN_STOP;

        $provider->cancel($agentBackgroundJob);

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame('stopped together with the turn of the conversation', $browserDownload->reason);
        $provider->cancel($agentBackgroundJob);
        self::assertSame('stopped together with the turn of the conversation', $browserDownload->reason, 'a second cancel changes nothing');

        $timedOutDownload = $this->createFileJob();
        $timedOutJob = $this->detach($timedOutDownload);
        $timedOutJob->startedAt = (new DateTime())->modify('-3601 seconds');
        $timedOutJob->deadlineAt = (new DateTime())->modify('-1 second');
        $provider->cancel($timedOutJob);
        $this->recordingAgentBackgroundJobsService->endJob($timedOutJob, AgentBackgroundJob::STATE_TIMED_OUT);

        self::assertSame(BrowserDownload::STATE_STOPPED, $timedOutDownload->state, 'after its time limit the download is stopped, not failed');
        self::assertSame('stopped after the time limit of its background job (3600 s)', $timedOutDownload->reason);
        self::assertStringContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, (string)$timedOutJob->outcome->text);
        self::assertSame(AgentBackgroundJob::STATE_TIMED_OUT, $timedOutJob->state);
    }

    public function testASliceThatStillHoldsRunningNeverWritesOverAStop(): void
    {
        $browserDownload = $this->createFileJob();
        $this->detach($browserDownload);
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch(static::FILE_URL, ScriptedFetch::whole('%PDF-1.7 report', 'application/pdf'));
        // another process stops the job while this worker holds its object as RUNNING
        $this->wiredBrowserDownloadsService->stopJob($this->wiredBrowserDownloadsService->loadCopyOfRow((int)$browserDownload->id));
        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state, 'the worker\'s object still says RUNNING');

        $browserDownload = $this->wiredBrowserDownloadsService->runJob($browserDownload, 60, true, true);

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state, 'the end lost against the stop');
        self::assertSame(BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON, $browserDownload->reason);
        self::assertNull($browserDownload->finishedAt);
        self::assertSame([], $this->wiredBrowserDownloadsService->endedJobs, 'no end of the background job');
    }

    public function testTheAgentsStopCancelsTheBackgroundJobWithoutANotification(): void
    {
        $browserDownload = $this->createFileJob();
        $agentBackgroundJob = $this->detach($browserDownload);

        $browserDownload = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->stopDownloadByAgent($browserDownload);

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame(BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON, $browserDownload->reason);
        self::assertSame(['agent:' . $browserDownload->id], $this->recordingAgentBackgroundJobsService->stoppedJobs);
        self::assertSame(AgentBackgroundJob::REPORT_KIND_AGENT_STOP, $agentBackgroundJob->reportKind);
        self::assertSame([], $this->recordingAgentBackgroundJobsService->endedJobs, 'the tool\'s answer says it: no notification');
        $answer = (new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService))->buildProgressAnswer($browserDownload);
        self::assertStringContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $answer);
    }

    /**
     * Both stops stamp the background job before the download is STOPPED: a check that reads the download between the
     * two writes finds the job ended already and writes no notification (the admin's stop would wake, the agent's stop
     * would notify at all).
     */
    public function testBothStopsStampTheBackgroundJobBeforeTheDownloadIsStopped(): void
    {
        $agentStoppedDownload = $this->createFileJob();
        $this->detach($agentStoppedDownload);
        $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->stopDownloadByAgent($agentStoppedDownload);
        $adminStoppedDownload = $this->createFileJob();
        $this->detach($adminStoppedDownload);
        $adminStoppedDownload = (new WiredBrowserDownloadsAdminService($this->wiredBrowserDownloadsService))->stopDownload($adminStoppedDownload);

        self::assertSame([AgentBackgroundJob::STATE_CANCELLED, AgentBackgroundJob::STATE_CANCELLED], $this->wiredBrowserDownloadsService->backgroundJobStatesAtStop);
        self::assertSame(BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON, $this->wiredBrowserDownloadsService->findWithoutRights((int)$adminStoppedDownload->id)->reason, 'the admin\'s reason, not the one of an owner\'s stop');
        self::assertSame(BrowserDownloadsService::STOPPED_BY_OPERATOR_REASON, $this->wiredBrowserDownloadsService->findWithoutRights((int)$agentStoppedDownload->id)->reason);
    }

    /**
     * The stop hook of an older run section that comes late (its job was stamped, the download resumed with a new job
     * meanwhile) leaves the new run section alone; the hook of the new job still stops it.
     */
    public function testALateStopHookOfAnOlderRunSectionLeavesTheResumedDownloadRunning(): void
    {
        $browserDownload = $this->createFileJob();
        $oldAgentBackgroundJob = $this->detach($browserDownload);
        $oldAgentBackgroundJob->state = AgentBackgroundJob::STATE_CANCELLED;
        $oldAgentBackgroundJob->reportedAt = new DateTime();
        $oldAgentBackgroundJob->reportKind = AgentBackgroundJob::REPORT_KIND_OWNER_STOP;
        $this->wiredBrowserDownloadsService->stopJob($browserDownload, BrowserDownloadBackgroundJobsService::BACKGROUND_JOB_ENDED_REASON);
        self::assertTrue($this->wiredBrowserDownloadsService->resumeJob($browserDownload));
        $newAgentBackgroundJob = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->startBackgroundJobOfResumedDownload($browserDownload, $this->buildProvenance());
        $provider = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobProviderService;

        $provider->cancel($oldAgentBackgroundJob);
        self::assertSame(BrowserDownload::STATE_RUNNING, $this->wiredBrowserDownloadsService->findWithoutRights((int)$browserDownload->id)->state, 'the late hook of the old job');

        $provider->cancel($newAgentBackgroundJob);
        self::assertSame(BrowserDownload::STATE_STOPPED, $this->wiredBrowserDownloadsService->findWithoutRights((int)$browserDownload->id)->state, 'the hook of the current job');
    }

    /**
     * The stall pass of a download without a background job starts the job first: a start that fails (a database
     * error) leaves the download RUNNING for the next pass, which reports it once. Before, it was marked STALLED first,
     * and a failed start lost its report for good (no later pass looks at STALLED downloads).
     */
    public function testTheStallPassStartsTheJobBeforeTheMarkSoAFailedStartLosesNoReport(): void
    {
        $browserDownload = $this->createFileJob();
        $browserDownload->lastProgressAt = (new DateTime())->modify('-31 minutes');
        $bridge = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService;
        $startFailure = new \RuntimeException('the database went away');
        $this->recordingAgentBackgroundJobsService->startFailure = $startFailure;

        try {
            $bridge->markStalledDownloadWithoutBackgroundJob($browserDownload);
            self::fail('no failure');
        } catch (\RuntimeException $runtimeException) {
            self::assertSame($startFailure, $runtimeException);
        }
        self::assertSame(BrowserDownload::STATE_RUNNING, $this->wiredBrowserDownloadsService->findWithoutRights((int)$browserDownload->id)->state, 'left for the next pass');

        $this->recordingAgentBackgroundJobsService->startFailure = null;
        self::assertTrue($bridge->markStalledDownloadWithoutBackgroundJob($browserDownload));

        self::assertSame(BrowserDownload::STATE_STALLED, $browserDownload->state);
        self::assertSame([$browserDownload->id . ':' . AgentBackgroundJob::STATE_FAILED], $this->recordingAgentBackgroundJobsService->endedJobs, 'reported once');
        self::assertSame(BrowserDownloadBackgroundJobProviderService::STALLED_NOTE, $this->recordingAgentBackgroundJobsService->agentBackgroundJobs[1]->liveNote);
    }

    public function testTheAdminsStopNotifiesWithoutWakingAndTheResumeStartsANewBackgroundJob(): void
    {
        $browserDownload = $this->createFileJob();
        $agentBackgroundJob = $this->detach($browserDownload);
        $adminService = new WiredBrowserDownloadsAdminService($this->wiredBrowserDownloadsService);

        $browserDownload = $adminService->stopDownload($browserDownload);

        self::assertSame(BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON, $browserDownload->reason);
        self::assertSame(['owner:' . $browserDownload->id], $this->recordingAgentBackgroundJobsService->stoppedJobs);
        self::assertSame(AgentBackgroundJob::DELIVERY_WITHOUT_RESUME, $agentBackgroundJob->delivery, 'the notification does not wake the conversation');
        self::assertSame(AgentBackgroundJob::REPORT_KIND_OWNER_STOP, $agentBackgroundJob->reportKind);

        $browserDownload = $adminService->resumeDownload($browserDownload);

        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame(['tool:' . $browserDownload->id, 'conversation:' . $browserDownload->id], $this->recordingAgentBackgroundJobsService->startedJobs, 'a resume is a new background job of the same download');
        self::assertSame([0, 0], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
    }

    public function testARefusedBackgroundJobOfTheAdminsResumeIsAConflictAndTheDownloadStaysStopped(): void
    {
        $browserDownload = $this->createFileJob();
        $this->wiredBrowserDownloadsService->stopJob($browserDownload);
        $this->recordingAgentBackgroundJobsService->startRefusal = AgentBackgroundJobAdmission::refused(AgentBackgroundJobAdmission::REFUSAL_REASON_TOO_MANY_JOBS, '8 background jobs already run.');

        try {
            (new WiredBrowserDownloadsAdminService($this->wiredBrowserDownloadsService))->resumeDownload($browserDownload);
            self::fail('a refused background job is a conflict');
        } catch (ConflictException $conflictException) {
            self::assertStringContainsString('8 background jobs already run', $conflictException->getMessage());
        }

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame('not moved to the background: [TOO_MANY_JOBS] 8 background jobs already run', $browserDownload->reason);
        self::assertSame([], $this->wiredBrowserDownloadsService->queuedWaitSeconds);
    }

    public function testARunningDownloadFromBeforeTheMoveGetsABackgroundJobAtItsNextSlice(): void
    {
        $operatorBrowserDownloadsService = $this->createOperatorService();
        $browserDownload = $this->storeRunningDownload($operatorBrowserDownloadsService, 7);

        $operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0);

        self::assertSame(['conversation:' . $browserDownload->id], $operatorBrowserDownloadsService->recordingAgentBackgroundJobsService->startedJobs);
        self::assertCount(1, $operatorBrowserDownloadsService->rightsDuringSlices, 'the slice ran');

        $operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0);
        self::assertCount(1, $operatorBrowserDownloadsService->recordingAgentBackgroundJobsService->startedJobs, 'one background job per run section');
    }

    public function testADownloadWhoseBackgroundJobEndedOrWhoseConversationIsDeletedRunsNoFurtherSlice(): void
    {
        $operatorBrowserDownloadsService = $this->createOperatorService();
        $recordingAgentBackgroundJobsService = $operatorBrowserDownloadsService->recordingAgentBackgroundJobsService;
        $browserDownload = $this->storeRunningDownload($operatorBrowserDownloadsService, 7);
        $agentBackgroundJob = $operatorBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->ensureBackgroundJobOfRunningDownload($browserDownload)
            ? $recordingAgentBackgroundJobsService->findUnreportedJobOfReference(BrowserDownloadBackgroundJobProviderService::KIND, (string)$browserDownload->id)
            : null;
        // the stop of the conversation stamped the job, its cancel never reached the download
        $agentBackgroundJob->state = AgentBackgroundJob::STATE_CANCELLED;
        $agentBackgroundJob->reportedAt = new DateTime();

        $browserDownload = $operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0);

        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame(BrowserDownloadBackgroundJobsService::BACKGROUND_JOB_ENDED_REASON, $browserDownload->reason);
        self::assertSame([], $operatorBrowserDownloadsService->rightsDuringSlices, 'no slice ran');

        $deletedConversationDownload = $this->storeRunningDownload($operatorBrowserDownloadsService, 8);
        $operatorBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->existingConversationIds[] = 8;
        $operatorBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->deletedConversationIds[] = 8;
        $deletedConversationDownload = $operatorBrowserDownloadsService->runWorkerSlice($deletedConversationDownload, 60, 0);

        self::assertSame(BrowserDownload::STATE_STOPPED, $deletedConversationDownload->state);
        self::assertSame(BrowserDownloadBackgroundJobsService::CONVERSATION_GONE_REASON, $deletedConversationDownload->reason);
        self::assertSame([], $operatorBrowserDownloadsService->rightsDuringSlices);
    }

    public function testADownloadWithoutAConversationRunsWithoutABackgroundJob(): void
    {
        $operatorBrowserDownloadsService = $this->createOperatorService();
        $browserDownload = $this->storeRunningDownload($operatorBrowserDownloadsService, null);

        $operatorBrowserDownloadsService->runWorkerSlice($browserDownload, 60, 0);

        self::assertSame([], $operatorBrowserDownloadsService->recordingAgentBackgroundJobsService->startedJobs);
        self::assertCount(1, $operatorBrowserDownloadsService->rightsDuringSlices);
    }

    public function testTheEndStateOfEachDownloadState(): void
    {
        self::assertSame(AgentBackgroundJob::STATE_SUCCEEDED, BrowserDownloadBackgroundJobProviderService::mapDownloadStateToEndState(BrowserDownload::STATE_DONE));
        self::assertSame(AgentBackgroundJob::STATE_FAILED, BrowserDownloadBackgroundJobProviderService::mapDownloadStateToEndState(BrowserDownload::STATE_FAILED));
        self::assertSame(AgentBackgroundJob::STATE_FAILED, BrowserDownloadBackgroundJobProviderService::mapDownloadStateToEndState(BrowserDownload::STATE_STALLED));
        self::assertSame(AgentBackgroundJob::STATE_CANCELLED, BrowserDownloadBackgroundJobProviderService::mapDownloadStateToEndState(BrowserDownload::STATE_STOPPED));
    }

    /**
     * A model quoted "Job #18" to the operator instead of `dl-38`: no answer of the download tools, no platform note
     * and no stop reason names the number of a background job, only the download's id.
     */
    public function testNoAnswerOrNoteNamesTheNumberOfABackgroundJob(): void
    {
        $this->recordingAgentBackgroundJobsService->lastJobId = 17;
        $answersService = new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService);
        $pageDownload = $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_PAGE, $this->sinkContext(), ['https://www.example.com/vorlagen/'], new BrowserDownloadParameters());
        $pageJob = $this->detach($pageDownload);
        $fileDownload = $this->createFileJob();
        $fileJob = $this->detach($fileDownload);
        self::assertNotSame((int)$pageJob->id, (int)$pageDownload->id, 'the job number differs from the download id');

        $modelFacingTexts = [
            $answersService->buildPagesAnswer($pageDownload, $pageJob),
            $answersService->buildProgressAnswer($pageDownload, $pageJob),
            $answersService->buildFilesAnswer($fileDownload, $fileJob),
            $answersService->buildSiteAnswer($this->createSiteJob(), $fileJob),
            ...$answersService->buildGuidanceLines($pageDownload, $pageJob),
            ...$answersService->buildGuidanceLines($fileDownload, $fileJob),
            $pageJob->label,
            BrowserDownloadBackgroundJobProviderService::buildStopReason($pageJob, new DateTime()),
        ];
        foreach ($modelFacingTexts as $modelFacingText) {
            self::assertDoesNotMatchRegularExpression('/#\d+/', (string)$modelFacingText, 'no background job number in: ' . $modelFacingText);
        }
        self::assertStringContainsString($pageDownload->getPublicKey(), $answersService->buildProgressAnswer($pageDownload, $pageJob));
        self::assertStringContainsString($pageDownload->getPublicKey(), implode("\n", $answersService->buildGuidanceLines($pageDownload, $pageJob)));
    }

    public function testARunningAnswerWithoutABackgroundJobKeepsItsOwnSentence(): void
    {
        $browserDownload = $this->createFileJob();

        $answer = (new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService))->buildProgressAnswer($browserDownload);

        self::assertStringContainsString(BrowserDownloadAnswersService::RUNNING_SENTENCE, $answer);
        self::assertStringNotContainsString(BrowserDownloadReportsService::RESUME_SENTENCE, $answer);
    }

    protected function detach(BrowserDownload $browserDownload): AgentBackgroundJob
    {
        $agentBackgroundJob = $this->wiredBrowserDownloadsService->wiredBrowserDownloadBackgroundJobsService->detachDownloadIntoBackgroundJob($browserDownload, $this->buildProvenance());
        self::assertInstanceOf(AgentBackgroundJob::class, $agentBackgroundJob);
        return $agentBackgroundJob;
    }

    protected function createSiteJob(): BrowserDownload
    {
        return $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_SITE, $this->sinkContext(), ['https://www.example.com/'], new BrowserDownloadParameters());
    }

    protected function createFileJob(): BrowserDownload
    {
        return $this->wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, $this->sinkContext(), [static::FILE_URL], new BrowserDownloadParameters());
    }

    protected function sinkContext(): BrowserFileSinkContext
    {
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->conversationId = 7;
        $browserFileSinkContext->accountId = 3;
        $browserFileSinkContext->toolName = 'saveWebSite';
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

    protected function storeRunningDownload(OperatorBrowserDownloadsService $operatorBrowserDownloadsService, ?int $conversationId): BrowserDownload
    {
        $browserDownload = new BrowserDownload();
        $browserDownload->kind = BrowserDownload::KIND_FILES;
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->via = BrowserDownload::VIA_URL;
        $browserDownload->accountId = 3;
        $browserDownload->conversationId = $conversationId;
        return $operatorBrowserDownloadsService->saveJob($browserDownload);
    }
}
