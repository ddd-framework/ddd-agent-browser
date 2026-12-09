<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser;

use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\Service;

/**
 * Who may browse interactively. The right `useBrowser` (`BrowserAccountRights::USE_BROWSER`, mapped by the host) decides
 * who is offered the session tools; this check only needs an account. A host that wants more (e.g. admins only)
 * overrides {@see isInteractiveBrowsingAllowed()} in a same-path subclass.
 */
class BrowserAccessService extends Service
{
    public function areSessionsEnabled(): bool
    {
        return (bool)Config::get('AI.Browser.sessions.enabled');
    }

    /**
     * @param Account|null $account the account the call runs for
     * @return bool
     */
    public function isInteractiveBrowsingAllowed(?Account $account): bool
    {
        return $account !== null;
    }

    public function getMaxTypedTextCharacters(): int
    {
        return max(1, (int)(Config::get('AI.Browser.sessions.maxTypedTextCharacters') ?? 200));
    }

    /** Bytes one file handed to a page's file chooser may have (`AI.Browser.sessions.maxUploadBytes`) */
    public function getMaxUploadBytes(): int
    {
        return max(1, (int)(Config::get('AI.Browser.sessions.maxUploadBytes') ?? 10485760));
    }

    public function getMaxAnswerCharacters(): int
    {
        return max(500, (int)(Config::get('AI.Browser.sessions.maxAnswerCharacters') ?? 6000));
    }
}
