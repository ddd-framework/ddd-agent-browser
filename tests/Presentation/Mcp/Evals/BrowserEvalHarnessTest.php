<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Presentation\Mcp\Evals;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPageAsset;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserPagePictures;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\Evals\BrowserEvalHarnessPackagesProviderService;
use DDD\Domain\AI\Services\Eval\AgentEvalHarnessPackagesProvider;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\Browser\Evals\BrowserEvalHarnessMCPPackage;
use DDD\Presentation\Mcp\Client\Browser\Evals\Dtos\EvalPicturePageDriftRequestDto;
use DDD\Tests\Browser\Fakes\Downloads\ScriptedDownloadRendererService;
use PHPUnit\Framework\TestCase;

/**
 * The harness-only drift check over a live page (`checkEvalPicturePageDrift`): the content hash, the verdict in the
 * shape of ddd-agents' `drift` check, the calls on the renderer (open, pictures, close), the refusals.
 */
class BrowserEvalHarnessTest extends TestCase
{
    public function testTheContentHashIsOverTheSortedDistinctFileNames(): void
    {
        // the same value a fixture's measurement script computes (sha256 of the sorted distinct last path segments)
        self::assertSame('325b879add64c81b', BrowserEvalHarnessMCPPackage::buildContentHash($this->buildPictures([
            'https://x.test/up/team.jpg?w=960', 'https://x.test/up/a.jpg', 'https://x.test/up/a.jpg', 'https://cdn.test/b.png#f', '',
        ])));
        self::assertSame(
            BrowserEvalHarnessMCPPackage::buildContentHash($this->buildPictures(['https://x.test/a.jpg?v=1', 'https://x.test/b.jpg'])),
            BrowserEvalHarnessMCPPackage::buildContentHash($this->buildPictures(['https://y.test/b.jpg', 'https://y.test/a.jpg?v=2'])),
            'order, host and query do not count'
        );
    }

    public function testTheVerdictNamesWhatDiffers(): void
    {
        $pictures = $this->buildPictures(['https://x.test/a.jpg', 'https://x.test/b.jpg']);
        $hash = BrowserEvalHarnessMCPPackage::buildContentHash($pictures);

        $holds = BrowserEvalHarnessMCPPackage::buildVerdict($pictures, 2, $hash);
        self::assertFalse($holds->drifted);
        self::assertSame('2 pictures, content hash as measured', $holds->detail);

        $drifted = BrowserEvalHarnessMCPPackage::buildVerdict($pictures, 3, 'ffffffffffffffff');
        self::assertTrue($drifted->drifted);
        self::assertSame('3 pictures expected, 2 found; content hash ' . $hash . ' instead of ffffffffffffffff', $drifted->detail);
        self::assertStringStartsWith('DRIFTED: ', $drifted->toLlmMarkdown());
    }

    public function testAHarnessCallOpensThePageListsItsPicturesAndClosesTheSession(): void
    {
        $scriptedRenderer = new ScriptedDownloadRendererService();
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_NAVIGATE, (object)['reason' => 'OK', 'sessionKey' => 's1', 'tab' => 't1']);
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_PICTURES, (object)['reason' => 'OK', 'total' => 2, 'pictures' => [
            (object)['id' => 'a1', 'kind' => 'image', 'url' => 'https://x.test/a.jpg'], (object)['id' => 'a1#2', 'kind' => 'image', 'url' => 'https://x.test/a.jpg'],
        ]]);
        $scriptedRenderer->scriptedAnswers[] = $this->answer(BrowserRendererContract::SESSION_ACTION_CLOSE, (object)['reason' => 'CLOSED']);
        $requestDto = new EvalPicturePageDriftRequestDto();
        $requestDto->url = 'https://x.test/team/';
        $requestDto->pictureCount = 2;
        $requestDto->contentHash = substr(hash('sha256', 'a.jpg'), 0, 16);

        $responseDto = (new BrowserEvalHarnessMCPPackage())->checkEvalPicturePageDrift($requestDto, $scriptedRenderer, new BrowserAgentAnswersService(), $this->buildHarnessProvenance());

        self::assertFalse($responseDto->drifted, $responseDto->detail);
        self::assertSame(2, $responseDto->pictureCount, 'places count, not files');
        $actions = [];
        foreach ($scriptedRenderer->receivedRequests as $receivedRequest) {
            $actions[] = $receivedRequest->action;
        }
        self::assertSame([BrowserRendererContract::SESSION_ACTION_NAVIGATE, BrowserRendererContract::SESSION_ACTION_PICTURES, BrowserRendererContract::SESSION_ACTION_CLOSE], $actions);
        self::assertSame(['image', 'background'], $scriptedRenderer->receivedRequests[1]->kinds);
        self::assertSame(48, $scriptedRenderer->receivedRequests[1]->minSize);
        self::assertSame('t1', $scriptedRenderer->receivedRequests[1]->tab);
    }

    public function testACallThatIsNoHarnessCallOrLacksTheGoldOrMeetsAnOldRendererIsRefused(): void
    {
        $scriptedRenderer = new ScriptedDownloadRendererService();
        $requestDto = new EvalPicturePageDriftRequestDto();
        $requestDto->url = 'https://x.test/';
        $requestDto->pictureCount = 1;
        $requestDto->contentHash = 'abc';
        $cases = [
            'no harness call' => [$requestDto, new AgentToolCallProvenance(conversationId: 7), 'evaluation harness'],
            'no gold' => [new EvalPicturePageDriftRequestDto(), $this->buildHarnessProvenance(), 'http(s)'],
        ];
        foreach ($cases as $label => [$caseRequestDto, $provenance, $expectedText]) {
            try {
                (new BrowserEvalHarnessMCPPackage())->checkEvalPicturePageDrift($caseRequestDto, $scriptedRenderer, new BrowserAgentAnswersService(), $provenance);
                self::fail('accepted: ' . $label);
            } catch (BadRequestException $badRequestException) {
                self::assertStringContainsString($expectedText, $badRequestException->getMessage(), $label);
            }
        }
        $scriptedRenderer->features = [BrowserRendererContract::FEATURE_ASSET_LIST];
        try {
            (new BrowserEvalHarnessMCPPackage())->checkEvalPicturePageDrift($requestDto, $scriptedRenderer, new BrowserAgentAnswersService(), $this->buildHarnessProvenance());
            self::fail('an old renderer was asked');
        } catch (BadRequestException $badRequestException) {
            self::assertStringContainsString('too old', $badRequestException->getMessage());
        }
        self::assertSame([], $scriptedRenderer->receivedRequests);
    }

    public function testTheProviderNamesTheHarnessPackageToDddAgents(): void
    {
        if (!interface_exists(AgentEvalHarnessPackagesProvider::class)) {
            self::markTestSkipped('ddd-agents without harness packages providers');
        }
        self::assertInstanceOf(AgentEvalHarnessPackagesProvider::class, new BrowserEvalHarnessPackagesProviderService());
    }

    /** @param string[] $urls */
    protected function buildPictures(array $urls): BrowserPagePictures
    {
        $browserPagePictures = new BrowserPagePictures();
        foreach ($urls as $index => $url) {
            $browserPageAsset = new BrowserPageAsset();
            $browserPageAsset->id = 'a' . ($index + 1);
            $browserPageAsset->url = $url !== '' ? $url : null;
            $browserPagePictures->add($browserPageAsset);
        }
        return $browserPagePictures;
    }

    protected function buildHarnessProvenance(): AgentToolCallProvenance
    {
        $agentSpace = new AgentSpace();
        $agentSpace->id = 17;
        return AgentToolCallProvenance::forEvalHarness($agentSpace);
    }

    protected function answer(string $action, object $data): BrowserSessionAnswer
    {
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->action = $action;
        $browserSessionAnswer->fillFromRendererData($data);
        return $browserSessionAnswer;
    }
}
