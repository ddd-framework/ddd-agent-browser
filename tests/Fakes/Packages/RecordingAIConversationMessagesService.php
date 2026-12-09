<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Packages;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Widgets\ConversationWidget;
use DDD\Domain\AI\Entities\Conversations\Widgets\ConversationWidgetDelivery;
use DDD\Domain\AI\Services\Conversations\AIConversationMessagesService;
use ReflectionClass;

/** Records the widgets a tool writes and answers them as written rows */
class RecordingAIConversationMessagesService extends AIConversationMessagesService
{
    /** @var ConversationWidget[] The written widgets */
    public array $appendedWidgets = [];

    public function __construct()
    {
    }

    public function appendWidget(AgentToolCallProvenance $agentToolCallProvenance, ConversationWidget $conversationWidget): ConversationWidgetDelivery
    {
        $this->appendedWidgets[] = $conversationWidget;
        /** @var AIConversationMessage $hostMessage */
        $hostMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
        return ConversationWidgetDelivery::written($hostMessage);
    }
}
