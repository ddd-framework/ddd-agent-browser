<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Integration\Support;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Repo\DB\Conversations\BackgroundJobs\DBAgentBackgroundJobModel;
use DDD\Domain\AI\Repo\DB\Conversations\Messages\DBAIConversationMessageModel;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Domain\Common\Repo\DB\Accounts\DBAccountModel;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\Agents\Integration\Conversations\DelegationTreeDatabaseTestCase;

/**
 * Base class of the browser module's database tests: ddd-agents' database base (throwaway database on MariaDB AND
 * PostgreSQL, tables emptied before every test, the conversation fixtures of the delegation tree) on
 * {@see BrowserDatabaseTestKernel}; the downloads service is {@see BrowserDownloadsServiceWithoutWorker}.
 */
abstract class BrowserDatabaseTestCase extends DelegationTreeDatabaseTestCase
{
    public const int ACCOUNT_ID = 7;

    protected BrowserDownloadsServiceWithoutWorker $browserDownloadsService;

    protected static function getKernelClass(): string
    {
        return BrowserDatabaseTestKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->browserDownloadsService = new BrowserDownloadsServiceWithoutWorker();
        $this->replaceService(BrowserDownloadsService::class, $this->browserDownloadsService);
        $this->insertRow(DBAccountModel::getTableName(), ['id' => self::ACCOUNT_ID, 'email' => 'operator@example.test']);
    }

    /**
     * The root conversation of the downloads ({@see self::PARENT_CONVERSATION_ID}) of the operator's account.
     *
     * @param array<string, mixed> $columnValues
     */
    protected function insertRootConversation(array $columnValues = []): void
    {
        $this->insertConversationOfThisEnvironment($columnValues + ['id' => self::PARENT_CONVERSATION_ID, 'accountId' => self::ACCOUNT_ID]);
    }

    /**
     * A download stored through the service's own save (a new row is written whole).
     *
     * @param array<string, mixed> $overrides property => value (`lastProgressAt` as seconds ago)
     */
    protected function insertDownload(array $overrides = []): BrowserDownload
    {
        $browserDownload = BrowserDownload::newInstance();
        $browserDownload->kind = BrowserDownload::KIND_SITE;
        $browserDownload->state = BrowserDownload::STATE_RUNNING;
        $browserDownload->conversationId = self::PARENT_CONVERSATION_ID;
        $browserDownload->accountId = self::ACCOUNT_ID;
        $browserDownload->startUrl = 'https://example.com/';
        $browserDownload->via = BrowserDownload::VIA_URL;
        $browserDownload->folderPath = 'Web/example.com';
        $browserDownload->lastProgressAt = DateTime::fromTimestamp(time() - (int)($overrides['lastProgressAt'] ?? 0));
        unset($overrides['lastProgressAt']);
        foreach ($overrides as $property => $value) {
            $browserDownload->$property = $value;
        }
        $savedDownload = $this->browserDownloadsService->saveJob($browserDownload);
        return $this->findStoredDownload((int)$savedDownload->id);
    }

    protected function findStoredDownload(int $browserDownloadId): BrowserDownload
    {
        $storedDownload = $this->browserDownloadsService->findWithoutRights($browserDownloadId);
        self::assertNotNull($storedDownload);
        return $storedDownload;
    }

    /**
     * A background job row of the download (kind `browser.download`, reference = the download's id), inserted with the
     * rights lifted.
     *
     * @param array<string, mixed> $overrides property => value
     */
    protected function insertBackgroundJobOfDownload(BrowserDownload $browserDownload, array $overrides = []): AgentBackgroundJob
    {
        $now = time();
        $agentBackgroundJob = AgentBackgroundJob::newInstance();
        $values = $overrides + [
            'rootConversationId' => self::PARENT_CONVERSATION_ID,
            'startedByConversationId' => self::PARENT_CONVERSATION_ID,
            'toolCallMessageId' => null,
            'accountId' => self::ACCOUNT_ID,
            'kind' => 'browser.download',
            'reference' => (string)$browserDownload->id,
            'label' => 'site download ' . $browserDownload->getPublicKey(),
            'state' => AgentBackgroundJob::STATE_RUNNING,
            'delivery' => AgentBackgroundJob::DELIVERY_RESUME,
            'startedAt' => DateTime::fromTimestamp($now - 60),
            'deadlineAt' => DateTime::fromTimestamp($now + 600),
            'nextCheckAt' => DateTime::fromTimestamp($now + 2),
            'checkCount' => 0,
            'endedAt' => null,
            'reportedAt' => null,
            'reportKind' => null,
        ];
        foreach ($values as $property => $value) {
            $agentBackgroundJob->$property = $value;
        }
        $agentBackgroundJob->outcome = null;
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $agentBackgroundJob->insert();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $agentBackgroundJob;
    }

    /** @return array<int, array<string, mixed>> The job rows of the download, oldest first */
    protected function findJobRowsOfDownload(BrowserDownload $browserDownload): array
    {
        return $this->getDatabaseConnection()->fetchAllAssociative(
            'SELECT * FROM `' . DBAgentBackgroundJobModel::getTableName() . '` WHERE `kind` = :kind AND `reference` = :reference ORDER BY `id`',
            ['kind' => 'browser.download', 'reference' => (string)$browserDownload->id]
        );
    }

    /** @return string[] The texts of the root's signal rows of `$signalSource` */
    protected function findSignalTexts(string $signalSource): array
    {
        return $this->getDatabaseConnection()->fetchFirstColumn(
            'SELECT `message` FROM `' . DBAIConversationMessageModel::getTableName() . '` WHERE `aiConversationId` = :conversationId AND `signalSource` = :signalSource ORDER BY `id`',
            ['conversationId' => self::PARENT_CONVERSATION_ID, 'signalSource' => $signalSource]
        );
    }
}
