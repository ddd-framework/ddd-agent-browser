<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\AI\Conversations\SignalSources;

use DDD\Domain\AI\Entities\Conversations\SignalSources\ConversationSignalSource;
use DDD\Domain\AI\Entities\Conversations\SignalSources\ConversationSignalSourceDefaultAnswers;

/**
 * The browser module's signal sources: the stored signal values the browser writes into an agent conversation. Found
 * by {@see \DDD\Domain\AI\Entities\Conversations\SignalSources\ConversationSignalSources} through the folder convention
 * (`Domain/<Domain>/Entities/AI/Conversations/SignalSources/`).
 */
enum BrowserConversationSignalSource: string implements ConversationSignalSource
{
    use ConversationSignalSourceDefaultAnswers;

    /**
     * A download job the conversation started ended in a worker (done, stopped, or failed): the platform names the
     * job, its counts and the folder, so the agent can report it. Work: the agent answers it; a running turn takes it
     * at its next model call. Never posted by a client.
     *
     * No longer written: a download's end now reaches the conversation as the end notification of its background job
     * (ddd-agents, kind `browser.download`). The case stays so that stored signal rows keep their meaning.
     */
    case BROWSER_DOWNLOAD_ENDED = 'BROWSER_DOWNLOAD_ENDED';

    public function isPickedUpByRunningTurn(): bool
    {
        return true;
    }
}
