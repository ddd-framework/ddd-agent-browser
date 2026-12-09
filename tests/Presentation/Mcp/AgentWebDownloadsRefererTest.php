<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Presentation\Mcp;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessages;
use DDD\Domain\AI\Entities\Conversations\Messages\ToolCall;
use DDD\Presentation\Mcp\Client\Browser\AgentWebDownloadsMCPPackage;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebFileSaveRequestDto;
use DDD\Tests\Browser\Fakes\Downloads\InteractiveBrowserAgentSessionsService;
use DDD\Tests\Browser\Fakes\Downloads\ScriptedFetch;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadAnswersService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Hotlink protection: saveWebFile fetches an address the browser session's page showed or linked with that page as
 * Referer (without fragment; the renderer sends the origin only to another host, as Chrome does), never cookies. An
 * address no session result showed, on another host, is fetched without a Referer.
 */
class AgentWebDownloadsRefererTest extends TestCase
{
    protected const string SESSION_PAGE_URL = 'https://www.example.org/vorlagen/?jahr=2027#google_vignette';

    protected const string REFERER_PAGE_URL = 'https://www.example.org/vorlagen/?jahr=2027';

    protected const string CDN_FILE_URL = 'https://www.example.com/files/preisliste-2027.pdf';

    protected InteractiveBrowserAgentSessionsService $browserAgentSessionsService;

    protected WiredBrowserDownloadsService $wiredBrowserDownloadsService;

    protected function setUp(): void
    {
        $this->browserAgentSessionsService = new InteractiveBrowserAgentSessionsService();
        $this->wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $browserSession = BrowserSession::newInstance();
        $browserSession->currentUrl = static::SESSION_PAGE_URL;
        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession = $browserSession;
    }

    public function testAFileTheSessionPageShowedIsFetchedWithThatPageAsReferer(): void
    {
        $callProvenance = $this->buildProvenance([
            'browserSnapshot' => '- link "Preisliste 2027" [ref=e31] → ' . static::CDN_FILE_URL,
        ]);

        $this->saveFile(static::CDN_FILE_URL, $callProvenance);

        self::assertSame([static::CDN_FILE_URL . '@0' => static::REFERER_PAGE_URL], $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedReferers, 'the session page, without its fragment');
    }

    public function testAFileOfThePageHostIsFetchedWithThePageAsReferer(): void
    {
        $fileUrl = 'https://www.example.org/wp-content/uploads/muster.pdf';
        $callProvenance = $this->buildProvenance(['webSearch' => 'Result: ' . $fileUrl]);

        $this->saveFile($fileUrl, $callProvenance);

        self::assertSame([$fileUrl . '@0' => static::REFERER_PAGE_URL], $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedReferers);
    }

    public function testAFileOfAnotherHostThatNoSessionResultShowedGetsNoReferer(): void
    {
        $callProvenance = $this->buildProvenance(['webSearch' => 'Result: ' . static::CDN_FILE_URL]);

        $this->saveFile(static::CDN_FILE_URL, $callProvenance);

        self::assertSame([static::CDN_FILE_URL . '@0'], $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedFetches);
        self::assertSame([], $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedReferers, 'another site learns nothing of the session');
    }

    public function testWithoutAnOpenSessionNoRefererIsSent(): void
    {
        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession = null;
        $callProvenance = $this->buildProvenance(['browserSnapshot' => '- link "Preisliste 2027" [ref=e31] → ' . static::CDN_FILE_URL]);

        $this->saveFile(static::CDN_FILE_URL, $callProvenance);

        self::assertSame([], $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedReferers);
    }

    public function testTheRefererPageOfAFileIsOnlyThatOfTheAddressesTheSessionShowed(): void
    {
        $browserDownloadParameters = new BrowserDownloadParameters();
        $browserDownloadParameters->refererPageUrl = static::REFERER_PAGE_URL;
        $browserDownloadParameters->refererSourceUrls = [static::CDN_FILE_URL];

        self::assertSame(static::REFERER_PAGE_URL, $browserDownloadParameters->findRefererPageUrlOfSourceUrl(static::CDN_FILE_URL));
        self::assertNull($browserDownloadParameters->findRefererPageUrlOfSourceUrl('https://other.example/files/a.pdf'));
        self::assertNull($browserDownloadParameters->findRefererPageUrlOfSourceUrl(null));
        self::assertNull((new BrowserDownloadParameters())->findRefererPageUrlOfSourceUrl(static::CDN_FILE_URL), 'a job stored before 0.10.3 sends none');
    }

    protected function saveFile(string $fileUrl, AgentToolCallProvenance $callProvenance): void
    {
        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch($fileUrl, ScriptedFetch::whole('%PDF-1.4 price list', 'application/pdf'));
        $requestDto = new WebFileSaveRequestDto();
        $requestDto->urls = [$fileUrl];
        (new AgentWebDownloadsMCPPackage())->saveWebFile(
            $requestDto,
            $this->browserAgentSessionsService,
            $this->wiredBrowserDownloadsService,
            new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService),
            $callProvenance
        );
    }

    /** @param string[] $toolResultsByToolName earlier tool results of the conversation, by the name of their tool */
    protected function buildProvenance(array $toolResultsByToolName): AgentToolCallProvenance
    {
        /** @var AIConversationMessage $ownerMessage */
        $ownerMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
        $ownerMessage->role = AIConversationMessage::ROLE_USER;
        $ownerMessage->authorType = AIConversationMessage::AUTHOR_USER;
        $ownerMessage->messageType = AIConversationMessage::MESSAGE_TEXT;
        $ownerMessage->message = 'Lade die Preisliste von example.org herunter';
        $ownerMessage->indexInConversation = 1;
        $conversationMessages = new AIConversationMessages();
        $conversationMessages->add($ownerMessage);
        $resultIndex = 0;
        foreach ($toolResultsByToolName as $toolName => $toolResult) {
            /** @var AIConversationMessage $toolCallMessage */
            $toolCallMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
            $toolCallMessage->role = AIConversationMessage::ROLE_ASSISTANT;
            $toolCallMessage->messageType = AIConversationMessage::MESSAGE_TOOL_CALL;
            $toolCallMessage->indexInConversation = 2 + $resultIndex++;
            /** @var ToolCall $toolCall */
            $toolCall = (new ReflectionClass(ToolCall::class))->newInstanceWithoutConstructor();
            $toolCall->name = (string)$toolName;
            $toolCall->result = $toolResult;
            $toolCallMessage->toolCall = $toolCall;
            $conversationMessages->add($toolCallMessage);
        }
        return new AgentToolCallProvenance(sourceUserMessage: $ownerMessage, conversationId: 7, conversationMessages: $conversationMessages);
    }
}
