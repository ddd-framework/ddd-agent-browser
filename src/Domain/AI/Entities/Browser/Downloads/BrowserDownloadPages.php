<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadPages;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;

/**
 * @property BrowserDownloadPage[] $elements
 * @method BrowserDownloadPage|null getByUniqueKey(string $uniqueKey)
 * @method BrowserDownloadPage[] getElements()
 * @method BrowserDownloadPage|null first()
 * @method static BrowserDownloadPagesService getService()
 */
#[QueryOptions]
#[LazyLoadRepo(LazyLoadRepo::DB, DBBrowserDownloadPages::class)]
class BrowserDownloadPages extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = BrowserDownloadPagesService::class;
}
