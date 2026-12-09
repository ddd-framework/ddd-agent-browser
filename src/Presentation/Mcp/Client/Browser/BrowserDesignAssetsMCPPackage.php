<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser;

use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadOutcomesService;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadConversationFilesService;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFiles;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFile;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeText;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeTarget;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeIssue;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeFileReference;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcome;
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
use DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Browser\BrowserSessionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserExportAssetsRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserGuidedMcpResponseDto;

/**
 * The files of the session's current page (stylesheets, logo, screenshots, fonts) through the host's file sink.
 * Offered only beside a file sink (without one the tool is not listed); a host binds it to `Agent.Web.BrowserDesign`
 * beside {@see BrowserDesignMCPPackage}. Whole pages, all pictures and sites: {@see AgentWebDownloadsMCPPackage}.
 */
#[MCPRequiresAccountRights(BrowserAccountRights::USE_BROWSER)]
class BrowserDesignAssetsMCPPackage extends MCPPackage
{
    public static ?string $name = 'agent.web.browserDesign.assets';

    public static ?string $description = 'Files of the browser session\'s page into the workspace: browserExportAssets (stylesheets, logo, screenshots, fonts).';

    public const array ASSET_KINDS = ['stylesheets', 'logo', 'screenshots', 'fonts'];

    /** @var array<string, string> The renderer's kind of a file → the asked kind */
    public const array RENDERER_KIND_TO_ASSET_KIND = ['stylesheet' => 'stylesheets', 'screenshot' => 'screenshots', 'font' => 'fonts', 'logo' => 'logo'];

    public static function isAvailable(): bool
    {
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        return AgentWebBrowserMCPPackage::isAvailable() && $browserFileSinksService->hasFileSink();
    }

    /** The asked kind of a file the renderer names in the singular; a kind already in the plural stays */
    public static function mapRendererKindToAssetKind(?string $rendererKind): ?string
    {
        if ($rendererKind === null) {
            return null;
        }
        return static::RENDERER_KIND_TO_ASSET_KIND[$rendererKind] ?? $rendererKind;
    }

    /**
     * Files of the session's current page into the workspace, through the host's file sink (type read from the bytes,
     * malware scan, stored as untrusted): `stylesheets` (resolved), `logo` (SVG without scripts, plus PNG),
     * `screenshots`, `fonts` (only when the operator asked; say that their licence rarely allows reuse). A foreign logo
     * is fine in an internal pitch, never in something published: say so when you place one.
     *
     * @example {"kinds": ["logo", "stylesheets"]}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::WORKSPACE)]
    #[MCPToolReturnsUntrustedContent('files of a third-party web page')]
    #[MCPToolRefreshesState('the export reads the page as it is now')]
    #[MCPToolExecutionTimeout(90, 'the renderer fetches the files of the asked kinds in one analysis (≤ 60 s)')]
    #[MCPToolSummary('Save files of the session\'s page into the workspace via the file sink: stylesheets, logo, screenshots, fonts (fonts only on request; licence note).')]
    public function browserExportAssets(
        BrowserExportAssetsRequestDto $requestDto,
        BrowserAgentSessionsService $browserAgentSessionsService,
        BrowserFileSinksService $browserFileSinksService,
        BrowserSessionsService $browserSessionsService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        AgentToolCallProvenance $callProvenance
    ): BrowserGuidedMcpResponseDto {
        $browserAgentSessionsService->requireInteractiveBrowsing();
        $kinds = array_values(array_intersect(static::ASSET_KINDS, array_map('strval', $requestDto->kinds)));
        if ($kinds === []) {
            throw new BadRequestException('`kinds` lists at least one of: ' . implode(', ', static::ASSET_KINDS) . '.');
        }
        $browserSession = $browserAgentSessionsService->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_ANALYSE, $browserSession->sessionKey);
        $browserSessionRequest->analysisName = BrowserRendererContract::ANALYSIS_ASSETS;
        $browserSessionRequest->kinds = $kinds;
        $browserSessionAnswer = $browserAgentSessionsService->runAction($browserSession, $browserSessionRequest, __FUNCTION__);
        $refusalText = $browserAgentAnswersService->buildRefusalText($browserSessionAnswer);
        if ($refusalText !== null) {
            throw new BadRequestException($refusalText);
        }
        $fileSinkContext = $browserAgentSessionsService->buildFileSinkContext($callProvenance, __FUNCTION__);
        $lines = [];
        $storedCount = 0;
        // the conversation view: the stored files under this call, an outcome with what was left out
        $toolCallOutcome = ToolCallOutcome::of('web.assetsExported', ToolCallOutcome::STATUS_DONE, $browserSession->currentUrl !== null ? ToolCallOutcomeTarget::url($browserSession->currentUrl) : null);
        $agentConversationDownloadedFiles = new AgentConversationDownloadedFiles();
        $unsavedCount = 0;
        foreach ($browserSessionAnswer->assetFiles?->getElements() ?? [] as $browserAssetFile) {
            $bytes = base64_decode((string)$browserAssetFile->content, true);
            if ($bytes === false || $bytes === '') {
                $lines[] = '- ' . ($browserAssetFile->name ?? 'a file') . ': not saved (the renderer answered empty or unreadable bytes)';
                $unsavedCount++;
                $toolCallOutcome->addIssue($browserAssetFile->kind, $browserAssetFile->sourceUrl !== null ? ToolCallOutcomeText::shortenAddress($browserAssetFile->sourceUrl) : $browserAssetFile->name, BrowserDownloadOutcomesService::REASON_NOT_SAVED);
                continue;
            }
            $browserFileToStore = new BrowserFileToStore();
            // the renderer names the kind in the singular (`stylesheet`, `screenshot`, `font`), the sink files by the asked kind
            $browserFileToStore->kind = static::mapRendererKindToAssetKind($browserAssetFile->kind);
            $browserFileToStore->sourceUrl = $browserAssetFile->sourceUrl;
            $browserFileToStore->pageUrl = $browserSession->currentUrl;
            $browserFileToStore->contentType = $browserFileSinksService->detectContentType($bytes, $browserAssetFile->mimeType);
            // the renderer's names (logo.png, stylesheet-01-main.css, …) are kept: design-tokens.json refers to them
            $browserFileToStore->fileName = $browserFileSinksService->sanitizeFileName($browserAssetFile->name, ($browserFileToStore->kind ?? 'asset') . '-' . ($storedCount + 1));
            $browserFileToStore->targetFolder = $browserFileSinksService->buildWebFolder($browserSession->currentUrl);
            $browserFileToStore->setBytes($bytes);
            $browserStoredFile = $browserFileSinksService->storeFile($browserFileToStore, $fileSinkContext);
            if (!$browserStoredFile->isStored()) {
                $lines[] = '- ' . $browserFileToStore->fileName . ': not saved (' . $browserStoredFile->refusalReason . ')';
                $unsavedCount++;
                $toolCallOutcome->addIssue($browserFileToStore->kind, $browserFileToStore->fileName, BrowserDownloadOutcomesService::mapReasonCode($browserStoredFile->refusalReason, $browserStoredFile->getState() === BrowserStoredFile::STATE_QUARANTINED));
                continue;
            }
            $storedCount++;
            $storedPath = (string)$browserStoredFile->path;
            $storedSize = $browserStoredFile->sizeBytes ?? strlen($bytes);
            $storedContentType = $browserStoredFile->contentType ?? $browserFileToStore->contentType;
            $driveNodeId = BrowserDownloadConversationFilesService::parseDriveNodeId($browserStoredFile->reference);
            $toolCallOutcome->addFileReference(ToolCallOutcomeFileReference::of($storedPath, $browserFileToStore->kind, $storedSize, $storedContentType, $driveNodeId));
            $agentConversationDownloadedFile = AgentConversationDownloadedFile::of($storedPath, $browserFileToStore->kind, $storedSize, $storedContentType, $browserStoredFile->sha256, $browserAssetFile->sourceUrl);
            $agentConversationDownloadedFile->driveNodeId = $driveNodeId;
            $agentConversationDownloadedFiles->add($agentConversationDownloadedFile);
            $lines[] = '- ' . ($browserStoredFile->reference !== null ? $browserStoredFile->reference . ' (' . $browserStoredFile->path . ')' : $browserStoredFile->path) . ' · ' . ($browserStoredFile->contentType ?? $browserFileToStore->contentType) . ' · '
                . number_format(($browserStoredFile->sizeBytes ?? strlen($bytes)) / 1024, 1) . ' KB · untrusted · from ' . $browserAssetFile->sourceUrl;
            $browserSessionsService->recordEvent($browserSession, BrowserSessionEvent::EVENT_ASSET_STORED, __FUNCTION__, $browserAssetFile->sourceUrl, (string)$browserStoredFile->path);
        }
        // what the renderer left out, each with its reason; an unsure logo with its candidates
        $hasUnsureLogo = false;
        foreach ($browserSessionAnswer->skippedFiles?->getElements() ?? [] as $browserCaptureSkippedFile) {
            $unsavedCount++;
            if ($browserCaptureSkippedFile->isUnsureLogo()) {
                $hasUnsureLogo = true;
                $toolCallOutcome->addIssue('logo', null, BrowserDownloadOutcomesService::REASON_NOT_FOUND, ToolCallOutcomeIssue::SEVERITY_INFO);
                $lines[] = '- logo: not saved (UNSURE: no candidate is clearly ahead). Candidates:';
                foreach ($browserCaptureSkippedFile->logoCandidates?->describeLines() ?? [] as $candidateLine) {
                    $lines[] = '  ' . $candidateLine;
                }
                continue;
            }
            $lines[] = '- ' . ($browserCaptureSkippedFile->name ?? $browserCaptureSkippedFile->role ?? 'a file')
                . ($browserCaptureSkippedFile->sourceUrl !== null ? ' from ' . $browserCaptureSkippedFile->sourceUrl : '')
                . ': not fetched (' . ($browserCaptureSkippedFile->reason ?? 'no reason given') . ')';
            $toolCallOutcome->addIssue(
                $browserCaptureSkippedFile->role,
                $browserCaptureSkippedFile->sourceUrl !== null ? ToolCallOutcomeText::shortenAddress($browserCaptureSkippedFile->sourceUrl) : $browserCaptureSkippedFile->name,
                BrowserDownloadOutcomesService::mapReasonCode($browserCaptureSkippedFile->reason, false)
            );
        }
        $toolCallOutcome->addCount('files', $storedCount);
        $toolCallOutcome->setStatus(BrowserDownloadOutcomesService::findStatusOfCounts($storedCount, $unsavedCount));
        if (in_array('logo', $kinds, true) && $browserSession->currentUrl !== null) {
            $toolCallOutcome->setAttemptKey(ToolCallOutcome::buildAttemptKey('logo', $browserSession->currentUrl));
        }
        $callProvenance->reportOutcome($toolCallOutcome);
        if ($agentConversationDownloadedFiles->count() > 0) {
            /** @var BrowserDownloadConversationFilesService $browserDownloadConversationFilesService */
            $browserDownloadConversationFilesService = DDDService::instance()->getService(BrowserDownloadConversationFilesService::class);
            $browserDownloadConversationFilesService->recordStoredFilesOfCall($callProvenance, $agentConversationDownloadedFiles, __FUNCTION__, $browserSession->currentUrl);
        }
        if ($lines === []) {
            return BrowserGuidedMcpResponseDto::withText('The page offers no files of the kinds ' . implode(', ', $kinds) . '.');
        }
        $notes = in_array('fonts', $kinds, true) ? ["\nFonts are licensed for their website: name them and use a free font in your own documents."] : [];
        if ($browserSessionAnswer->analysisNote !== null && $browserSessionAnswer->analysisNote !== '') {
            $notes[] = "\n" . $browserAgentAnswersService->wrapPageText($browserSessionAnswer->analysisNote);
        }
        $browserGuidedMcpResponseDto = BrowserGuidedMcpResponseDto::withText('Saved ' . $storedCount . ' file(s) of ' . ($browserSession->currentUrl ?? 'the page') . ":\n" . implode("\n", $lines) . implode('', $notes));
        if ($hasUnsureLogo) {
            $browserGuidedMcpResponseDto->addGuidanceLine(BrowserDownloadAnswersService::LOGO_UNSURE_GUIDANCE);
        }
        if (in_array('logo', $kinds, true)) {
            $browserGuidedMcpResponseDto->addGuidanceLine(BrowserDownloadAnswersService::LOOK_BEFORE_NAMING_GUIDANCE);
        }
        return $browserGuidedMcpResponseDto;
    }
}
