<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Integration\Rights;

use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloads;
use DDD\Domain\AI\Repo\DB\Browser\Sessions\DBBrowserSessionEvents;
use DDD\Domain\AI\Repo\DB\Browser\Sessions\DBBrowserSessions;
use DDD\Domain\AI\Services\Browser\BrowserSessionsService;
use DDD\Domain\AI\Services\Conversations\Rights\AgentAccountRightsService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Entities\Roles\Role;
use DDD\Domain\Common\Entities\Roles\Roles;
use DDD\Domain\Common\Repo\DB\Accounts\DBAccountModel;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\Browser\Fakes\ListedReadersAgentAccountRightsService;
use DDD\Tests\Browser\Integration\Support\BrowserDatabaseTestCase;

/**
 * The row rights of the browser's tables on MariaDB and PostgreSQL follow ddd-agents' reader of every agent row: an
 * admin the host's rule denies reads only its own sessions, log entries and download jobs; an account it grants reads
 * every row.
 */
class BrowserRowRightsDatabaseTest extends BrowserDatabaseTestCase
{
    public const int OTHER_ACCOUNT_ID = 8;

    public const int READER_ACCOUNT_ID = 9;

    /** @var int[] The account of every stored session, by session id */
    protected array $accountIdsBySessionId = [];

    protected function setUp(): void
    {
        parent::setUp();
        $listedReadersAgentAccountRightsService = new ListedReadersAgentAccountRightsService();
        $listedReadersAgentAccountRightsService->readerAccountIds = [self::READER_ACCOUNT_ID];
        $this->replaceService(AgentAccountRightsService::class, $listedReadersAgentAccountRightsService);
        $this->insertRow(DBAccountModel::getTableName(), ['id' => self::OTHER_ACCOUNT_ID, 'email' => 'other@example.test']);
        $this->insertRow(DBAccountModel::getTableName(), ['id' => self::READER_ACCOUNT_ID, 'email' => 'reader@example.test']);
        $this->insertRootConversation();
        foreach ([self::ACCOUNT_ID, self::OTHER_ACCOUNT_ID] as $accountId) {
            $this->insertDownload(['accountId' => $accountId]);
            $this->insertSessionWithEvent($accountId);
        }
    }

    protected function insertSessionWithEvent(int $accountId): void
    {
        /** @var BrowserSessionsService $browserSessionsService */
        $browserSessionsService = DDDService::instance()->getService(BrowserSessionsService::class);
        $browserSession = BrowserSession::newInstance();
        $browserSession->conversationId = self::PARENT_CONVERSATION_ID;
        $browserSession->accountId = $accountId;
        $browserSession->sessionKey = 'session-of-' . $accountId;
        $browserSession = $browserSessionsService->saveSession($browserSession);
        $this->accountIdsBySessionId[(int)$browserSession->id] = $accountId;
        $browserSessionsService->recordEvent($browserSession, 'NAVIGATE', 'browserNavigate', 'https://example.com/', null);
    }

    protected function authenticate(int $accountId, string ...$adminRoleNames): void
    {
        $account = new Account();
        $account->id = $accountId;
        $roles = new Roles();
        foreach ($adminRoleNames as $adminRoleName) {
            $role = new Role();
            $role->setName($adminRoleName);
            $role->isAdminRole = true;
            $roles->add($role);
        }
        $account->roles = $roles;
        AuthService::instance()->setAccount($account);
    }

    /**
     * The account ids of the rows each table shows the authenticated account, sorted.
     *
     * @return array<string, int[]>
     */
    protected function findReadableAccountIds(): array
    {
        $readableAccountIds = ['sessions' => [], 'events' => [], 'downloads' => []];
        foreach ((new DBBrowserSessions())->find(DBBrowserSessions::createQueryBuilder()) as $browserSession) {
            $readableAccountIds['sessions'][] = (int)$browserSession->accountId;
        }
        foreach ((new DBBrowserSessionEvents())->find(DBBrowserSessionEvents::createQueryBuilder()) as $browserSessionEvent) {
            $readableAccountIds['events'][] = $this->accountIdsBySessionId[(int)$browserSessionEvent->browserSessionId];
        }
        foreach ((new DBBrowserDownloads())->find(DBBrowserDownloads::createQueryBuilder()) as $browserDownload) {
            $readableAccountIds['downloads'][] = (int)$browserDownload->accountId;
        }
        foreach ($readableAccountIds as &$accountIds) {
            sort($accountIds);
        }
        return $readableAccountIds;
    }

    public function testAnAdminTheHostRuleDeniesReadsOnlyItsOwnRows(): void
    {
        $this->authenticate(self::ACCOUNT_ID, Role::ADMIN, 'partneradmin');

        $ownAccountIds = [self::ACCOUNT_ID];
        self::assertSame(['sessions' => $ownAccountIds, 'events' => $ownAccountIds, 'downloads' => $ownAccountIds], $this->findReadableAccountIds());
    }

    public function testAnAccountTheHostRuleGrantsReadsEveryRow(): void
    {
        $this->authenticate(self::READER_ACCOUNT_ID);

        $allAccountIds = [self::ACCOUNT_ID, self::OTHER_ACCOUNT_ID];
        self::assertSame(['sessions' => $allAccountIds, 'events' => $allAccountIds, 'downloads' => $allAccountIds], $this->findReadableAccountIds());
    }
}
