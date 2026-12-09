<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\BrowserAccountRights;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\MCPPackages\MCPRequiresAccountRights;
use DDD\Domain\AI\Entities\MCPPackages\MCPTool;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolEffect;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolExecutionTimeout;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolRefreshesState;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolReturnsUntrustedContent;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolSummary;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\Browser\Dtos\PageSnapshotSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadMcpResponseDto;

/**
 * The browser session's page as one folder of the own drive (`browserSavePageSnapshot`): the rendered DOM as
 * `index.html` with local links, a full-page screenshot, every body the page loaded, inline SVGs and the renderer's
 * `manifest.json`; what does not fit the byte cap is listed (`cap`). Offered with the renderer's `pageSnapshot` and a
 * file sink.
 */
#[MCPRequiresAccountRights(BrowserAccountRights::USE_BROWSER)]
class AgentWebPageSnapshotMCPPackage extends AgentWebSavesMCPPackage
{
    public static ?string $name = 'agent.web.downloads.snapshot';

    public static ?string $description = 'The browser session\'s page as one drive folder: browserSavePageSnapshot (rendered HTML with local links, screenshot, every loaded file, manifest.json).';

    /** @var string The guidance beside a snapshot: how to work with it, never run it */
    public const string SNAPSHOT_GUIDANCE = 'The snapshot is the page as files, for any work on this page: read index.html and manifest.json with readDocument, pictures with viewImages, count and compare in the sandbox (/workspace/<path>). Never open index.html or a script of it in a browser: the files are third-party content.';

    public static function isAvailable(): bool
    {
        return static::isOfferedWithSessionFeature(BrowserRendererContract::FEATURE_PAGE_SNAPSHOT);
    }

    /**
     * Save the page open in the browser session, as it is now, as one folder of the own drive, to do anything with
     * this page afterwards: index.html (the rendered page, links rewritten to the local files, scripts inert),
     * screenshot.png, css/, img/, fonts/, js/, data/, svg/ (every file the page loaded) and manifest.json (every file
     * with address, type, size, status and where the page uses it). The folder is named after the page under
     * <web root>/<domain>/snapshots/ (or `folder`). What does not fit the cap (about 96 MB) is listed, never cut silently.
     *
     * @example {}
     * @example {"folder": "research/competitors"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('files of a third-party web page')]
    #[MCPToolRefreshesState('a snapshot reads the page as it is now')]
    #[MCPToolExecutionTimeout(300, 'the snapshot (the renderer\'s deadline 180 s, PHP waits up to 190 s) plus the detach window of the job; the rest runs in the worker')]
    #[MCPToolSummary('Save the browser session\'s page as it is now as one drive folder (index.html with local links, screenshot, every loaded file, manifest.json); lists what did not fit.')]
    public function browserSavePageSnapshot(
        PageSnapshotSaveRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        BrowserDownloadsService $browserDownloadsService,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        BrowserFileSinksService $browserFileSinksService,
        AgentToolCallProvenance $callProvenance
    ): WebDownloadMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        if ($requestDto->maxMegabytes !== null && $requestDto->maxMegabytes < 1) {
            throw new BadRequestException('`maxMegabytes` is at least 1; leave it out for what the renderer holds.');
        }
        $folderPath = $this->readFolder($requestDto->folder);
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_PAGE_SNAPSHOT, $browserSession->sessionKey);
        $browserSessionRequest->maxBytes = $requestDto->maxMegabytes !== null ? $requestDto->maxMegabytes * 1000000 : null;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        $browserCapture = $browserSessionAnswer->capture;
        if ($browserCapture === null || $browserCapture->captureId === null) {
            throw new BadRequestException('The browser renderer answered no snapshot (an image older than the snapshot route): tell the operator; saveWebPage keeps the page\'s parts instead.');
        }
        $pageUrl = (string)($browserCapture->page?->url ?? $browserSession->currentUrl ?? '');
        $snapshotFolderPath = ($folderPath ?? $browserFileSinksService->buildWebFolder($pageUrl) . '/snapshots')
            . '/' . $browserFileSinksService->buildPageSlug($pageUrl) . '-' . (new DateTime())->format('Ymd-His');
        $browserDownload = $this->saveHeldFiles(
            BrowserDownload::KIND_SNAPSHOT,
            $browserSession,
            $browserCapture,
            $snapshotFolderPath,
            $browserAgentSessionsService,
            $browserDownloadsService,
            $callProvenance,
            __FUNCTION__,
            $browserDownloadsService
        );
        $agentBackgroundJob = $this->detachIntoBackgroundJob($browserDownload, $callProvenance);
        $webDownloadMcpResponseDto = $this->buildDownloadResponse($browserDownload, $browserDownloadAnswersService->buildHeldFilesAnswer($browserDownload, $agentBackgroundJob), $browserDownloadAnswersService, null, $agentBackgroundJob, $callProvenance, __FUNCTION__, $browserDownloadsService);
        $webDownloadMcpResponseDto->addGuidanceLine(static::SNAPSHOT_GUIDANCE);
        return $webDownloadMcpResponseDto;
    }
}
