<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\BrowserAccountRights;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserLogoCandidates;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Widgets\ImageGalleryConversationWidget;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadOutcomesService;
use DDD\Domain\AI\Entities\MCPPackages\MCPRequiresAccountRights;
use DDD\Domain\AI\Entities\MCPPackages\MCPTool;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolEffect;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolExecutionTimeout;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolRefreshesState;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolReturnsUntrustedContent;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolSummary;
use DDD\Domain\AI\Exceptions\Conversations\AgentRunClaimLostException;
use DDD\Domain\AI\Exceptions\Conversations\AgentToolExecutionTimeoutException;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\AI\Services\Conversations\AIConversationMessagesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Mcp\Client\Browser\Dtos\LogoFindRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebDownloadMcpResponseDto;
use Throwable;

/**
 * The logo of the browser session's page, chosen and never guessed (`browserFindLogo`): the renderer's ranking (home
 * link in the navigation, declared logo, footer, touch icon, favicon) with a confidence per candidate and a contact
 * sheet the operator sees as an image gallery; `candidate` saves the chosen one. A list never claims a saved logo.
 * Offered with the renderer's `logoCandidates` and a file sink.
 */
#[MCPRequiresAccountRights(BrowserAccountRights::USE_BROWSER)]
class AgentWebLogoMCPPackage extends AgentWebSavesMCPPackage
{
    public static ?string $name = 'agent.web.downloads.logo';

    public static ?string $description = 'The logo of the browser session\'s page: browserFindLogo (candidates with confidence and a contact sheet shown to the operator; candidate saves the chosen one).';

    /** @var string The name of the gallery (its pick sentence names it: `ImageGallery logo: …`) */
    public const string GALLERY_NAME = 'logo';

    /** @var string The renderer's name of the contact sheet of the candidates */
    public const string CONTACT_SHEET_FILE_NAME = 'logo-candidates.png';

    /** @var string Guidance beside a candidate list */
    public const string CANDIDATES_GUIDANCE = 'No logo was saved by this call. Look at the contact sheet with viewImages before you name a candidate the logo. When the decision is not clear, ask the operator which number is the logo; then browserFindLogo with that candidate saves it. Never repeat the same save; a wrong or missing logo: list the candidates again or narrow the search with a ref. ' . self::LATER_CHOICE_GUIDANCE;

    /** @var string How a choice the operator makes later is saved without a new navigation and ranking */
    public const string LATER_CHOICE_GUIDANCE = 'The browser session ends after a few idle minutes: when the operator chooses later and this page is no longer open, save the chosen candidate with saveWebFile and its address from this list (no new navigation, no new ranking); only a candidate without an address needs the page again.';

    /** @var string Guidance beside a saved candidate */
    public const string SAVED_GUIDANCE = 'When you chose this candidate yourself, look at logo.png with viewImages before you tell the operator it is the logo; if it is not, call browserFindLogo without a candidate and pick another one. A number the operator chose is the logo: no look needed.';

    /** @var string Guidance beside a logo saved at once by `saveIfClear` */
    public const string DIRECT_SAVE_GUIDANCE = 'Saved at once because the ranking was clear; no look at the picture is needed. Go on with the next item; name in your summary only the logos you had doubts about.';

    public static function isAvailable(): bool
    {
        return static::isOfferedWithSessionFeature(BrowserRendererContract::FEATURE_LOGO_CANDIDATES);
    }

    /**
     * Find the logo of the page open in the browser session. Without `candidate`: the top 5 candidates (place, type,
     * size, confidence, address) and the decision (clear: one is clearly ahead; unsure: ask the operator; none) plus a
     * contact sheet of all candidates, numbered, shown to the operator as a gallery; nothing is saved as the logo. With
     * `candidate` (the number of that list): saves that candidate's logo files (logo.svg, logo.png, …) into
     * <web root>/<domain>/. `saveIfClear` (a bulk task): saves the best candidate at once when the ranking is clear,
     * with no contact sheet stored or shown; otherwise the list. `ref` searches only inside one element.
     *
     * @example {}
     * @example {"saveIfClear": true}
     * @example {"candidate": 2}
     * @example {"ref": "e3"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('pictures and addresses of a third-party web page')]
    #[MCPToolRefreshesState('the ranking reads the page as it is now')]
    #[MCPToolExecutionTimeout(150, 'one renderer ranking or save (≤ 60 s) plus the detach window of the job')]
    #[MCPToolSummary('Logo of the browser session\'s page: candidates with confidence and a contact sheet shown to the operator (nothing saved); candidate N saves that one; saveIfClear saves a clear best at once.')]
    public function browserFindLogo(
        LogoFindRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        BrowserDownloadsService $browserDownloadsService,
        BrowserDownloadAnswersService $browserDownloadAnswersService,
        BrowserFileSinksService $browserFileSinksService,
        AgentToolCallProvenance $callProvenance
    ): WebDownloadMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        if ($requestDto->candidate !== null && ($requestDto->candidate < 1 || $requestDto->candidate > 5)) {
            throw new BadRequestException('`candidate` is the number of the list browserFindLogo answered (1 to 5); leave it out for the list.');
        }
        $ref = $requestDto->ref !== null && trim($requestDto->ref) !== '' ? trim($requestDto->ref) : null;
        AgentWebBrowserMCPPackage::throwUnlessValidRef($ref, __FUNCTION__, false);
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_LOGO, $browserSession->sessionKey);
        $browserSessionRequest->ref = $ref;
        $browserSessionRequest->candidate = $requestDto->candidate;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        $directSaveCandidate = $requestDto->candidate === null && $requestDto->saveIfClear === true
            ? ($browserSessionAnswer->logoCandidates ?? new BrowserLogoCandidates())->findDirectSaveCandidate($browserSessionAnswer->logoDecision)
            : null;
        if ($directSaveCandidate !== null) {
            // a clear best in a bulk task: saved at once; the ranking's contact sheet is neither stored nor shown
            $browserSessionAnswer = $this->runCandidateSave($browserAgentSessionsService, $browserAgentAnswersService, $browserSession, $ref, (int)$directSaveCandidate->candidate);
        }
        $pageUrl = $browserSessionAnswer->capture?->page?->url ?? $browserSessionAnswer->finalUrl ?? $browserSession->currentUrl;
        $browserLogoCandidates = $browserSessionAnswer->logoCandidates ?? new BrowserLogoCandidates();
        $candidateLines = $browserLogoCandidates->describeLines();
        $browserCapture = $browserSessionAnswer->capture;
        if ($browserCapture === null || ($browserCapture->files?->count() ?? 0) === 0 && ($browserCapture->skippedFiles?->count() ?? 0) === 0) {
            // nothing to store: no candidate at all, or the renderer made no file
            $answerLines = ['No logo was saved. Logo candidates of ' . ($pageUrl ?? 'the page') . ': ' . ($candidateLines === [] ? 'none' : '') . ' (decision: ' . ($browserSessionAnswer->logoDecision ?? BrowserRendererContract::LOGO_DECISION_NONE) . ').'];
            array_push($answerLines, ...$candidateLines);
            $webDownloadMcpResponseDto = WebDownloadMcpResponseDto::withText(implode("\n", $answerLines));
            $webDownloadMcpResponseDto->addGuidanceLine(static::CANDIDATES_GUIDANCE);
            $callProvenance->reportOutcome(BrowserDownloadOutcomesService::buildOutcomeOfLogoSearch($pageUrl, count($candidateLines)));
            return $webDownloadMcpResponseDto;
        }
        $browserDownload = $this->saveHeldFiles(
            BrowserDownload::KIND_ASSETS,
            $browserSession,
            $browserCapture,
            $browserFileSinksService->buildWebFolder($pageUrl),
            $browserAgentSessionsService,
            $browserDownloadsService,
            $callProvenance,
            __FUNCTION__,
            $browserDownloadsService
        );
        $agentBackgroundJob = $this->detachIntoBackgroundJob($browserDownload, $callProvenance);
        $heldFilesAnswer = $browserDownloadAnswersService->buildHeldFilesAnswer($browserDownload, $agentBackgroundJob);
        if ($requestDto->candidate !== null || $directSaveCandidate !== null) {
            $chosenLine = ($directSaveCandidate !== null ? 'Saved at once (clear ranking). ' : '')
                . ($browserSessionAnswer->chosenLogoCandidate !== null ? 'Chosen candidate: ' . $browserSessionAnswer->chosenLogoCandidate->describe() : 'Chosen candidate: ' . ($requestDto->candidate ?? $directSaveCandidate->candidate));
            $webDownloadMcpResponseDto = $this->buildDownloadResponse($browserDownload, $heldFilesAnswer . "\n" . $chosenLine, $browserDownloadAnswersService, null, $agentBackgroundJob, $callProvenance, __FUNCTION__, $browserDownloadsService);
            $webDownloadMcpResponseDto->addGuidanceLine($directSaveCandidate !== null ? static::DIRECT_SAVE_GUIDANCE : static::SAVED_GUIDANCE);
            $callProvenance->reportOutcome(BrowserDownloadOutcomesService::buildOutcomeOfLogoSearch($pageUrl, count($candidateLines), $callProvenance->reportedOutcome, true));
            return $webDownloadMcpResponseDto;
        }
        // a list: only the contact sheet is stored; the result must never read as a saved logo
        $answerLines = [
            $heldFilesAnswer,
            'This stored only the contact sheet of the candidates; no logo was saved.',
            'Logo candidates of ' . ($pageUrl ?? 'the page') . ' (decision: ' . ($browserSessionAnswer->logoDecision ?? '?') . '; clear = one is clearly ahead, unsure = not clearly ahead):',
            ...$candidateLines,
        ];
        $contactSheetReference = $browserDownloadAnswersService->findStoredFileReference($browserDownload, static::CONTACT_SHEET_FILE_NAME);
        $galleryNote = $contactSheetReference !== null
            ? $this->showContactSheetToOperator($callProvenance, $contactSheetReference, $pageUrl, count($candidateLines))
            : null;
        $answerLines[] = $galleryNote ?? 'The contact sheet was not shown to the operator (the drive named no file reference for it).';
        $webDownloadMcpResponseDto = $this->buildDownloadResponse($browserDownload, implode("\n", $answerLines), $browserDownloadAnswersService, null, $agentBackgroundJob, $callProvenance, __FUNCTION__, $browserDownloadsService);
        $webDownloadMcpResponseDto->addGuidanceLine(static::CANDIDATES_GUIDANCE);
        $callProvenance->reportOutcome(BrowserDownloadOutcomesService::buildOutcomeOfLogoSearch($pageUrl, count($candidateLines), $callProvenance->reportedOutcome));
        return $webDownloadMcpResponseDto;
    }

    /**
     * The renderer's save of one candidate of the ranking just answered (the same request as `candidate`).
     *
     * @throws BadRequestException
     */
    protected function runCandidateSave(
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        BrowserSession $browserSession,
        ?string $ref,
        int $candidate
    ): BrowserSessionAnswer {
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_LOGO, $browserSession->sessionKey);
        $browserSessionRequest->ref = $ref;
        $browserSessionRequest->candidate = $candidate;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, 'browserFindLogo');
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        return $browserSessionAnswer;
    }

    /**
     * Writes the contact sheet into the chat as an image gallery (ddd-agents' `ImageGallery`, one tile) so the operator
     * sees the numbered candidates; answers the sentence for the result, or null when no gallery could be written (a
     * reference that is no file reference, an agents version without the widget, the write failed).
     */
    protected function showContactSheetToOperator(AgentToolCallProvenance $callProvenance, string $contactSheetReference, ?string $pageUrl, int $candidateCount): ?string
    {
        if (!class_exists(ImageGalleryConversationWidget::class)) {
            return null;
        }
        $imageGalleryConversationWidget = new ImageGalleryConversationWidget();
        $host = parse_url((string)$pageUrl, PHP_URL_HOST);
        $imageGalleryConversationWidget->title = 'Logo candidates' . (is_string($host) && $host !== '' ? ' of ' . $host : '');
        $imageGalleryConversationWidget->name = static::GALLERY_NAME;
        $imageGalleryConversationWidget->selection = ImageGalleryConversationWidget::SELECTION_NONE;
        $imageGalleryConversationWidget->widgetSelfHydrationKey = $callProvenance->agentSpace?->getWidgetSelfHydrationKey();
        if (!$imageGalleryConversationWidget->addFile($contactSheetReference, 'Candidates 1–' . max(1, $candidateCount), 'Numbered as in the list')) {
            return null;
        }
        try {
            $conversationWidgetDelivery = $this->getAIConversationMessagesService()->appendWidget($callProvenance, $imageGalleryConversationWidget);
        } catch (AgentRunClaimLostException|AgentToolExecutionTimeoutException $exception) {
            throw $exception;
        } catch (Throwable) {
            return null;
        }
        return $imageGalleryConversationWidget->buildDictationNote($conversationWidgetDelivery, 'Name the candidates by their numbers and ask which one is the logo.')
            ?? 'The contact sheet (' . $contactSheetReference . ') is shown to the operator as an image gallery with the numbered candidates.';
    }

    protected function getAIConversationMessagesService(): AIConversationMessagesService
    {
        /** @var AIConversationMessagesService $aIConversationMessagesService */
        $aIConversationMessagesService = DDDService::instance()->getService(AIConversationMessagesService::class);
        return $aIConversationMessagesService;
    }
}
