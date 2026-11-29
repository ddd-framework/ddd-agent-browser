<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloads;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;

/**
 * @property BrowserDownload[] $elements
 * @method BrowserDownload|null getByUniqueKey(string $uniqueKey)
 * @method BrowserDownload[] getElements()
 * @method BrowserDownload|null first()
 * @method static BrowserDownloadsService getService()
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBBrowserDownloads::class)]
class BrowserDownloads extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = BrowserDownloadsService::class;
}
