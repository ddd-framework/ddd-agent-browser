<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\DB\Browser\Downloads;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;

/**
 * @method BrowserDownloadFiles find(DoctrineQueryBuilder $queryBuilder = null, $useEntityRegistrCache = true)
 */
class DBBrowserDownloadFiles extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBBrowserDownloadFile::class;
    public const string BASE_ENTITY_SET_CLASS = BrowserDownloadFiles::class;
}
