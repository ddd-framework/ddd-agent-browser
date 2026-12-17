<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapture;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadSavedPages;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservations;
use DDD\Domain\AI\Entities\Browser\Agents\Downloads\BrowserDownloadCallRun;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\MCPPackages\MCPPackage;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcome;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadMcpResponseDto;

/**
 * The shared steps of the tools that save into the own drive (`agent.web.downloads` and the session save tools
 * `agent.web.downloads.snapshot`, `agent.web.downloads.assets`, `agent.web.downloads.logo`): the address rules, the
 * folder argument, a job of the files the session's renderer holds, the detach into a background job and the answer
 * with its platform note. It declares no tool itself.
 */
abstract class AgentWebSavesMCPPackage extends MCPPackage
{
    /** @var string The phase of a call that captures pages or files within its detach window (the live strip) */
    public const string PHASE_CAPTURE = 'capture';

    /** @var string The phase of a call that fetches files within its detach window */
    public const string PHASE_DOWNLOAD = 'download';

    /** @var string What follows a phase that outlasts the window */
    public const string PHASE_FOLLOWED_BY_BACKGROUND_JOB = 'backgroundJob';

    /**
     * Whether a save tool on the browser session is offered: the session tools are, a file sink is installed and the
     * sessions deployment names the feature in `/healthz` (a renderer image without it never sees the tool).
     */
    public static function isOfferedWithSessionFeature(string $feature): bool
    {
        if (!AgentWebBrowserMCPPackage::isAvailable()) {
            return false;
        }
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        /** @var BrowserRendererService $browserRendererService */
        $browserRendererService = DDDService::instance()->getService(BrowserRendererService::class);
        return static::isFeatureOffered($feature, $browserRendererService, $browserFileSinksService);
    }

    /** Whether the drive takes files and the sessions deployment names the feature in `/healthz` */
    public static function isFeatureOffered(string $feature, BrowserRendererService $browserRendererService, BrowserFileSinksService $browserFileSinksService): bool
    {
        return $browserFileSinksService->hasFileSink() && $browserRendererService->hasSessionFeature($feature);
    }

    /**
     * Stores the files the session's renderer holds for one answer (a snapshot, saved assets, logo files, a click
     * download) as a job: rows from the capture, the held bytes taken within the detach window, the rest in the worker.
     * Answers the job as it stands after the window and the background job it went on as (null when it ended).
     * @param string $kind {@see BrowserDownload::KIND_SNAPSHOT} or {@see BrowserDownload::KIND_ASSETS}
     */
    protected function saveHeldFiles(
        string $kind,
        BrowserSession $browserSession,
        BrowserCapture $browserCapture,
        string $folderPath,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserDownloadsService $browserDownloadsService,
        AgentToolCallProvenance $callProvenance,
        string $toolName
    ): BrowserDownload {
        $browserDownload = $browserDownloadsService->createJobOfHeldFiles(
            $kind,
            $browserAgentSessionsService->buildFileSinkContext($callProvenance, $toolName),
            (string)$browserSession->sessionKey,
            (string)($browserCapture->page?->url ?? $browserSession->currentUrl ?? ''),
            $browserCapture,
            $folderPath,
            $browserSession->currentTitle
        );
        return $browserDownloadsService->runJob($browserDownload, $this->findDetachWindowSeconds($callProvenance), false);
    }

    /**
     * The conversation view's part of a download call: the files the download stored until now go into the
     * conversation's file list under this call ({@see BrowserDownloadsService::recordFilesOfCall()}),
     * and the call reports its outcome ({@see BrowserDownloadsService::buildOutcomeOfDownload()}); the model's text is unchanged.
     * A status check (`getWebDownload`) reports but records nothing: its files belong to the call or job that stored them.
     */
    protected function reportDownloadOfCall(
        BrowserDownload $browserDownload,
        BrowserDownloadsService $browserDownloadsService,
        AgentToolCallProvenance $callProvenance,
        string $toolName,
        ?AgentBackgroundJob $agentBackgroundJob,
        bool $recordsFilesOfCall = true
    ): ToolCallOutcome {
        if ($recordsFilesOfCall) {
            $browserDownloadsService->recordFilesOfCall($browserDownload, $callProvenance);
        }
        $toolCallOutcome = $browserDownloadsService->buildOutcomeOfDownload(
            $browserDownload,
            $toolName,
            $agentBackgroundJob !== null && isset($agentBackgroundJob->id) ? (int)$agentBackgroundJob->id : null
        );
        $callProvenance->reportOutcome($toolCallOutcome);
        return $toolCallOutcome;
    }



    /**
     * The answer of a download tool: the markdown answer, the exact paths as facts (job, folder, each saved page's folder
     * and manifest) and the platform's guidance as the platform note, beside the result
     * @param BrowserDownloadSavedPages|null $browserDownloadSavedPages the listed saved pages the answer text was built
     *        from; loaded here when the answer had none (a page or file job)
     * @param AgentBackgroundJob|null $agentBackgroundJob the background job the download went on as in this call: the
     *        result names it, its sentence of ddd-agents goes into the platform note
     */
    protected function buildDownloadResponse(
        BrowserDownload $browserDownload,
        string $answerText,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        ?BrowserDownloadSavedPages $browserDownloadSavedPages = null,
        ?AgentBackgroundJob $agentBackgroundJob = null,
        ?AgentToolCallProvenance $callProvenance = null,
        ?string $toolName = null,
        ?BrowserDownloadsService $browserDownloadsService = null,
        bool $recordsFilesOfCall = true
    ): WebDownloadMcpResponseDto {
        if ($callProvenance !== null && $toolName !== null && $browserDownloadsService !== null) {
            $this->reportDownloadOfCall($browserDownload, $browserDownloadsService, $callProvenance, $toolName, $agentBackgroundJob, $recordsFilesOfCall);
        }
        $browserDownloadSavedPages ??= $browserDownloadAnswersService->findListedSavedPages($browserDownload);
        $webDownloadMcpResponseDto = WebDownloadMcpResponseDto::withText($answerText);
        $webDownloadMcpResponseDto->download = $browserDownload->id !== null ? $browserDownload->getPublicKey() : null;
        $webDownloadMcpResponseDto->state = $browserDownload->state;
        $webDownloadMcpResponseDto->folderPath = $browserDownload->folderPath;
        $webDownloadMcpResponseDto->pageFolderPaths = $browserDownloadSavedPages->getFolderPaths();
        $webDownloadMcpResponseDto->manifestPaths = $browserDownloadSavedPages->getManifestPaths();
        foreach ($browserDownloadAnswersService->buildGuidanceLines($browserDownload, $agentBackgroundJob) as $guidanceLine) {
            $webDownloadMcpResponseDto->addGuidanceLine($guidanceLine);
        }
        return $webDownloadMcpResponseDto;
    }

    /**
     * The URLs of a call, each a public http(s) address (a private one is refused before anything runs), once each.
     * @param string[] $urls
     * @return string[]
     */
    protected function collectUrls(?string $url, array $urls, string $toolName): array
    {
        $collectedUrls = [];
        foreach ([$url, ...$urls] as $candidateUrl) {
            if (!is_string($candidateUrl) || trim($candidateUrl) === '') {
                continue;
            }
            $candidateUrl = trim($candidateUrl);
            if (!preg_match('~^https?://~i', $candidateUrl)) {
                throw new BadRequestException($toolName . ' needs full http(s) addresses; "' . mb_substr($candidateUrl, 0, 200) . '" is none.');
            }
            $collectedUrls[$candidateUrl] = $candidateUrl;
        }
        /** @var BrowserRendererService $browserRendererService */
        $browserRendererService = DDDService::instance()->getService(BrowserRendererService::class);
        foreach ($collectedUrls as $collectedUrl) {
            if (!$browserRendererService->isPublicHttpUrl($collectedUrl)) {
                throw new BadRequestException('BLOCKED: ' . $collectedUrl . ' is not a public web address (internal network, localhost or cloud metadata). Nothing was loaded; do not retry it.');
            }
        }
        return array_values($collectedUrls);
    }

    /**
     * The origin rule for every address: one on a known host of the agent space, one the operator gave, a start page
     * of a host the operator or a tool result named, or one a result showed runs at once; any other asks the operator
     * first ({@see \DDD\Domain\AI\Services\Browser\BrowserOriginRulesService}).
     * @param string[] $urls
     */
    protected function requireKnownOrigins(BrowserAgentSessionsService $browserAgentSessionsService, AgentToolCallProvenance $callProvenance, array $urls, string $toolName): OwnerConsentReservations
    {
        $ownerConsentReservations = new OwnerConsentReservations();
        foreach ($urls as $url) {
            $ownerConsentReservation = $browserAgentSessionsService->requireKnownOriginOfUrl($callProvenance, $url, $toolName);
            if ($ownerConsentReservation !== null) {
                $ownerConsentReservations->add($ownerConsentReservation);
            }
        }
        return $ownerConsentReservations;
    }

    protected function markConsentsUsed(BrowserAgentSessionsService $browserAgentSessionsService, AgentToolCallProvenance $callProvenance, OwnerConsentReservations $ownerConsentReservations): void
    {
        foreach ($ownerConsentReservations->getElements() as $ownerConsentReservation) {
            $browserAgentSessionsService->markConsentUsed($callProvenance, $ownerConsentReservation);
        }
    }


    /** A folder of the own drive: relative, no `..`, no leading slash */
    protected function readFolder(?string $folder): ?string
    {
        if ($folder === null || trim($folder) === '') {
            return null;
        }
        $folderPath = trim(str_replace('\\', '/', $folder), "/ \t");
        foreach (explode('/', $folderPath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new BadRequestException('`folder` is a path in the own drive like research/funding, without "..".');
            }
        }
        return mb_substr($folderPath, 0, 1024);
    }

    /**
     * The run of a page or site job for its call. A job by address that ddd-agents would move to the background
     * ({@see BrowserDownloadBackgroundJobsService::mayRunJobOfCallInWorker()}) runs in the worker from the start; the call
     * waits for it in the detach window only ({@see BrowserDownloadsService::runJobInWorkerWithinWindow()}): ended in
     * it, the answer carries the result; still running, the call starts its background job
     * ({@see BrowserDownloadBackgroundJobsService::detachDownloadRunningInWorker()}). Every other job is worked on by the
     * call itself for the window and then detached, as before ({@see detachIntoBackgroundJob()}).
     *
     * @return BrowserDownloadCallRun the job as stored after the run, and the background job it went on as (null: ended,
     *   or not moved)
     */
    protected function runJobOfCall(BrowserDownload $browserDownload, BrowserDownloadsService $browserDownloadsService, AgentToolCallProvenance $callProvenance): BrowserDownloadCallRun
    {
        $windowSeconds = $this->findDetachWindowSeconds($callProvenance);
        // the live strip: the capture runs in the call for the window, then a background job takes over
        $callProvenance->startPhase(static::PHASE_CAPTURE, $windowSeconds, true, static::PHASE_FOLLOWED_BY_BACKGROUND_JOB);
        try {
            return $this->runJobWithinWindowOfCall($browserDownload, $browserDownloadsService, $callProvenance, $windowSeconds);
        } finally {
            $callProvenance->endPhase();
        }
    }

    /** @see runJobOfCall() */
    protected function runJobWithinWindowOfCall(BrowserDownload $browserDownload, BrowserDownloadsService $browserDownloadsService, AgentToolCallProvenance $callProvenance, int $windowSeconds): BrowserDownloadCallRun
    {
        $browserDownloadBackgroundJobsService = $this->getBrowserDownloadBackgroundJobsService();
        if (!$browserDownloadBackgroundJobsService->mayRunJobOfCallInWorker($browserDownload, $callProvenance)) {
            $browserDownload = $browserDownloadsService->runJob($browserDownload, $windowSeconds, false);
            return BrowserDownloadCallRun::of($browserDownload, $this->detachIntoBackgroundJob($browserDownload, $callProvenance));
        }
        $browserDownload = $browserDownloadsService->runJobInWorkerWithinWindow($browserDownload, $windowSeconds);
        if (!$browserDownload->isRunning()) {
            return BrowserDownloadCallRun::of($browserDownload, null);
        }
        $agentBackgroundJob = $browserDownloadBackgroundJobsService->detachDownloadRunningInWorker($browserDownload, $callProvenance);
        if ($agentBackgroundJob === null) {
            // refused (STOPPED with its reason) or ended right before the start: the answer reads the row as stored
            $browserDownload = $browserDownloadsService->findWithoutRights((int)$browserDownload->id) ?? $browserDownload;
        }
        return BrowserDownloadCallRun::of($browserDownload, $agentBackgroundJob);
    }

    /**
     * A job still running after the detach window becomes a background job of the conversation (its next worker run
     * queued); answers that background job, or null (the job ended within the window, or the background job was refused
     * and the job is STOPPED with the refusal as its reason). Its sentence of ddd-agents goes into the platform note,
     * never into the screened result.
     */
    protected function detachIntoBackgroundJob(BrowserDownload $browserDownload, AgentToolCallProvenance $callProvenance): ?AgentBackgroundJob
    {
        if (!$browserDownload->isRunning()) {
            return null;
        }
        return $this->getBrowserDownloadBackgroundJobsService()->detachDownloadIntoBackgroundJob($browserDownload, $callProvenance);
    }

    /**
     * The window a tool call works on its job itself: the detach window of ddd-agents' background jobs, less what the
     * calls of the same step ran before this one
     * ({@see \DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService::findDetachWindowSecondsOfCall()}):
     * the windows of one step's calls no longer add up
     */
    protected function findDetachWindowSeconds(?AgentToolCallProvenance $callProvenance = null): int
    {
        /** @var AgentBackgroundJobsService $agentBackgroundJobsService */
        $agentBackgroundJobsService = DDDService::instance()->getService(AgentBackgroundJobsService::class);
        return max(1, $agentBackgroundJobsService->findDetachWindowSecondsOfCall($callProvenance));
    }

    protected function getBrowserDownloadBackgroundJobsService(): BrowserDownloadBackgroundJobsService
    {
        /** @var BrowserDownloadBackgroundJobsService $browserDownloadBackgroundJobsService */
        $browserDownloadBackgroundJobsService = DDDService::instance()->getService(BrowserDownloadBackgroundJobsService::class);
        return $browserDownloadBackgroundJobsService;
    }

    /** @param string[] $choices */
    protected function readChoice(?string $value, array $choices, string $default, string $argumentName): string
    {
        if ($value === null || trim($value) === '') {
            return $default;
        }
        $value = strtolower(trim($value));
        if (!in_array($value, $choices, true)) {
            throw new BadRequestException('`' . $argumentName . '` is ' . implode(' or ', $choices) . '.');
        }
        return $value;
    }
}
