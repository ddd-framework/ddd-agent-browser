<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser;

use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * Who may browse interactively. The right `useBrowser` (`BrowserAccountRights::USE_BROWSER`, mapped by the host) decides
 * who is offered the session tools; this check only needs an account. A host that wants more (e.g. admins only)
 * overrides {@see isInteractiveBrowsingAllowed()} in a same-path subclass.
 *
 * Who reads EVERY row of the browser's tables (sessions, their log, the web download jobs, pages and files) is
 * {@see isAccountReaderOfAllBrowserRows()}: beside ddd-agents its predicate for the agent rows, so a host's rule for who
 * reads all agent rows covers the browser rows too; every other account reads only its own rows.
 */
class BrowserAccessService extends Service
{
    /** @var string ddd-agents' rights service: beside it, its predicate for the agent rows decides who reads every browser row ({@see isAccountReaderOfAllBrowserRows()}) */
    public const string AGENT_ACCOUNT_RIGHTS_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\Conversations\\Rights\\AgentAccountRightsService';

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

    /**
     * Whether `$account` reads every row of the browser's tables; the row rights of `DBBrowserSession`,
     * `DBBrowserSessionEvent`, `DBBrowserDownload`, `DBBrowserDownloadPage` and `DBBrowserDownloadFile` ask it. Beside
     * ddd-agents the answer is its `AgentAccountRightsService::isAccountReaderOfAllAgentRows()` (a host's override of it
     * applies here too); without ddd-agents the framework's `Account::isAdminWithAccessToAllResources()`. No account, or
     * a rights service that does not resolve: false (own rows only). A host that overrides this method must not read
     * wider than the agent rows.
     *
     * @param Account|null $account the authenticated account
     * @return bool
     */
    public function isAccountReaderOfAllBrowserRows(?Account $account): bool
    {
        if (!$account instanceof Account) {
            return false;
        }
        if (!class_exists(static::AGENT_ACCOUNT_RIGHTS_SERVICE_CLASS)) {
            return $account->isAdminWithAccessToAllResources();
        }
        $agentAccountRightsService = DDDService::instance()->getService(static::AGENT_ACCOUNT_RIGHTS_SERVICE_CLASS);
        if (!is_object($agentAccountRightsService) || !method_exists($agentAccountRightsService, 'isAccountReaderOfAllAgentRows')) {
            return false;
        }
        return (bool)$agentAccountRightsService->isAccountReaderOfAllAgentRows($account);
    }
}
