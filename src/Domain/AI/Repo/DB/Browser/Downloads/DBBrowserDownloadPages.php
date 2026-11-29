<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\DB\Browser\Downloads;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;

/**
 * @method BrowserDownloadPages find(DoctrineQueryBuilder $queryBuilder = null, $useEntityRegistrCache = true)
 */
class DBBrowserDownloadPages extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBBrowserDownloadPage::class;
    public const string BASE_ENTITY_SET_CLASS = BrowserDownloadPages::class;
}
