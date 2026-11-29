<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Tests\Browser\Fakes\InMemoryBrowserSessionsService;

/** The conversation's open session of the job tests (null: none open), log entries in memory */
class RecordingDownloadSessionsService extends InMemoryBrowserSessionsService
{
    public ?string $openSessionKey = null;

    public function findOpenSessionOfConversation(int $conversationId): ?BrowserSession
    {
        if ($this->openSessionKey === null) {
            return null;
        }
        $browserSession = BrowserSession::newInstance();
        $browserSession->sessionKey = $this->openSessionKey;
        return $browserSession;
    }
}
