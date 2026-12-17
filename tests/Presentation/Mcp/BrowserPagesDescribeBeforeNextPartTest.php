<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Presentation\Mcp;

use DDD\Domain\AI\Entities\Browser\Agents\BrowserPageScreenshotPart;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessages;
use DDD\Domain\AI\Entities\Conversations\Messages\ToolCall;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Mcp\Client\Browser\BrowserPagesMCPPackage;
use DDD\Presentation\Mcp\Client\Browser\Dtos\BrowserPageScreenshotGetRequestDto;
use DDD\Presentation\Mcp\Dtos\MCPToolResponse;
use DDD\Tests\Browser\Fakes\ScriptedPageScreenshotsBrowserAgentPagesService;
use Imagick;
use ImagickPixel;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * `getWebPageAsScreenshot` asked for part 2 right after part 1, with no text about part 1 in between and the default
 * picture budget (two pictures): by default part 2 is rendered with a short reminder; with
 * `AI.Browser.screenshots.requireDescriptionBeforeNextPart` on it is refused as before.
 */
class BrowserPagesDescribeBeforeNextPartTest extends TestCase
{
    protected const string PAGE_URL = 'https://www.example.com/';

    protected const string SETTING_PATH = 'AI.Browser.screenshots.requireDescriptionBeforeNextPart';

    protected ScriptedPageScreenshotsBrowserAgentPagesService $browserAgentPagesService;

    protected function setUp(): void
    {
        if (!class_exists(Imagick::class)) {
            self::markTestSkipped('Imagick is needed to cut a capture');
        }
        $this->browserAgentPagesService = new ScriptedPageScreenshotsBrowserAgentPagesService();
        $imagick = new Imagick();
        $imagick->newImage(1024, 9000, new ImagickPixel('white'));
        $imagick->setImageFormat('PNG');
        $this->browserAgentPagesService->base64PngByViewportHeight[BrowserPageScreenshotPart::DEFAULT_VIEWPORT_HEIGHT_PX] = base64_encode($imagick->getImageBlob());
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
    }

    public function testByDefaultTheNextPartIsRenderedWithAReminderToDescribeTheEarlierPart(): void
    {
        self::assertFalse($this->browserAgentPagesService->isDescriptionRequiredBeforeNextPart());
        $mcpToolResponse = $this->requestPartTwoRightAfterPartOne();

        self::assertFalse($mcpToolResponse->isError);
        $text = $this->findText($mcpToolResponse);
        self::assertStringContainsString('Shown: part 2 of 3', $text);
        self::assertStringContainsString('You did not describe part 1 of ' . static::PAGE_URL . ' yet', $text);
        self::assertStringNotContainsString('is refused', $text, 'nothing is refused while the setting is off');
        self::assertCount(2, $this->findImageContents($mcpToolResponse));
    }

    public function testAPartAfterADescribedPartCarriesNoReminder(): void
    {
        $mcpToolResponse = $this->requestPartTwoRightAfterPartOne(str_repeat('Part 1 shows a white hero with a centred headline. ', 3));

        self::assertStringNotContainsString('You did not describe', $this->findText($mcpToolResponse));
    }

    public function testWithTheSettingOnTheNextPartIsRefusedAsBefore(): void
    {
        Config::overrideSettingForTest(static::SETTING_PATH, true);

        try {
            $this->requestPartTwoRightAfterPartOne();
            self::fail('part 2 is refused while part 1 was not described');
        } catch (BadRequestException $badRequestException) {
            self::assertStringStartsWith('Nothing was rendered: describe part 1 of ' . static::PAGE_URL . ' first.', $badRequestException->getMessage());
        }
        self::assertSame([], $this->browserAgentPagesService->capturedViewports, 'nothing was rendered');
    }

    public function testWithTheSettingOnTheCoverageLineAnnouncesTheRefusal(): void
    {
        Config::overrideSettingForTest(static::SETTING_PATH, true);

        $text = $this->findText($this->requestPartTwoRightAfterPartOne(str_repeat('Part 1 shows a white hero with a centred headline. ', 3)));
        self::assertStringContainsString('(a part opened without that text is refused)', $text);
    }

    protected function requestPartTwoRightAfterPartOne(?string $assistantTextBetween = null): MCPToolResponse
    {
        $rows = [
            $this->buildRow(AIConversationMessage::ROLE_USER, AIConversationMessage::AUTHOR_USER, 'How does the page look?', 0),
            $this->buildScreenshotCallRow('call-1', 1, AIConversationMessage::STATUS_COMPLETED, 1),
        ];
        if ($assistantTextBetween !== null) {
            $rows[] = $this->buildRow(AIConversationMessage::ROLE_ASSISTANT, AIConversationMessage::AUTHOR_ASSISTANT, $assistantTextBetween, 2);
        }
        $rows[] = $this->buildScreenshotCallRow('call-2', 2, AIConversationMessage::STATUS_PENDING, 3);
        $conversationMessages = new AIConversationMessages();
        foreach ($rows as $row) {
            $conversationMessages->add($row);
        }
        $callProvenance = new AgentToolCallProvenance(conversationId: 7, conversationMessages: $conversationMessages);
        /** @var AIConversation $conversation */
        $conversation = (new ReflectionClass(AIConversation::class))->newInstanceWithoutConstructor();
        $callProvenance->conversation = $conversation;
        $callProvenance->toolCallId = 'call-2';

        $requestDto = new BrowserPageScreenshotGetRequestDto();
        $requestDto->url = static::PAGE_URL;
        $requestDto->part = 2;
        return (new BrowserPagesMCPPackage())->getWebPageAsScreenshot($requestDto, $this->browserAgentPagesService, $callProvenance);
    }

    protected function buildRow(string $role, string $authorType, string $text, int $index): AIConversationMessage
    {
        /** @var AIConversationMessage $message */
        $message = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
        $message->role = $role;
        $message->authorType = $authorType;
        $message->messageType = AIConversationMessage::MESSAGE_TEXT;
        $message->message = $text;
        $message->indexInConversation = $index;
        return $message;
    }

    protected function buildScreenshotCallRow(string $toolCallId, int $partNumber, string $status, int $index): AIConversationMessage
    {
        $message = $this->buildRow(AIConversationMessage::ROLE_ASSISTANT, AIConversationMessage::AUTHOR_ASSISTANT, '', $index);
        $message->messageType = AIConversationMessage::MESSAGE_TOOL_CALL;
        /** @var ToolCall $toolCall */
        $toolCall = (new ReflectionClass(ToolCall::class))->newInstanceWithoutConstructor();
        $toolCall->name = 'getWebPageAsScreenshot';
        $toolCall->toolCallId = $toolCallId;
        $toolCall->status = $status;
        $toolCall->arguments = ['url' => static::PAGE_URL, 'part' => $partNumber];
        $message->toolCall = $toolCall;
        return $message;
    }

    protected function findText(MCPToolResponse $mcpToolResponse): string
    {
        $texts = [];
        foreach ($mcpToolResponse->content as $contentItem) {
            $contentItem = (array)$contentItem;
            if (($contentItem['type'] ?? null) === 'text') {
                $texts[] = (string)$contentItem['text'];
            }
        }
        return implode("\n", $texts);
    }

    /** @return array<int, mixed> */
    protected function findImageContents(MCPToolResponse $mcpToolResponse): array
    {
        return array_values(array_filter($mcpToolResponse->content, static fn($contentItem): bool => (((array)$contentItem)['type'] ?? null) === 'image'));
    }
}
