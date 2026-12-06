<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\BrowserAccountRights;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadSavedPages;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservations;
use DDD\Domain\AI\Entities\MCPPackages\MCPPackage;
use DDD\Domain\AI\Entities\MCPPackages\MCPRequiresAccountRights;
use DDD\Domain\AI\Entities\MCPPackages\MCPTool;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolEffect;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolExecutionTimeout;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolFetchesModelChosenUrl;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolRefreshesState;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolReturnsUntrustedContent;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolSummary;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Domain\AI\Services\Conversations\BackgroundJobs\AgentBackgroundJobsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadGetRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebFileSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadMcpResponseDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebPageSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebSiteSaveRequestDto;

/**
 * Pages, whole sites and files into the own drive of the agent space (`<web root>/<domain>/…`; the web root is
 * `AI.Browser.downloads.rootFolder`, `web` by default, and every answer names the real folder), each call one download job:
 * within the detach window (`AI.backgroundJobs.detachWindowSeconds`) the answer carries the result; otherwise the job
 * becomes a background job of the conversation (`browser.download`), the answer names the job and its progress, the
 * worker goes on and ddd-agents notifies the conversation once at the end (also when it stalls). Where ddd-agents
 * refuses the background job (a sub-agent, a synchronous drive, no stored conversation, too many jobs) the download
 * stays STOPPED and the answer says so (resumable). No robots or policy gate and no product limit: what the drive limits stands
 * as the reason at the file. Two rules stay: only public http(s) addresses (PHP and the renderer, every hop), and an
 * address the model wrote without an origin asks the operator first. Offered with the renderer's `pageCapture` and a
 * file sink.
 */
#[MCPRequiresAccountRights(BrowserAccountRights::USE_BROWSER)]
class AgentWebDownloadsMCPPackage extends MCPPackage
{
    public static ?string $name = 'agent.web.downloads';

    public static ?string $description = 'Pages, sites and files into the own drive: saveWebPage (text, HTML, pictures, screenshots, logo, all), saveWebSite (a whole site as a job), saveWebFile (files by address), getWebDownload (progress, stop, resume).';

    /** @var string[] The parts a page can keep */
    public const array PARTS = ['text', 'html', 'images', 'screenshots', 'logo', 'stylesheets', 'fonts', 'media', 'all'];

    /** @var string[] The picture selections */
    public const array IMAGE_SELECTIONS = ['content', 'all'];

    /** @var string[] The devices */
    public const array DEVICES = ['desktop', 'mobile'];

    public static function isAvailable(): bool
    {
        if (!AgentWebBrowserMCPPackage::isAvailable()) {
            return false;
        }
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        /** @var BrowserRendererService $browserRendererService */
        $browserRendererService = DDDService::instance()->getService(BrowserRendererService::class);
        return $browserFileSinksService->hasFileSink() && $browserRendererService->hasSessionFeature(BrowserRendererContract::FEATURE_PAGE_CAPTURE);
    }

    /**
     * Save web pages into the own drive (<web root> = the drive's web folder; the answer names it): per page a folder <web root>/<domain>/pages/<slug>/ with manifest.json (page facts,
     * every file with role, type from the bytes, size, source URL, alt text), page.md, page.html, source.html and
     * screenshots in 2000 px parts; pictures and other files once per site under <web root>/<domain>/assets/, the logo files in
     * <web root>/<domain>/. The slug is made from the whole address path (/de-de/funktionen → pages/de-de-funktionen/): the
     * answer names each page's folder, manifest and page.md exactly (getWebDownload again for a job that ran on). Without
     * `url` and `urls`: the page open in the browser session, as it is now (after clicks). Read the result with
     * readDocument (page.md, manifest.json) and viewImages; count and compare in the sandbox.
     *
     * @example {"url": "https://example.com/product"}
     * @example {"urls": ["https://a.example/", "https://b.example/"], "parts": ["text", "images", "screenshots"]}
     * @example {"url": "https://example.com/", "parts": ["logo"]}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('files and texts of third-party web pages')]
    #[MCPToolFetchesModelChosenUrl('url', 'urls')]
    #[MCPToolRefreshesState('a download reads the pages as they are now')]
    #[MCPToolExecutionTimeout(300, 'the detach window of the job (30 s) plus one page capture (PHP waits up to 190 s); the rest runs in the worker')]
    #[MCPToolSummary('Save pages into the own drive (<web root>/<domain>/pages/<slug>/: manifest.json, page.md, HTML, screenshots; pictures under assets/); no url = the browser session\'s page as it is now.')]
    public function saveWebPage(
        WebPageSaveRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserDownloadsService $browserDownloadsService,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        AgentToolCallProvenance $callProvenance
    ): WebDownloadMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $urls = $this->collectUrls($requestDto->url, $requestDto->urls, __FUNCTION__);
        $browserDownloadParameters = new BrowserDownloadParameters();
        $browserDownloadParameters->parts = $this->readParts($requestDto->parts);
        $browserDownloadParameters->imageSelection = $this->readChoice($requestDto->images, static::IMAGE_SELECTIONS, 'content', 'images');
        $browserDownloadParameters->device = $this->readChoice($requestDto->device, static::DEVICES, 'desktop', 'device');
        $sessionKey = null;
        $sessionPageUrl = null;
        if ($urls === []) {
            $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
            $sessionKey = $browserSession->sessionKey;
            $sessionPageUrl = $browserSession->currentUrl;
        }
        $ownerConsentReservations = $this->requireKnownOrigins($browserAgentSessionsService, $callProvenance, $urls, __FUNCTION__);
        $browserDownload = $browserDownloadsService->createJob(
            BrowserDownload::KIND_PAGE,
            $browserAgentSessionsService->buildFileSinkContext($callProvenance, __FUNCTION__),
            $urls,
            $browserDownloadParameters,
            $sessionKey,
            $sessionPageUrl
        );
        $this->markConsentsUsed($browserAgentSessionsService, $callProvenance, $ownerConsentReservations);
        $browserDownload = $browserDownloadsService->runJob($browserDownload, $this->findDetachWindowSeconds($callProvenance), false);
        $agentBackgroundJob = $this->detachIntoBackgroundJob($browserDownload, $callProvenance);
        return $this->buildDownloadResponse($browserDownload, $browserDownloadAnswersService->buildPagesAnswer($browserDownload, $agentBackgroundJob), $browserDownloadAnswersService, null, $agentBackgroundJob);
    }

    /**
     * Save a whole website into the own drive, as a job: from the start page every page of the same host (www. is the
     * same host) reached by links, breadth first, each address once; pages whose text equals a saved page are not
     * followed (calendars, filter permutations). Without `maxPages` it runs until the site is done or the operator
     * stops it. Default folder <web root>/<domain>; `folder` puts the site into a folder of the own drive the operator named.
     * Answers the job id and the folder; getWebDownload shows the progress, the conversation is told at the end.
     *
     * @example {"url": "https://example.com/"}
     * @example {"url": "https://example.com/", "folder": "research/sponsors"}
     * @example {"url": "https://example.com/", "pathPrefix": "/blog/", "parts": ["text", "images", "screenshots"]}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('files and texts of third-party web pages')]
    #[MCPToolFetchesModelChosenUrl('url')]
    #[MCPToolRefreshesState('a download reads the pages as they are now')]
    #[MCPToolExecutionTimeout(300, 'the detach window of the job (30 s) plus one page capture (PHP waits up to 190 s); the rest runs in the worker')]
    #[MCPToolSummary('Save a whole website (same host, every page once) into the own drive as a background job (default <web root>/<domain>, or a named folder); answers the job id and folder.')]
    public function saveWebSite(
        WebSiteSaveRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserDownloadsService $browserDownloadsService,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        AgentToolCallProvenance $callProvenance
    ): WebDownloadMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $urls = $this->collectUrls($requestDto->url, [], __FUNCTION__);
        if ($urls === []) {
            throw new BadRequestException('saveWebSite needs the start page as a full http(s) address in `url`.');
        }
        if (($requestDto->maxPages !== null && $requestDto->maxPages < 1) || ($requestDto->maxDepth !== null && $requestDto->maxDepth < 0)) {
            throw new BadRequestException('`maxPages` is at least 1 and `maxDepth` at least 0; leave both out for the whole site.');
        }
        $pathPrefix = $requestDto->pathPrefix !== null ? trim($requestDto->pathPrefix) : null;
        if ($pathPrefix !== null && $pathPrefix !== '' && !str_starts_with($pathPrefix, '/')) {
            $pathPrefix = '/' . $pathPrefix;
        }
        $browserDownloadParameters = new BrowserDownloadParameters();
        $browserDownloadParameters->parts = $this->readParts($requestDto->parts);
        $browserDownloadParameters->pathPrefix = $pathPrefix !== '' ? $pathPrefix : null;
        $browserDownloadParameters->maxPages = $requestDto->maxPages;
        $browserDownloadParameters->maxDepth = $requestDto->maxDepth;
        $folderPath = $this->readFolder($requestDto->folder);
        $ownerConsentReservations = $this->requireKnownOrigins($browserAgentSessionsService, $callProvenance, $urls, __FUNCTION__);
        $browserDownload = $browserDownloadsService->createJob(
            BrowserDownload::KIND_SITE,
            $browserAgentSessionsService->buildFileSinkContext($callProvenance, __FUNCTION__),
            $urls,
            $browserDownloadParameters,
            null,
            null,
            $folderPath
        );
        $this->markConsentsUsed($browserAgentSessionsService, $callProvenance, $ownerConsentReservations);
        $browserDownload = $browserDownloadsService->runJob($browserDownload, $this->findDetachWindowSeconds($callProvenance), false);
        $agentBackgroundJob = $this->detachIntoBackgroundJob($browserDownload, $callProvenance);
        $browserDownloadSavedPages = $browserDownloadAnswersService->findListedSavedPages($browserDownload);
        return $this->buildDownloadResponse(
            $browserDownload,
            $browserDownloadAnswersService->buildSiteAnswer($browserDownload, $agentBackgroundJob, $browserDownloadSavedPages),
            $browserDownloadAnswersService,
            $browserDownloadSavedPages,
            $agentBackgroundJob
        );
    }

    /**
     * Save files by their address (a PDF, a video, an archive, a data file) into the own drive, any size: streamed,
     * continued after an interruption. The type is read from the bytes; nothing is run. Default folder
     * <web root>/<domain>/files; `folder` puts them into a folder of the own drive the operator named.
     *
     * @example {"url": "https://example.com/report.pdf"}
     * @example {"urls": ["https://example.com/a.pdf", "https://example.com/b.pdf"], "folder": "research/funding"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('files from third-party web servers')]
    #[MCPToolFetchesModelChosenUrl('url', 'urls')]
    #[MCPToolRefreshesState('a download reads the files as they are now')]
    #[MCPToolExecutionTimeout(120, 'the detach window of the job (30 s); a larger file goes on in the worker')]
    #[MCPToolSummary('Save files by address (PDF, video, archive, any size) into the own drive; default <web root>/<domain>/files, or a named folder.')]
    public function saveWebFile(
        WebFileSaveRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserDownloadsService $browserDownloadsService,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        AgentToolCallProvenance $callProvenance
    ): WebDownloadMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $urls = $this->collectUrls($requestDto->url, $requestDto->urls, __FUNCTION__);
        if ($urls === []) {
            throw new BadRequestException('saveWebFile needs a full http(s) address in `url` or `urls`.');
        }
        $folderPath = $this->readFolder($requestDto->folder);
        $ownerConsentReservations = $this->requireKnownOrigins($browserAgentSessionsService, $callProvenance, $urls, __FUNCTION__);
        $browserDownload = $browserDownloadsService->createJob(
            BrowserDownload::KIND_FILES,
            $browserAgentSessionsService->buildFileSinkContext($callProvenance, __FUNCTION__),
            $urls,
            new BrowserDownloadParameters(),
            null,
            null,
            $folderPath
        );
        $this->markConsentsUsed($browserAgentSessionsService, $callProvenance, $ownerConsentReservations);
        $browserDownload = $browserDownloadsService->runJob($browserDownload, $this->findDetachWindowSeconds($callProvenance), false);
        $agentBackgroundJob = $this->detachIntoBackgroundJob($browserDownload, $callProvenance);
        return $this->buildDownloadResponse($browserDownload, $browserDownloadAnswersService->buildFilesAnswer($browserDownload, $agentBackgroundJob), $browserDownloadAnswersService, null, $agentBackgroundJob);
    }

    /**
     * The state of a download job of this conversation: progress (pages, files, bytes), what failed with its reason,
     * the folder, the folder and manifest of each saved page and, for a site, site.json. `stop` ends it (what is stored stays), `resume` continues a stopped or
     * stalled job where it stood. A running job notifies the conversation by itself when it ends: do not poll it.
     *
     * @example {"download": "dl-42"}
     * @example {"download": "dl-42", "action": "stop"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('addresses and titles of third-party web pages')]
    #[MCPToolRefreshesState('a job moves on in the background')]
    #[MCPToolExecutionTimeout(30, 'reads the job rows')]
    #[MCPToolSummary('State of a download job (progress, failures with reasons, folder, site.json); action stop or resume.')]
    public function getWebDownload(
        WebDownloadGetRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserDownloadsService $browserDownloadsService,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        AgentToolCallProvenance $callProvenance
    ): WebDownloadMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $browserDownload = $browserDownloadsService->findJobOfConversation($requestDto->download, $callProvenance->getTreeRootConversationIdForToolCall());
        if ($browserDownload === null) {
            throw new BadRequestException('No download ' . $requestDto->download . ' in this conversation: use the id a save tool answered (dl-…).');
        }
        $action = $requestDto->action !== null ? strtolower(trim($requestDto->action)) : null;
        $agentBackgroundJob = null;
        if ($action === 'stop') {
            $browserDownload = $this->getBrowserDownloadBackgroundJobsService()->stopDownloadByAgent($browserDownload);
        } elseif ($action === 'resume') {
            $resumeRefusal = in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true)
                ? $browserDownloadsService->findResumeRefusal($browserDownload)
                : null;
            if ($resumeRefusal !== null) {
                throw new BadRequestException($resumeRefusal);
            }
            if ($browserDownloadsService->resumeJob($browserDownload)) {
                $agentBackgroundJob = $this->getBrowserDownloadBackgroundJobsService()->startBackgroundJobOfResumedDownload($browserDownload, $callProvenance);
            }
        } elseif ($action !== null && $action !== '') {
            throw new BadRequestException('`action` is `stop` or `resume`; leave it out for the state.');
        }
        $browserDownload = $browserDownloadsService->refreshScanStates($browserDownload);
        $browserDownload = $browserDownloadsService->refreshCounters($browserDownload);
        $browserDownloadSavedPages = $browserDownloadAnswersService->findListedSavedPages($browserDownload);
        return $this->buildDownloadResponse(
            $browserDownload,
            $browserDownloadAnswersService->buildProgressAnswer($browserDownload, $agentBackgroundJob, $browserDownloadSavedPages),
            $browserDownloadAnswersService,
            $browserDownloadSavedPages,
            $agentBackgroundJob
        );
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
        ?AgentBackgroundJob $agentBackgroundJob = null
    ): WebDownloadMcpResponseDto {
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
     * The origin rule for every address: one the operator gave (or a start page of a named host, or one a result
     * showed) runs at once; any other asks the operator first.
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

    /**
     * @param string[] $parts
     * @return string[]
     */
    protected function readParts(array $parts): array
    {
        $readParts = [];
        foreach ($parts as $part) {
            $part = strtolower(trim((string)$part));
            if ($part === '') {
                continue;
            }
            if (!in_array($part, static::PARTS, true)) {
                throw new BadRequestException('`parts` takes ' . implode(', ', static::PARTS) . '; "' . mb_substr($part, 0, 40) . '" is none.');
            }
            $readParts[$part] = $part;
        }
        return array_values($readParts);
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
}
