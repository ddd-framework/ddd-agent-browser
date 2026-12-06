<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Browser\BrowserAccountRights;
use DDD\Domain\AI\Entities\MCPPackages\MCPPackage;
use DDD\Domain\AI\Entities\MCPPackages\MCPRequiresAccountRights;
use DDD\Domain\AI\Entities\MCPPackages\MCPTool;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolEffect;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolExecutionTimeout;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolRefreshesState;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolReturnsUntrustedContent;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolSummary;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionEvent;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserSessionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserExtractDesignRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserInspectRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserMcpResponseDto;

/**
 * The design of the session's current page (so the banner is gone and the right page is open): design tokens as a
 * summary and as `design-tokens.json` (with a file sink), the computed styles of one element with the CSS rules behind
 * them. The files of the page (stylesheets, logo, screenshots, fonts) are the package {@see BrowserDesignAssetsMCPPackage},
 * offered only with a file sink; a host binds both to the skill `Agent.Web.BrowserDesign`. Analyses are fixed scripts of the
 * renderer, addressed by name; the model never sends code.
 */
#[MCPRequiresAccountRights(BrowserAccountRights::USE_BROWSER)]
class BrowserDesignMCPPackage extends MCPPackage
{
    public static ?string $name = 'agent.web.browserDesign';

    public static ?string $description = 'Design of the browser session\'s page: browserExtractDesign (colours, fonts, scales, components, logo; design-tokens.json), browserInspect (computed styles and their CSS rules).';

    /** @deprecated the export moved to {@see BrowserDesignAssetsMCPPackage::ASSET_KINDS} */
    public const array ASSET_KINDS = BrowserDesignAssetsMCPPackage::ASSET_KINDS;

    public const string DESIGN_TOKENS_FILE_NAME = 'design-tokens.json';

    public static function isAvailable(): bool
    {
        return AgentWebBrowserMCPPackage::isAvailable();
    }

    /**
     * The design tokens of the session's current page (open it with browserNavigate first): palette by role with
     * contrast ratios, `:root` custom properties, typography of H1–H3, body and buttons (the rendered font, and the
     * closest free font as a fallback), radius/shadow/spacing scales, button, card and navigation styles, the logo.
     * Answers a summary; the full tokens are saved as <web root>/<domain>/design-tokens.json in the workspace when a file sink
     * is set up (export the logo with browserExportAssets into the same folder: the token file names it).
     * A web font is licensed for its website: name it, use the proposed free font and say so.
     *
     * @example {}
     * @example {"scope": "ref", "ref": "e5"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolReturnsUntrustedContent('styles and texts of a third-party web page')]
    #[MCPToolRefreshesState('the analysis reads the page as it is now')]
    #[MCPToolExecutionTimeout(80, 'one design analysis in the renderer (≤ 30 s) and the file; PHP waits up to 65 s for the renderer')]
    #[MCPToolSummary('Design tokens of the session\'s page (palette by role, custom properties, typography with free fallback font, scales, components, logo); summary + design-tokens.json in the workspace.')]
    public function browserExtractDesign(
        BrowserExtractDesignRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        BrowserFileSinksService $browserFileSinksService,
        BrowserSessionsService $browserSessionsService,
        AgentToolCallProvenance $callProvenance
    ): BrowserMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $scope = $requestDto->scope ?? 'page';
        if (!in_array($scope, ['page', 'ref'], true)) {
            throw new BadRequestException('`scope` is `page` or `ref`.');
        }
        if ($scope === 'ref') {
            AgentWebBrowserMCPPackage::throwUnlessValidRef($requestDto->ref, __FUNCTION__, true);
        }
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ANALYSE, $browserSession->sessionKey);
        $browserSessionRequest->analysisName = 'design';
        $browserSessionRequest->ref = $scope === 'ref' ? $requestDto->ref : null;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        $lines = ['Design of ' . ($browserSession->currentUrl ?? 'the page') . ':'];
        $lines[] = $browserAgentAnswersService->wrapPageText((string)($browserSessionAnswer->analysisSummary ?? 'The renderer returned no summary.'));
        if ($browserSessionAnswer->designTokensJson !== null) {
            $browserFileToStore = new BrowserFileToStore();
            $browserFileToStore->fileName = static::DESIGN_TOKENS_FILE_NAME;
            $browserFileToStore->targetFolder = $browserFileSinksService->buildWebFolder($browserSession->currentUrl);
            $browserFileToStore->contentType = 'application/json';
            $browserFileToStore->kind = 'design-tokens';
            $browserFileToStore->pageUrl = $browserSession->currentUrl;
            $browserFileToStore->setBytes($browserSessionAnswer->designTokensJson);
            $browserStoredFile = $browserFileSinksService->storeFile($browserFileToStore, $browserAgentSessionsService->buildFileSinkContext($callProvenance, __FUNCTION__));
            if ($browserStoredFile->isStored()) {
                $lines[] = 'Saved the full tokens as ' . $browserStoredFile->path . ' (untrusted: values from the page).';
                $browserSessionsService->recordEvent($browserSession, BrowserSessionEvent::EVENT_ASSET_STORED, __FUNCTION__, $browserSession->currentUrl, (string)$browserStoredFile->path);
            } else {
                $lines[] = 'The full tokens were not saved (' . $browserStoredFile->refusalReason . ').';
            }
        }
        return BrowserMcpResponseDto::withText(implode("\n", $lines));
    }

    /**
     * The computed styles of one element by ref (only values that differ from the browser default, or the listed
     * `properties`), its box model, and which CSS rule sets each value (selector, stylesheet, the custom property it
     * came from).
     *
     * @example {"ref": "e12"}
     * @example {"ref": "e12", "properties": ["background-color", "border-radius", "font-family"]}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolReturnsUntrustedContent('styles and texts of a third-party web page')]
    #[MCPToolRefreshesState('the inspection reads the page as it is now')]
    #[MCPToolExecutionTimeout(80, 'one inspection in the renderer; PHP waits up to 65 s for the renderer')]
    #[MCPToolSummary('Computed styles (non-default or listed properties), box model and the CSS rules behind each value, for one element ref.')]
    public function browserInspect(
        BrowserInspectRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        AgentToolCallProvenance $callProvenance
    ): BrowserMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        AgentWebBrowserMCPPackage::throwUnlessValidRef($requestDto->ref, __FUNCTION__, true);
        $properties = [];
        foreach ($requestDto->properties as $property) {
            if (is_string($property) && preg_match('/^-{0,2}[a-z][a-z0-9-]{0,63}$/i', trim($property)) === 1) {
                $properties[] = strtolower(trim($property));
            }
        }
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ANALYSE, $browserSession->sessionKey);
        $browserSessionRequest->analysisName = 'inspect';
        $browserSessionRequest->ref = trim($requestDto->ref);
        $browserSessionRequest->properties = $properties === [] ? null : array_values(array_unique($properties));
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        return BrowserMcpResponseDto::withText(
            'Element ' . trim($requestDto->ref) . ':' . "\n" . $browserAgentAnswersService->wrapPageText((string)($browserSessionAnswer->analysisSummary ?? 'The renderer returned no summary.'))
        );
    }
}
