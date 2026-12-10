<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Evals;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPagePictures;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\MCPPackages\MCPPackage;
use DDD\Domain\AI\Entities\MCPPackages\MCPTool;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolEffect;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolExecutionTimeout;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolReturnsUntrustedContent;
use DDD\Domain\AI\Entities\MCPPackages\MCPToolSummary;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\Browser\AgentWebPicturesMCPPackage;
use DDD\Presentation\Mcp\Client\Browser\Evals\Dtos\EvalPicturePageDriftRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Evals\Dtos\EvalPicturePageDriftResponseDto;

/**
 * Tools of the evaluation harness only: bound to NO skill, so no agent and no operator is offered them; ddd-agents'
 * harness reaches them through {@see \DDD\Domain\AI\Services\Browser\Agents\Evals\BrowserEvalHarnessPackagesProviderService}.
 * Each tool refuses a call that is no harness call.
 *
 * `checkEvalPicturePageDrift` is the drift check of an evaluation case over a live page (`drift` of the case): it lists
 * the page's pictures in a session of its own (as `browserListPictures` reads them) and compares the number of places
 * and a content hash with what the case's gold was measured on. Generic: any host's cases over any public page.
 */
class BrowserEvalHarnessMCPPackage extends MCPPackage
{
    public static ?string $name = 'agent.web.evalHarness';

    public static ?string $description = 'Evaluation harness only: checks whether a live page still is what an evaluation case\'s gold was measured on.';

    /** @var int Hex characters of the content hash */
    public const int CONTENT_HASH_LENGTH = 16;

    /** @var string Why a call from outside the evaluation harness is refused */
    public const string HARNESS_ONLY_TEXT = 'checkEvalPicturePageDrift belongs to the evaluation harness: it is not called by an agent.';

    /**
     * Whether the page of an evaluation case still is what its gold was measured on: lists its pictures in a fresh
     * session (kinds and minSize as browserListPictures), compares the number of places and the content hash (sorted
     * file names) with `pictureCount` and `contentHash`. Answers `{drifted, detail, pictureCount, contentHash}`.
     *
     * @example {"url": "https://example.com/team/", "pictureCount": 17, "contentHash": "790d424601986727"}
     */
    #[MCPTool]
    #[MCPToolEffect(MCPToolEffect::READ)]
    #[MCPToolReturnsUntrustedContent('file names of a third-party web page (as a hash)')]
    #[MCPToolExecutionTimeout(140, 'one navigation (≤ 45 s) and one picture list (≤ 60 s) in the renderer; PHP waits up to 65 s per call')]
    #[MCPToolSummary('Evaluation harness: whether a live page still has the pictures an evaluation case\'s gold was measured on.')]
    public function checkEvalPicturePageDrift(
        EvalPicturePageDriftRequestDto $requestDto,
        BrowserRendererService $browserRendererService,
        BrowserAgentAnswersService $browserAgentAnswersService,
        AgentToolCallProvenance $callProvenance
    ): EvalPicturePageDriftResponseDto {
        if (!$callProvenance->isEvalHarnessCall) {
            throw new BadRequestException(static::HARNESS_ONLY_TEXT);
        }
        $url = trim((string)$requestDto->url);
        if (preg_match('~^https?://~i', $url) !== 1) {
            throw new BadRequestException('`url` needs a full http(s) address.');
        }
        if ($requestDto->pictureCount === null || $requestDto->pictureCount < 0 || $requestDto->contentHash === null || trim($requestDto->contentHash) === '') {
            throw new BadRequestException('`pictureCount` and `contentHash` are the gold\'s measurement: both are needed.');
        }
        $kinds = AgentWebPicturesMCPPackage::readKinds($requestDto->kinds);
        $minSize = $requestDto->minSize ?? AgentWebPicturesMCPPackage::DEFAULT_MIN_SIZE;
        if (!$browserRendererService->hasSessionFeature(BrowserRendererContract::FEATURE_PICTURE_CONTEXT)) {
            throw new BadRequestException(AgentWebPicturesMCPPackage::RENDERER_TOO_OLD_TEXT);
        }
        $browserPagePictures = $this->readPicturesOfPage($url, $kinds, $minSize, $browserRendererService, $browserAgentAnswersService);
        return static::buildVerdict($browserPagePictures, $requestDto->pictureCount, strtolower(trim($requestDto->contentHash)));
    }

    /**
     * The verdict: drifted when the number of places or the content hash differs from the gold's.
     */
    public static function buildVerdict(BrowserPagePictures $browserPagePictures, int $expectedPictureCount, string $expectedContentHash): EvalPicturePageDriftResponseDto
    {
        $evalPicturePageDriftResponseDto = new EvalPicturePageDriftResponseDto();
        $evalPicturePageDriftResponseDto->pictureCount = $browserPagePictures->count();
        $evalPicturePageDriftResponseDto->contentHash = static::buildContentHash($browserPagePictures);
        $differences = [];
        if ($evalPicturePageDriftResponseDto->pictureCount !== $expectedPictureCount) {
            $differences[] = $expectedPictureCount . ' pictures expected, ' . $evalPicturePageDriftResponseDto->pictureCount . ' found';
        }
        if ($evalPicturePageDriftResponseDto->contentHash !== $expectedContentHash) {
            $differences[] = 'content hash ' . $evalPicturePageDriftResponseDto->contentHash . ' instead of ' . $expectedContentHash;
        }
        $evalPicturePageDriftResponseDto->drifted = $differences !== [];
        $evalPicturePageDriftResponseDto->detail = $differences !== []
            ? implode('; ', $differences)
            : $evalPicturePageDriftResponseDto->pictureCount . ' pictures, content hash as measured';
        return $evalPicturePageDriftResponseDto;
    }

    /**
     * The content hash of a picture list: the first {@see CONTENT_HASH_LENGTH} hex characters of the sha256 of the
     * sorted distinct file names (the last path segment of each address, the query left out; an inline picture counts
     * as an empty name), joined by newlines. File names, not texts: a counter or a date on the page must not drift a
     * case, a swapped photo must.
     */
    public static function buildContentHash(BrowserPagePictures $browserPagePictures): string
    {
        $fileNames = [];
        foreach ($browserPagePictures->getElements() as $browserPageAsset) {
            $address = explode('?', (string)$browserPageAsset->url, 2)[0];
            $lastSlash = strrpos($address, '/');
            $fileNames[$lastSlash === false ? $address : substr($address, $lastSlash + 1)] = true;
        }
        $fileNames = array_keys($fileNames);
        sort($fileNames, SORT_STRING);
        return substr(hash('sha256', implode("\n", array_map('strval', $fileNames))), 0, static::CONTENT_HASH_LENGTH);
    }

    /**
     * The picture list of the page in a session of its own, closed after the read.
     *
     * @param string[] $kinds
     */
    protected function readPicturesOfPage(string $url, array $kinds, int $minSize, BrowserRendererService $browserRendererService, BrowserAgentAnswersService $browserAgentAnswersService): BrowserPagePictures
    {
        $navigateRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_NAVIGATE);
        $navigateRequest->url = $url;
        $navigateAnswer = $browserRendererService->runSessionAction($navigateRequest);
        $sessionKey = $navigateAnswer->sessionKey;
        try {
            $refusalText = $browserAgentAnswersService->buildRefusalText($navigateAnswer);
            if ($refusalText !== null) {
                throw new BadRequestException('The page could not be opened: ' . $refusalText);
            }
            $picturesRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_PICTURES, $sessionKey);
            $picturesRequest->tab = $navigateAnswer->tab;
            $picturesRequest->kinds = $kinds;
            $picturesRequest->minSize = $minSize;
            $picturesAnswer = $browserRendererService->runSessionAction($picturesRequest);
            $refusalText = $browserAgentAnswersService->buildRefusalText($picturesAnswer);
            if ($refusalText !== null) {
                throw new BadRequestException('The pictures could not be listed: ' . $refusalText);
            }
            return $picturesAnswer->pagePictures ?? new BrowserPagePictures();
        } finally {
            if ($sessionKey !== null && $sessionKey !== '') {
                $browserRendererService->runSessionAction(BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_CLOSE, $sessionKey));
            }
        }
    }
}
