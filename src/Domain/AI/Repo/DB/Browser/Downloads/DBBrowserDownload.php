<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\DB\Browser\Downloads;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Infrastructure\Services\AuthService;

/**
 * Rights: an admin reads and writes every job; any other account only its own jobs. The job runs as its account; the worker and the purge switch the rights off for their own call.
 *
 * @method BrowserDownload find(DoctrineQueryBuilder|string|int $idOrQueryBuilder, bool $useEntityRegistryCache = true, ?DoctrineModel &$loadedOrmInstance = null, bool $deferredCaching = false)
 * @method BrowserDownload update(DefaultObject &$entity, int $depth = 1)
 */
class DBBrowserDownload extends DBEntity
{
    public const string BASE_ENTITY_CLASS = BrowserDownload::class;
    public const string BASE_ORM_MODEL = DBBrowserDownloadModel::class;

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
        $queryBuilder->andWhere("{$baseModelAlias}.accountId = :browserDownloadRightsAccountId")
            ->setParameter('browserDownloadRightsAccountId', (int)($authAccount?->id ?? 0));
        return true;
    }
}
