<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Services\Browser\BrowserSessionsService;

/** Sessions without a database: the answer's key is taken over, log entries are kept in memory */
class InMemoryBrowserSessionsService extends BrowserSessionsService
{
    /** @var string[] Recorded log entries as `TYPE url` */
    public array $recordedEvents = [];

    /** @var BrowserSession|null The open session of every conversation (null: none is open) */
    public ?BrowserSession $openSession = null;

    public function findOpenSessionOfConversation(int $conversationId): ?BrowserSession
    {
        return $this->openSession;
    }

    public function findOrStartSessionOfConversation(int $conversationId, ?int $agentSpaceId, ?int $accountId): BrowserSession
    {
        $this->openSession ??= BrowserSession::newInstance();
        $this->openSession->conversationId = $conversationId;
        return $this->openSession;
    }

    public function applyAnswerToSession(BrowserSession $browserSession, BrowserSessionAnswer $browserSessionAnswer): BrowserSession
    {
        if ($browserSessionAnswer->sessionKey !== null) {
            $browserSession->sessionKey = $browserSessionAnswer->sessionKey;
        }
        return $browserSession;
    }

    public function recordEvent(BrowserSession $browserSession, string $eventType, ?string $toolName, ?string $url, ?string $detail): void
    {
        $this->recordedEvents[] = trim($eventType . ' ' . $url);
    }
}
