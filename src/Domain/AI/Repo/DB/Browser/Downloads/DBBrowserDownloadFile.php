<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\DB\Browser\Downloads;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Infrastructure\Services\AuthService;

/**
 * Rights like the job: an admin every file row, any other account only the rows of its own jobs.
 *
 * @method BrowserDownloadFile find(DoctrineQueryBuilder|string|int $idOrQueryBuilder, bool $useEntityRegistryCache = true, ?DoctrineModel &$loadedOrmInstance = null, bool $deferredCaching = false)
 * @method BrowserDownloadFile update(DefaultObject &$entity, int $depth = 1)
 */
class DBBrowserDownloadFile extends DBEntity
{
    public const string BASE_ENTITY_CLASS = BrowserDownloadFile::class;
    public const string BASE_ORM_MODEL = DBBrowserDownloadFileModel::class;

    public static function applyReadRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        $authAccount = AuthService::instance()->getAccount();
        if ($authAccount !== null && ($authAccount->roles?->isAdmin() ?? false)) {
            return false;
        }
        $baseModelAlias = static::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.accountId = :browserDownloadFileRightsAccountId")
            ->setParameter('browserDownloadFileRightsAccountId', (int)($authAccount?->id ?? 0));
        return true;
    }
}
