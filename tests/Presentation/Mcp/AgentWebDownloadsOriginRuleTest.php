<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Presentation\Mcp;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessages;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Presentation\Mcp\Client\Browser\AgentWebDownloadsMCPPackage;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebFileSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebPageSaveRequestDto;
use DDD\Presentation\Mcp\Client\Browser\Dtos\WebSiteSaveRequestDto;
use DDD\Tests\Browser\Fakes\Downloads\InteractiveBrowserAgentSessionsService;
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

    protected function buildProvenance(): AgentToolCallProvenance
    {
        /** @var AIConversationMessage $ownerMessage */
        $ownerMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
        $ownerMessage->role = AIConversationMessage::ROLE_USER;
        $ownerMessage->authorType = AIConversationMessage::AUTHOR_USER;
        $ownerMessage->messageType = AIConversationMessage::MESSAGE_TEXT;
        $ownerMessage->message = static::OPERATOR_TEXT;
        $ownerMessage->indexInConversation = 1;
        $conversationMessages = new AIConversationMessages();
        $conversationMessages->add($ownerMessage);
        return new AgentToolCallProvenance(sourceUserMessage: $ownerMessage, conversationId: 7, conversationMessages: $conversationMessages);
    }
}
