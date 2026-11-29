<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;

/** The rows of download jobs in memory, with ids handed out on the first save (the database of the job tests) */
class InMemoryBrowserDownloadRows
{
    /** @var BrowserDownload[] by id */
    public array $downloads = [];

    /** @var BrowserDownloadPage[] by id */
    public array $pages = [];

    /** @var BrowserDownloadFile[] by id */
    public array $files = [];

    public int $lastId = 0;

    public function nextId(): int
    {
        return ++$this->lastId;
    }
}
