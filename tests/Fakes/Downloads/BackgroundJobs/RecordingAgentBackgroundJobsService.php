<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads\BackgroundJobs;

use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobAdmission;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobOutcome;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJobStart;
use DDD\Domain\AI\Exceptions\Conversations\AgentBackgroundJobRefusedException;
use DDD\Domain\AI\Exceptions\Conversations\AgentRunClaimLostException;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobProviderInterface;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * ddd-agents' background jobs in memory, after the contract of {@see AgentBackgroundJobsService}: admission as a
 * switch, the one end by a compare on RUNNING, the agent's and the owner's stop with the provider's cancel, the
 * unreported job of a reference. Every start, end and stop is recorded.
 */
class RecordingAgentBackgroundJobsService extends AgentBackgroundJobsService
{
    /** @var AgentBackgroundJobAdmission|null The answer of decideAdmission(); null = admitted */
    public ?AgentBackgroundJobAdmission $agentBackgroundJobAdmission = null;

    /** @var AgentBackgroundJobAdmission|null A refusal startJob() / startJobOfConversation() throw; null = they start */
    public ?AgentBackgroundJobAdmission $startRefusal = null;

    /** @var \Throwable|null What startJobOfConversation() throws before it stores the job (a database error) */
    public ?\Throwable $startFailure = null;

    /** startJob() throws AgentRunClaimLostException (the turn was stopped meanwhile) */
    public bool $isClaimLost = false;

    /** The provider the stops cancel through and the end collects from (the module's provider under test) */
    public ?AgentBackgroundJobProviderInterface $agentBackgroundJobProvider = null;

    /** @var AgentBackgroundJob[] by id */
    public array $agentBackgroundJobs = [];

    /** @var bool[] The detachesRunningCall of every admission asked */
    public array $askedAdmissions = [];

    /** @var string[] `tool:<reference>` or `conversation:<reference>` per started job */
    public array $startedJobs = [];

    /** @var string[] `<reference>:<state>` per job ended through endJob() */
    public array $endedJobs = [];

    /** @var string[] `<reference>:<state>` per end claimed through claimEndOfJob() alone (no notification) */
    public array $claimedJobs = [];

    /** @var string[] `agent:<reference>` / `owner:<reference>` per stop */
    public array $stoppedJobs = [];

    public int $lastJobId = 0;

    public function __construct()
    {
    }

    public function decideAdmission(?AgentToolCallProvenance $agentToolCallProvenance, string $kind, bool $detachesRunningCall): AgentBackgroundJobAdmission
    {
        $this->askedAdmissions[] = $detachesRunningCall;
        return $this->agentBackgroundJobAdmission ?? AgentBackgroundJobAdmission::admitted();
    }

    public function startJob(AgentToolCallProvenance $agentToolCallProvenance, AgentBackgroundJobStart $agentBackgroundJobStart): AgentBackgroundJob
    {
        if ($this->isClaimLost) {
            throw new AgentRunClaimLostException('the turn was stopped');
        }
        if ($this->startRefusal !== null) {
            throw new AgentBackgroundJobRefusedException($this->startRefusal);
        }
        $this->startedJobs[] = 'tool:' . $agentBackgroundJobStart->reference;
        return $this->addJob($agentBackgroundJobStart, (int)($agentToolCallProvenance->getTreeRootConversationIdForToolCall() ?? 0));
    }

    public function startJobOfConversation(AIConversation $rootConversation, AgentBackgroundJobStart $agentBackgroundJobStart): AgentBackgroundJob
    {
        if ($this->startFailure !== null) {
            throw $this->startFailure;
        }
        if ($this->startRefusal !== null) {
            throw new AgentBackgroundJobRefusedException($this->startRefusal);
        }
        $this->startedJobs[] = 'conversation:' . $agentBackgroundJobStart->reference;
        return $this->addJob($agentBackgroundJobStart, (int)$rootConversation->id);
    }

    public function endJob(AgentBackgroundJob $agentBackgroundJob, string $endState, ?AgentBackgroundJobOutcome $agentBackgroundJobOutcome = null): bool
    {
        $storedJob = $this->agentBackgroundJobs[(int)$agentBackgroundJob->id] ?? null;
        if ($storedJob === null || !$storedJob->isRunning()) {
            return false;
        }
        $storedJob->state = $endState;
        $storedJob->endedAt = new DateTime();
        // as ddd-agents' end claim: `liveNote = COALESCE(:liveNote, liveNote)`
        if (($agentBackgroundJob->liveNote ?? null) !== null) {
            $storedJob->liveNote = $agentBackgroundJob->liveNote;
        }
        $storedJob->outcome = $agentBackgroundJobOutcome ?? $this->agentBackgroundJobProvider?->collectOutcome($storedJob);
        $storedJob->reportedAt = new DateTime();
        $storedJob->reportKind = AgentBackgroundJob::REPORT_KIND_NOTIFICATION;
        $this->endedJobs[] = $storedJob->reference . ':' . $endState;
        return true;
    }

    /** The end claim alone (compare on RUNNING), as ddd-agents' claimEndOfJob(): no outcome, no notification */
    public function claimEndOfJob(AgentBackgroundJob $agentBackgroundJob, string $endState): bool
    {
        $storedJob = $this->agentBackgroundJobs[(int)$agentBackgroundJob->id] ?? null;
        if ($storedJob === null || !$storedJob->isRunning()) {
            return false;
        }
        $storedJob->state = $endState;
        $storedJob->endedAt = new DateTime();
        if (($agentBackgroundJob->liveNote ?? null) !== null) {
            $storedJob->liveNote = $agentBackgroundJob->liveNote;
        }
        $agentBackgroundJob->state = $endState;
        $agentBackgroundJob->endedAt = $storedJob->endedAt;
        $this->claimedJobs[] = $storedJob->reference . ':' . $endState;
        return true;
    }

    public function collectAndStoreOutcomeOfEndedJob(AgentBackgroundJob $agentBackgroundJob, ?AgentBackgroundJobOutcome $agentBackgroundJobOutcome = null): AgentBackgroundJobOutcome
    {
        $storedJob = $this->agentBackgroundJobs[(int)$agentBackgroundJob->id] ?? $agentBackgroundJob;
        $storedJob->outcome = $agentBackgroundJobOutcome ?? $this->agentBackgroundJobProvider?->collectOutcome($storedJob);
        $agentBackgroundJob->outcome = $storedJob->outcome;
        return $storedJob->outcome;
    }

    public function stampJobReported(AgentBackgroundJob $agentBackgroundJob, string $reportKind, DateTime $reportedAt): bool
    {
        $storedJob = $this->agentBackgroundJobs[(int)$agentBackgroundJob->id] ?? null;
        if ($storedJob === null || $storedJob->isReported()) {
            return false;
        }
        $storedJob->reportedAt = $reportedAt;
        $storedJob->reportKind = $reportKind;
        $agentBackgroundJob->reportedAt = $reportedAt;
        $agentBackgroundJob->reportKind = $reportKind;
        return true;
    }

    public function createNow(): DateTime
    {
        return new DateTime();
    }

    public function stopJobByAgent(AIConversation $rootConversation, int $agentBackgroundJobId): ?AgentBackgroundJob
    {
        $storedJob = $this->agentBackgroundJobs[$agentBackgroundJobId] ?? null;
        if ($storedJob === null || $storedJob->isReported() || (int)$storedJob->rootConversationId !== (int)$rootConversation->id) {
            return null;
        }
        $storedJob->state = AgentBackgroundJob::STATE_CANCELLED;
        $storedJob->endedAt = new DateTime();
        $storedJob->reportedAt = new DateTime();
        $storedJob->reportKind = AgentBackgroundJob::REPORT_KIND_AGENT_STOP;
        $this->stoppedJobs[] = 'agent:' . $storedJob->reference;
        $this->agentBackgroundJobProvider?->cancel($storedJob);
        return $storedJob;
    }

    public function stopJobByOwner(AIConversation $rootConversation, AgentBackgroundJob $agentBackgroundJob): bool
    {
        $storedJob = $this->agentBackgroundJobs[(int)$agentBackgroundJob->id] ?? null;
        if ($storedJob === null || !$storedJob->isRunning() || $storedJob->isReported()) {
            return false;
        }
        $storedJob->state = AgentBackgroundJob::STATE_CANCELLED;
        $storedJob->endedAt = new DateTime();
        $storedJob->delivery = AgentBackgroundJob::DELIVERY_WITHOUT_RESUME;
        $this->agentBackgroundJobProvider?->cancel($storedJob);
        $storedJob->reportedAt = new DateTime();
        $storedJob->reportKind = AgentBackgroundJob::REPORT_KIND_OWNER_STOP;
        $this->stoppedJobs[] = 'owner:' . $storedJob->reference;
        return true;
    }

    /** The newest unreported job of the reference, as ddd-agents orders it (id descending) */
    public function findUnreportedJobOfReference(string $kind, string $reference): ?AgentBackgroundJob
    {
        foreach (array_reverse($this->agentBackgroundJobs, true) as $agentBackgroundJob) {
            if ($agentBackgroundJob->kind === $kind && $agentBackgroundJob->reference === $reference && !$agentBackgroundJob->isReported()) {
                return $agentBackgroundJob;
            }
        }
        return null;
    }

    /** Whether any job of the reference was reported already (the module's own read over the rows) */
    public function hasReportedJobOfReference(string $kind, string $reference): bool
    {
        foreach ($this->agentBackgroundJobs as $agentBackgroundJob) {
            if ($agentBackgroundJob->kind === $kind && $agentBackgroundJob->reference === $reference && $agentBackgroundJob->isReported()) {
                return true;
            }
        }
        return false;
    }

    protected function addJob(AgentBackgroundJobStart $agentBackgroundJobStart, int $rootConversationId): AgentBackgroundJob
    {
        $agentBackgroundJob = AgentBackgroundJob::newInstance();
        $agentBackgroundJob->id = ++$this->lastJobId;
        $agentBackgroundJob->rootConversationId = $rootConversationId;
        $agentBackgroundJob->startedByConversationId = $rootConversationId;
        $agentBackgroundJob->kind = $agentBackgroundJobStart->kind;
        $agentBackgroundJob->reference = $agentBackgroundJobStart->reference;
        $agentBackgroundJob->label = $agentBackgroundJobStart->label;
        $agentBackgroundJob->state = AgentBackgroundJob::STATE_RUNNING;
        $agentBackgroundJob->delivery = $agentBackgroundJobStart->delivery;
        $agentBackgroundJob->workspaceKey = $agentBackgroundJobStart->workspaceKey;
        $agentBackgroundJob->startedAt = new DateTime();
        $agentBackgroundJob->deadlineAt = $agentBackgroundJobStart->deadlineAt;
        $this->agentBackgroundJobs[$agentBackgroundJob->id] = $agentBackgroundJob;
        return $agentBackgroundJob;
    }
}
