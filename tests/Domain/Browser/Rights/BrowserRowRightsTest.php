<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Rights;

use BrowserTestContainer;
use DDD\DDDBundle;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownload;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFile;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadPage;
use DDD\Domain\AI\Repo\DB\Browser\Sessions\DBBrowserSession;
use DDD\Domain\AI\Repo\DB\Browser\Sessions\DBBrowserSessionEvent;
use DDD\Domain\AI\Services\Browser\BrowserAccessService;
use DDD\Domain\AI\Services\Conversations\Rights\AgentAccountRightsService;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Entities\Roles\Role;
use DDD\Domain\Common\Entities\Roles\Roles;
use DDD\Infrastructure\Services\AuthService;
use DDD\Tests\Browser\Fakes\ListedReadersAgentAccountRightsService;
use DDD\Tests\Browser\Fakes\WithoutAgentsBrowserAccessService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Who reads every row of the browser's tables is ddd-agents' reader of every agent row
 * ({@see BrowserAccessService::isAccountReaderOfAllBrowserRows()}), never a role check of the browser's own: an
 * account the host's rule denies reads only its own rows, also when it holds an admin role; one it grants reads all.
 */
class BrowserRowRightsTest extends TestCase
{
    public const int OWN_ACCOUNT_ID = 5;

    public const int READER_ACCOUNT_ID = 9;

    protected ListedReadersAgentAccountRightsService $listedReadersAgentAccountRightsService;

    protected function setUp(): void
    {
        $this->listedReadersAgentAccountRightsService = new ListedReadersAgentAccountRightsService();
        $this->listedReadersAgentAccountRightsService->readerAccountIds = [self::READER_ACCOUNT_ID];
        $this->getTestContainer()->setTestInstance(AgentAccountRightsService::class, $this->listedReadersAgentAccountRightsService);
    }

    protected function tearDown(): void
    {
        $this->getTestContainer()->removeTestInstance(AgentAccountRightsService::class);
        $noAccount = null;
        AuthService::instance()->setAccount($noAccount);
    }

    protected function getTestContainer(): BrowserTestContainer
    {
        /** @var BrowserTestContainer $browserTestContainer */
        $browserTestContainer = DDDBundle::getContainer();
        return $browserTestContainer;
    }

    /**
     * @param int $accountId
     * @param string ...$roleNames roles flagged as admin roles (an application's own admin roles carry the flag)
     * @return Account
     */
    protected function createAccount(int $accountId, string ...$roleNames): Account
    {
        $account = new Account();
        $account->id = $accountId;
        $roles = new Roles();
        foreach ($roleNames as $roleName) {
            $role = new Role();
            $role->setName($roleName);
            $role->isAdminRole = true;
            $roles->add($role);
        }
        $account->roles = $roles;
        return $account;
    }

    protected function createQueryBuilder(): DoctrineQueryBuilder
    {
        return new DoctrineQueryBuilder($this->createMock(EntityManagerInterface::class));
    }

    /**
     * @return array<string, array{class-string<DBEntity>}>
     */
    public static function browserRepoClasses(): array
    {
        return [
            'sessions' => [DBBrowserSession::class],
            'session log' => [DBBrowserSessionEvent::class],
            'download jobs' => [DBBrowserDownload::class],
            'download pages' => [DBBrowserDownloadPage::class],
            'download files' => [DBBrowserDownloadFile::class],
        ];
    }

    /**
     * The account ids the rights condition binds.
     *
     * @param DoctrineQueryBuilder $queryBuilder
     * @return int[]
     */
    protected function getBoundAccountIds(DoctrineQueryBuilder $queryBuilder): array
    {
        $boundAccountIds = [];
        foreach ($queryBuilder->getParameters() as $parameter) {
            $boundAccountIds[] = $parameter->getValue();
        }
        return $boundAccountIds;
    }

    /**
     * @dataProvider browserRepoClasses
     * @param class-string<DBEntity> $repoClass
     */
    public function testAnAdminTheHostRuleDeniesReadsOnlyItsOwnRows(string $repoClass): void
    {
        $scopedAdminAccount = $this->createAccount(self::OWN_ACCOUNT_ID, Role::ADMIN, 'partneradmin');
        AuthService::instance()->setAccount($scopedAdminAccount);
        $queryBuilder = $this->createQueryBuilder();

        $rightsApplied = $repoClass::applyReadRightsQuery($queryBuilder);

        $this->assertTrue($rightsApplied, 'the condition must reach the expand joins too');
        $this->assertNotNull($queryBuilder->getDQLPart('where'));
        $this->assertSame([self::OWN_ACCOUNT_ID], $this->getBoundAccountIds($queryBuilder));
    }

    /**
     * @dataProvider browserRepoClasses
     * @param class-string<DBEntity> $repoClass
     */
    public function testAnAccountTheHostRuleGrantsReadsEveryRow(string $repoClass): void
    {
        $readerAccount = $this->createAccount(self::READER_ACCOUNT_ID);
        AuthService::instance()->setAccount($readerAccount);
        $queryBuilder = $this->createQueryBuilder();

        $rightsApplied = $repoClass::applyReadRightsQuery($queryBuilder);

        $this->assertFalse($rightsApplied);
        $this->assertNull($queryBuilder->getDQLPart('where'));
        $this->assertSame([], $this->getBoundAccountIds($queryBuilder));
    }

    /**
     * @dataProvider browserRepoClasses
     * @param class-string<DBEntity> $repoClass
     */
    public function testWithoutAnAccountNoRowIsRead(string $repoClass): void
    {
        $queryBuilder = $this->createQueryBuilder();

        $rightsApplied = $repoClass::applyReadRightsQuery($queryBuilder);

        $this->assertTrue($rightsApplied);
        $this->assertSame([0], $this->getBoundAccountIds($queryBuilder));
    }

    /**
     * @dataProvider browserRepoClasses
     * @param class-string<DBEntity> $repoClass
     */
    public function testUpdateAndDeleteFollowTheReadRule(string $repoClass): void
    {
        $scopedAdminAccount = $this->createAccount(self::OWN_ACCOUNT_ID, Role::ADMIN);
        AuthService::instance()->setAccount($scopedAdminAccount);
        $updateQueryBuilder = $this->createQueryBuilder();
        $deleteQueryBuilder = $this->createQueryBuilder();

        $this->assertTrue($repoClass::applyUpdateRightsQuery($updateQueryBuilder));
        $this->assertTrue($repoClass::applyDeleteRightsQuery($deleteQueryBuilder));
        $this->assertSame([self::OWN_ACCOUNT_ID], $this->getBoundAccountIds($updateQueryBuilder));
        $this->assertSame([self::OWN_ACCOUNT_ID], $this->getBoundAccountIds($deleteQueryBuilder));
    }

    public function testTheBrowserAsksTheAgentRuleNotTheRoles(): void
    {
        $browserAccessService = new BrowserAccessService();

        $this->assertFalse($browserAccessService->isAccountReaderOfAllBrowserRows($this->createAccount(self::OWN_ACCOUNT_ID, Role::SUPERADMIN)));
        $this->assertTrue($browserAccessService->isAccountReaderOfAllBrowserRows($this->createAccount(self::READER_ACCOUNT_ID)));
        $this->assertFalse($browserAccessService->isAccountReaderOfAllBrowserRows(null));
    }

    public function testWithoutAgentsTheFrameworkAdminCheckDecides(): void
    {
        $withoutAgentsBrowserAccessService = new WithoutAgentsBrowserAccessService();

        $this->assertTrue($withoutAgentsBrowserAccessService->isAccountReaderOfAllBrowserRows($this->createAccount(self::OWN_ACCOUNT_ID, Role::SUPERADMIN)));
        $this->assertFalse($withoutAgentsBrowserAccessService->isAccountReaderOfAllBrowserRows($this->createAccount(self::OWN_ACCOUNT_ID, 'partneradmin')));
        $this->assertFalse($withoutAgentsBrowserAccessService->isAccountReaderOfAllBrowserRows(null));
    }
}
