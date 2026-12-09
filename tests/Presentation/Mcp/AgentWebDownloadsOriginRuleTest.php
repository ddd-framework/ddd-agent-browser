<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Presentation\Mcp;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessages;
use DDD\Domain\AI\Entities\Conversations\Messages\ToolCall;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Presentation\Mcp\Client\Browser\AgentWebDownloadsMCPPackage;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebFileSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebPageSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebSiteSaveRequestDto;
use DDD\Presentation\Mcp\Dtos\MCPToolResponse;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Tests\Browser\Fakes\Downloads\InteractiveBrowserAgentSessionsService;
use DDD\Tests\Browser\Fakes\Downloads\ScriptedFetch;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadAnswersService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The origin rule at the tools: an address that is neither the operator's nor shown by a result asks the operator first.
 * Until the yes nothing runs: no job, no capture, no fetch. getWebDownload takes no address and has no origin rule.
 */
class AgentWebDownloadsOriginRuleTest extends TestCase
{
    protected const string OPERATOR_TEXT = 'Save the sponsor list of https://www.example.com/sponsors';

    /** A public address the operator never gave (an IP literal: the public-address check needs no DNS lookup) */
    protected const string UNKNOWN_URL = 'https://1.1.1.1/leak?d=secret';

    protected InteractiveBrowserAgentSessionsService $browserAgentSessionsService;

    protected WiredBrowserDownloadsService $wiredBrowserDownloadsService;

    protected function setUp(): void
    {
        $this->browserAgentSessionsService = new InteractiveBrowserAgentSessionsService();
        $this->wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
    }

    public function testSaveWebPageRefusesAnUnknownAddressBeforeAnyFetch(): void
    {
        $requestDto = new WebPageSaveRequestDto();
        $requestDto->url = static::UNKNOWN_URL;
        $this->assertRefusedWithoutFetch('saveWebPage', $requestDto);
    }

    public function testSaveWebSiteRefusesAnUnknownAddressBeforeAnyFetch(): void
    {
        $requestDto = new WebSiteSaveRequestDto();
        $requestDto->url = static::UNKNOWN_URL;
        $this->assertRefusedWithoutFetch('saveWebSite', $requestDto);
    }

    public function testSaveWebFileRefusesAnUnknownAddressBeforeAnyFetch(): void
    {
        $requestDto = new WebFileSaveRequestDto();
        $requestDto->urls = [static::UNKNOWN_URL];
        $this->assertRefusedWithoutFetch('saveWebFile', $requestDto);
    }

    /**
     * The live case at the tool's origin rule: the operator names the host, the session's snapshot showed the sample
     * PDF in full, the click ended on an ad interstitial (`#google_vignette`), and saveWebFile asks for the file in
     * another spelling (no `www.`): known, no operator question.
     */
    public function testAFileTheSessionPageLinkedIsKnownAfterAnAdInterstitial(): void
    {
        $browserSession = BrowserSession::newInstance();
        $browserSession->currentUrl = 'https://www.example.com/vorlagen/#google_vignette';
        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession = $browserSession;
        $callProvenance = $this->buildProvenance(
            'Open example.com/vorlagen and download the first sample PDF via the button',
            [
                '- link "Muster-PDF herunterladen" [ref=e31] → https://www.example.com/wp-content/uploads/2024/05/muster.pdf',
                "Clicked e31 · navigated to https://www.example.com/vorlagen/#google_vignette\nNo download started with this click.",
            ]
        );

        $ownerConsentReservation = $this->browserAgentSessionsService->requireKnownOriginOfUrl($callProvenance, 'https://example.com/wp-content/uploads/2024/05/muster.pdf', 'saveWebFile');

        self::assertNull($ownerConsentReservation, 'no consent needed');
        self::assertSame([], $this->browserAgentSessionsService->recordingOwnerConsentsService->askedTargetKeys, 'the operator is not asked');
    }

    /**
     * The live case on 0.10.1: the operator names the host, browserClick answered "navigated to <the PDF on that host>",
     * and saveWebFile on exactly that address still asked the operator. The executor stores a result as the JSON of its
     * MCP response: the address is JSON-escaped there and followed by `\n`, so it never matched as shown. Read back as
     * the model saw it, the address is known: no question.
     */
    public function testTheAddressAClickNavigatedToIsKnownForSaveWebFile(): void
    {
        $pdfUrl = 'https://www.example.org/wp-content/uploads/2026/12/preisliste-2027.pdf';
        $browserSession = BrowserSession::newInstance();
        $browserSession->currentUrl = $pdfUrl;
        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession = $browserSession;
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->fillFromRendererData((object)['reason' => 'OK', 'url' => $pdfUrl, 'title' => 'Preisliste – Download redirect…', 'navigated' => true, 'changed' => '- iframe [ref=f2e1]', 'downloads' => []]);
        $clickAnswerText = (new BrowserAgentAnswersService())->buildActText($browserSessionAnswer, 'Clicked e70');
        self::assertStringContainsString('Clicked e70 · navigated to ' . $pdfUrl . "\n", $clickAnswerText);
        $callProvenance = $this->buildProvenance('Lade die Preisliste von example.org herunter', [static::storeAsTheExecutorDoes($clickAnswerText)]);

        $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->addFetch($pdfUrl, ScriptedFetch::whole('%PDF-1.4 price list', 'application/pdf'));
        $requestDto = new WebFileSaveRequestDto();
        $requestDto->urls = [$pdfUrl];
        try {
            (new AgentWebDownloadsMCPPackage())->saveWebFile(
                $requestDto,
                $this->browserAgentSessionsService,
                $this->wiredBrowserDownloadsService,
                new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService),
                $callProvenance
            );
        } catch (OwnerConsentMissingException $ownerConsentMissingException) {
            self::fail('saveWebFile asked the operator: ' . $ownerConsentMissingException->getMessage());
        }
        self::assertSame([], $this->browserAgentSessionsService->recordingOwnerConsentsService->askedTargetKeys, 'the operator is not asked');
        self::assertSame([$pdfUrl . '@0'], $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedFetches, 'the file was fetched');
    }

    /** A frame address a click answer named (the waiting page's iframe) counts as shown in full, from the stored result */
    public function testAFrameAddressOfAClickAnswerIsKnown(): void
    {
        $frameUrl = 'https://downloads.example.net/redirect/?file=42';
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->fillFromRendererData((object)['reason' => 'OK', 'url' => 'https://www.example.org/vorlagen', 'navigated' => false, 'frameUrls' => [$frameUrl]]);
        $clickAnswerText = (new BrowserAgentAnswersService())->buildActText($browserSessionAnswer, 'Clicked e70');
        $callProvenance = $this->buildProvenance('Lade die Preisliste von example.org herunter', [static::storeAsTheExecutorDoes($clickAnswerText)]);

        self::assertNull($this->browserAgentSessionsService->requireKnownOriginOfUrl($callProvenance, $frameUrl, 'saveWebFile'));
        self::assertSame([], $this->browserAgentSessionsService->recordingOwnerConsentsService->askedTargetKeys);
    }

    /**
     * The 0.10.1 protections hold for stored results as well: a path shown on the session page counts only for the host
     * the operator named, the same port, and never for an address a browser reads with another host.
     */
    public function testAStoredResultMakesNoAddressOfAnotherHostOrPortKnown(): void
    {
        $browserSession = BrowserSession::newInstance();
        $browserSession->currentUrl = 'https://www.example.org/vorlagen/';
        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession = $browserSession;
        $callProvenance = $this->buildProvenance('Lade die Preisliste von example.org herunter', [
            static::storeAsTheExecutorDoes("- link \"Preisliste\" [ref=e31] → /files/preise.pdf\nClicked e31 · still on https://www.example.org/vorlagen/"),
        ]);

        self::assertNull($this->browserAgentSessionsService->requireKnownOriginOfUrl($callProvenance, 'https://example.org/files/preise.pdf', 'saveWebFile'), 'the path on the named host');
        foreach (['https://other.example/files/preise.pdf', 'https://www.example.org:8443/files/preise.pdf', 'https://evil.example\\@www.example.org/files/preise.pdf'] as $foreignUrl) {
            try {
                $this->browserAgentSessionsService->requireKnownOriginOfUrl($callProvenance, $foreignUrl, 'saveWebFile');
                self::fail($foreignUrl . ' must ask the operator');
            } catch (OwnerConsentMissingException) {
            }
        }
    }

    /**
     * Decoding a stored result reads JSON escapes (`\u0040`, `\u005c`, `\\/`) as the model saw them; an address that a
     * browser reads with another host (user info, a backslash) still shows no path of the named host, and an escaped
     * address of another host makes no address of the named host known.
     */
    public function testEscapesInAStoredResultMakeNoAddressOfTheNamedHostKnown(): void
    {
        $browserSession = BrowserSession::newInstance();
        $browserSession->currentUrl = 'https://www.example.org/vorlagen/';
        $this->browserAgentSessionsService->inMemoryBrowserSessionsService->openSession = $browserSession;
        $storedResult = '{"content":[{"type":"text","text":"File: https:\\/\\/evil.example\\u0040www.example.org\\/files\\/a.pdf\\nFile: https:\\/\\/evil.example\\u005c\\u0040www.example.org\\/files\\/b.pdf\\nFile: https:\\/\\/www.example.org.evil.example\\/files\\/c.pdf"}]}';
        self::assertStringContainsString('evil.example@www.example.org/files/a.pdf', implode("\n", BrowserAgentSessionsService::readShownTextsOfToolResult($storedResult)), 'the escapes are read');
        $callProvenance = $this->buildProvenance('Lade die Preisliste von example.org herunter', [$storedResult]);

        foreach (['https://www.example.org/files/a.pdf', 'https://www.example.org/files/b.pdf', 'https://www.example.org/files/c.pdf'] as $namedHostUrl) {
            try {
                $this->browserAgentSessionsService->requireKnownOriginOfUrl($callProvenance, $namedHostUrl, 'saveWebFile');
                self::fail($namedHostUrl . ' must ask the operator');
            } catch (OwnerConsentMissingException) {
            }
        }
    }

    /** A tool result as the executor stores it: the JSON of its MCP response (addresses JSON-escaped, `\n` between lines) */
    protected static function storeAsTheExecutorDoes(string $resultText): string
    {
        $storedResult = json_encode((new MCPToolResponse($resultText))->jsonSerialize(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('https:\\/\\/', $storedResult, 'the stored form escapes the slashes');
        return $storedResult;
    }

    protected function assertRefusedWithoutFetch(string $toolName, WebPageSaveRequestDto|WebSiteSaveRequestDto|WebFileSaveRequestDto $requestDto): void
    {
        $agentWebDownloadsMCPPackage = new AgentWebDownloadsMCPPackage();
        try {
            $agentWebDownloadsMCPPackage->$toolName(
                $requestDto,
                $this->browserAgentSessionsService,
                $this->wiredBrowserDownloadsService,
                new WiredBrowserDownloadAnswersService($this->wiredBrowserDownloadsService),
                $this->buildProvenance()
            );
            self::fail($toolName . ' must ask the operator before it loads an unknown address');
        } catch (OwnerConsentMissingException) {
        }
        self::assertSame([$toolName . '|' . static::UNKNOWN_URL], $this->browserAgentSessionsService->recordingOwnerConsentsService->askedTargetKeys, 'the question names the tool and the address');
        self::assertSame([], $this->wiredBrowserDownloadsService->rows->downloads, 'no job was created');
        self::assertSame([], $this->wiredBrowserDownloadsService->scriptedDownloadRendererService->receivedFetches, 'nothing was fetched');
        self::assertSame([], $this->browserAgentSessionsService->scriptedBrowserRendererService->receivedRequests, 'no page was opened');
    }

    /** @param string[] $toolResults results of earlier tool calls of the conversation */
    protected function buildProvenance(string $operatorText = self::OPERATOR_TEXT, array $toolResults = []): AgentToolCallProvenance
    {
        /** @var AIConversationMessage $ownerMessage */
        $ownerMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
        $ownerMessage->role = AIConversationMessage::ROLE_USER;
        $ownerMessage->authorType = AIConversationMessage::AUTHOR_USER;
        $ownerMessage->messageType = AIConversationMessage::MESSAGE_TEXT;
        $ownerMessage->message = $operatorText;
        $ownerMessage->indexInConversation = 1;
        $conversationMessages = new AIConversationMessages();
        $conversationMessages->add($ownerMessage);
        foreach ($toolResults as $resultIndex => $toolResult) {
            /** @var AIConversationMessage $toolCallMessage */
            $toolCallMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
            $toolCallMessage->role = AIConversationMessage::ROLE_ASSISTANT;
            $toolCallMessage->messageType = AIConversationMessage::MESSAGE_TOOL_CALL;
            $toolCallMessage->indexInConversation = 2 + $resultIndex;
            /** @var ToolCall $toolCall */
            $toolCall = (new ReflectionClass(ToolCall::class))->newInstanceWithoutConstructor();
            $toolCall->result = $toolResult;
            $toolCallMessage->toolCall = $toolCall;
            $conversationMessages->add($toolCallMessage);
        }
        return new AgentToolCallProvenance(sourceUserMessage: $ownerMessage, conversationId: 7, conversationMessages: $conversationMessages);
    }
}
