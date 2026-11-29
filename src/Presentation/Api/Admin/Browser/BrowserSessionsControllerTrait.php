<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Browser;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Services\Browser\BrowserSessionsAdminService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsAdminService;
use DDD\Infrastructure\Exceptions\ConflictException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserDownloadFilesGetRequestDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserDownloadFilesGetResponseDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserDownloadGetRequestDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserDownloadGetResponseDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserDownloadsGetRequestDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserDownloadsGetResponseDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserRendererGetResponseDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserSessionClosePostRequestDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserSessionEventsGetRequestDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserSessionEventsGetResponseDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserSessionGetRequestDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserSessionGetResponseDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserSessionsGetRequestDto;
use DDD\Presentation\Api\Admin\Browser\Dtos\BrowserSessionsGetResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;

/**
 * The browser endpoints of an admin API: the agents' browser sessions (newest first, by status, conversation or
 * account), one session with its log, closing an open session, the check of the renderer deployments
 * ({@see BrowserSessionsAdminService}), and the download jobs (newest first, one job with its pages, its files,
 * stopping and resuming; {@see BrowserDownloadsAdminService}). An application mounts them with one controller of its own, which sets the path
 * prefix, the tag and the access:
 *
 *     #[Route('/maintenance/browser')]
 *     #[Tag(group: 'Maintenance', name: 'BrowserSessions', description: 'The agents\' browser sessions and the renderer')]
 *     class AdminBrowserSessionsController extends AdminController
 *     {
 *         use BrowserSessionsControllerTrait;
 *
 *         protected function throwForbiddenUnlessBrowserAccessAllowed(): void { … superadmin only … }
 *     }
 *
 * URLs, titles, file names, log details and reasons are third-party text: a screen shows them as text only. Reads:
 * `listBrowserSessions`, `getBrowserRenderer`, `getBrowserSession`, `listBrowserSessionEvents`, `listBrowserDownloads`,
 * `getBrowserDownload`, `listBrowserDownloadFiles`; writes: `closeBrowserSession`, `stopBrowserDownload`,
 * `resumeBrowserDownload`.
 */
trait BrowserSessionsControllerTrait
{
    /**
     * The browser sessions, newest first; whether sessions are switched on and a renderer is configured.
     */
    #[Get('/sessions')]
    #[Summary('BrowserSessions List')]
    public function listBrowserSessions(
        BrowserSessionsGetRequestDto $requestDto,
        BrowserSessionsAdminService $browserSessionsAdminService
    ): BrowserSessionsGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $limit = $browserSessionsAdminService->normalizeSessionsLimit((int)$requestDto->limit);
        $browserSessions = $browserSessionsAdminService->findSessions(
            $requestDto->status,
            $requestDto->conversationId,
            $requestDto->accountId,
            $limit,
            (int)$requestDto->offset
        );
        $responseDto = new BrowserSessionsGetResponseDto();
        $responseDto->hasMore = $browserSessionsAdminService->hasMoreThan($browserSessions, $limit);
        $responseDto->sessions = $browserSessions;
        $responseDto->areSessionsEnabled = $browserSessionsAdminService->areSessionsEnabled();
        $responseDto->isConfigured = $browserSessionsAdminService->isSessionEndpointConfigured();
        return $responseDto;
    }

    /**
     * The renderer deployments checked against this package: `/healthz`, contract version, session role.
     */
    #[Get('/renderer')]
    #[Summary('BrowserRenderer Check')]
    public function getBrowserRenderer(BrowserSessionsAdminService $browserSessionsAdminService): BrowserRendererGetResponseDto
    {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $responseDto = new BrowserRendererGetResponseDto();
        $responseDto->deploymentChecks = $browserSessionsAdminService->checkRendererDeployments();
        $responseDto->isHealthy = $responseDto->deploymentChecks->areAllHealthy();
        $responseDto->packageContractVersion = BrowserRendererContract::CONTRACT_VERSION;
        $responseDto->minimumContractVersion = BrowserRendererContract::MINIMUM_CONTRACT_VERSION;
        $responseDto->areSessionsEnabled = $browserSessionsAdminService->areSessionsEnabled();
        return $responseDto;
    }

    /**
     * One browser session.
     *
     * @throws NotFoundException
     */
    #[Get('/sessions/{browserSessionId}', requirements: ['browserSessionId' => '\d+'])]
    #[Summary('BrowserSession Details')]
    public function getBrowserSession(
        BrowserSessionGetRequestDto $requestDto,
        BrowserSessionsAdminService $browserSessionsAdminService
    ): BrowserSessionGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $responseDto = new BrowserSessionGetResponseDto();
        $responseDto->session = $browserSessionsAdminService->findSession($requestDto->browserSessionId);
        return $responseDto;
    }

    /**
     * The log of one browser session, oldest first.
     *
     * @throws NotFoundException
     */
    #[Get('/sessions/{browserSessionId}/events', requirements: ['browserSessionId' => '\d+'])]
    #[Summary('BrowserSession Events')]
    public function listBrowserSessionEvents(
        BrowserSessionEventsGetRequestDto $requestDto,
        BrowserSessionsAdminService $browserSessionsAdminService
    ): BrowserSessionEventsGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $browserSession = $browserSessionsAdminService->findSession($requestDto->browserSessionId);
        $responseDto = new BrowserSessionEventsGetResponseDto();
        $responseDto->events = $browserSessionsAdminService->findEventsOfSession($browserSession, $requestDto->limit);
        return $responseDto;
    }

    /**
     * Closes an open browser session: the renderer closes the context, the log names the reason; the agent's next
     * navigation opens a new session.
     *
     * @throws NotFoundException
     * @throws ConflictException When the session is no longer open
     */
    #[Post('/sessions/{browserSessionId}/close', requirements: ['browserSessionId' => '\d+'])]
    #[Summary('BrowserSession Close')]
    public function closeBrowserSession(
        BrowserSessionClosePostRequestDto $requestDto,
        BrowserSessionsAdminService $browserSessionsAdminService
    ): BrowserSessionGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $browserSession = $browserSessionsAdminService->findSession($requestDto->browserSessionId);
        $responseDto = new BrowserSessionGetResponseDto();
        $responseDto->session = $browserSessionsAdminService->closeSession($browserSession, $requestDto->reason);
        return $responseDto;
    }

    /**
     * The download jobs of pages, sites and files, newest first.
     */
    #[Get('/downloads')]
    #[Summary('BrowserDownloads List')]
    public function listBrowserDownloads(
        BrowserDownloadsGetRequestDto $requestDto,
        BrowserDownloadsAdminService $browserDownloadsAdminService
    ): BrowserDownloadsGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $limit = $browserDownloadsAdminService->normalizeLimit((int)$requestDto->limit);
        $browserDownloads = $browserDownloadsAdminService->findDownloads($requestDto->state, $requestDto->conversationId, $requestDto->accountId, $limit, (int)$requestDto->offset);
        $responseDto = new BrowserDownloadsGetResponseDto();
        $responseDto->hasMore = $browserDownloadsAdminService->hasMoreThan($browserDownloads, $limit);
        $responseDto->downloads = $browserDownloads;
        return $responseDto;
    }

    /**
     * One download job with its pages.
     *
     * @throws NotFoundException
     */
    #[Get('/downloads/{browserDownloadId}', requirements: ['browserDownloadId' => '\d+'])]
    #[Summary('BrowserDownload Details')]
    public function getBrowserDownload(
        BrowserDownloadGetRequestDto $requestDto,
        BrowserDownloadsAdminService $browserDownloadsAdminService
    ): BrowserDownloadGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        return $this->buildBrowserDownloadResponse($browserDownloadsAdminService, $browserDownloadsAdminService->findDownload($requestDto->browserDownloadId));
    }

    /**
     * The files of one download job, in order (of one page, in one state).
     *
     * @throws NotFoundException
     */
    #[Get('/downloads/{browserDownloadId}/files', requirements: ['browserDownloadId' => '\d+'])]
    #[Summary('BrowserDownload Files')]
    public function listBrowserDownloadFiles(
        BrowserDownloadFilesGetRequestDto $requestDto,
        BrowserDownloadsAdminService $browserDownloadsAdminService
    ): BrowserDownloadFilesGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $browserDownload = $browserDownloadsAdminService->findDownload($requestDto->browserDownloadId);
        $limit = $browserDownloadsAdminService->normalizeLimit((int)$requestDto->limit);
        $browserDownloadFiles = $browserDownloadsAdminService->findFilesOfDownload($browserDownload, $requestDto->browserDownloadPageId, $requestDto->state, $limit, (int)$requestDto->offset);
        $responseDto = new BrowserDownloadFilesGetResponseDto();
        $responseDto->hasMore = $browserDownloadsAdminService->hasMoreThan($browserDownloadFiles, $limit);
        $responseDto->files = $browserDownloadFiles;
        return $responseDto;
    }

    /**
     * Stops a running download job; what is stored stays.
     *
     * @throws NotFoundException
     * @throws ConflictException When the job is not running
     */
    #[Post('/downloads/{browserDownloadId}/stop', requirements: ['browserDownloadId' => '\d+'])]
    #[Summary('BrowserDownload Stop')]
    public function stopBrowserDownload(
        BrowserDownloadGetRequestDto $requestDto,
        BrowserDownloadsAdminService $browserDownloadsAdminService
    ): BrowserDownloadGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $browserDownload = $browserDownloadsAdminService->stopDownload($browserDownloadsAdminService->findDownload($requestDto->browserDownloadId));
        return $this->buildBrowserDownloadResponse($browserDownloadsAdminService, $browserDownload);
    }

    /**
     * Resumes a stopped or stalled download job where it stood.
     *
     * @throws NotFoundException
     * @throws ConflictException When the job is neither stopped nor stalled
     */
    #[Post('/downloads/{browserDownloadId}/resume', requirements: ['browserDownloadId' => '\d+'])]
    #[Summary('BrowserDownload Resume')]
    public function resumeBrowserDownload(
        BrowserDownloadGetRequestDto $requestDto,
        BrowserDownloadsAdminService $browserDownloadsAdminService
    ): BrowserDownloadGetResponseDto {
        $this->throwForbiddenUnlessBrowserAccessAllowed();
        $browserDownload = $browserDownloadsAdminService->resumeDownload($browserDownloadsAdminService->findDownload($requestDto->browserDownloadId));
        return $this->buildBrowserDownloadResponse($browserDownloadsAdminService, $browserDownload);
    }

    protected function buildBrowserDownloadResponse(BrowserDownloadsAdminService $browserDownloadsAdminService, BrowserDownload $browserDownload): BrowserDownloadGetResponseDto
    {
        $responseDto = new BrowserDownloadGetResponseDto();
        $responseDto->download = $browserDownload;
        $responseDto->pages = $browserDownloadsAdminService->findPagesOfDownload($browserDownload);
        return $responseDto;
    }

    /**
     * The access hook of every browser endpoint, called first. Empty by default: the application restricts the path
     * (`access_control`) and overrides this for an account predicate (operators only) by throwing a
     * {@see ForbiddenException}.
     *
     * @throws ForbiddenException
     */
    protected function throwForbiddenUnlessBrowserAccessAllowed(): void
    {
    }
}
