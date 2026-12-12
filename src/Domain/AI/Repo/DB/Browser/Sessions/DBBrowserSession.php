<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\DB\Browser\Sessions;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Services\Browser\BrowserAccessService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;

/**
 * Rights: a reader of every browser row ({@see BrowserAccessService::isAccountReaderOfAllBrowserRows()}: beside
 * ddd-agents its reader of every agent row) reads and writes every session; any other account only the sessions it
 * runs. The tools write as the conversation's account; system jobs (the purge) switch the rights off for their own call.
 *
 * @method BrowserSession find(DoctrineQueryBuilder|string|int $idOrQueryBuilder, bool $useEntityRegistryCache = true, ?DoctrineModel &$loadedOrmInstance = null, bool $deferredCaching = false)
 * @method BrowserSession update(DefaultObject &$entity, int $depth = 1)
 */
class DBBrowserSession extends DBEntity
{
    public const string BASE_ENTITY_CLASS = BrowserSession::class;
    public const string BASE_ORM_MODEL = DBBrowserSessionModel::class;

    public static function applyReadRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        $authAccount = AuthService::instance()->getAccount();
        /** @var BrowserAccessService $browserAccessService */
        $browserAccessService = DDDService::instance()->getService(BrowserAccessService::class);
        if ($browserAccessService->isAccountReaderOfAllBrowserRows($authAccount)) {
            // every row: no condition added
            return false;
        }
        $baseModelAlias = static::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.accountId = :browserSessionRightsAccountId")
            ->setParameter('browserSessionRightsAccountId', (int)($authAccount?->id ?? 0));
        return true;
    }
}
