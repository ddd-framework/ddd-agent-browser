<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFiles;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;

/**
 * @property BrowserDownloadFile[] $elements
 * @method BrowserDownloadFile|null getByUniqueKey(string $uniqueKey)
 * @method BrowserDownloadFile[] getElements()
 * @method BrowserDownloadFile|null first()
 * @method static BrowserDownloadFilesService getService()
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBBrowserDownloadFiles::class)]
class BrowserDownloadFiles extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = BrowserDownloadFilesService::class;
}
