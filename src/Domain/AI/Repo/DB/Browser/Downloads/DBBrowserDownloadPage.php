<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\DB\Browser\Downloads;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Services\Browser\BrowserAccessService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;

/**
 * Rights like the job: a reader of every browser row ({@see BrowserAccessService::isAccountReaderOfAllBrowserRows()}) every
 * page row, any other account only the rows of its own jobs.
 *
 * @method BrowserDownloadPage find(DoctrineQueryBuilder|string|int $idOrQueryBuilder, bool $useEntityRegistryCache = true, ?DoctrineModel &$loadedOrmInstance = null, bool $deferredCaching = false)
 * @method BrowserDownloadPage update(DefaultObject &$entity, int $depth = 1)
 */
class DBBrowserDownloadPage extends DBEntity
{
    public const string BASE_ENTITY_CLASS = BrowserDownloadPage::class;
    public const string BASE_ORM_MODEL = DBBrowserDownloadPageModel::class;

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
        $queryBuilder->andWhere("{$baseModelAlias}.accountId = :browserDownloadPageRightsAccountId")
            ->setParameter('browserDownloadPageRightsAccountId', (int)($authAccount?->id ?? 0));
        return true;
    }
}
