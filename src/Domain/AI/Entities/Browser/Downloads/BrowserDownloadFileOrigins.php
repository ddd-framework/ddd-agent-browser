<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\ValueObject;

/** Where a page uses a downloaded file and the further URLs the same bytes came from */
class BrowserDownloadFileOrigins extends ValueObject
{
    /** @var string[] `img`, `picture`, `background`, `og:image`, `link`, … */
    public array $usedAs = [];

    /** @var string[] Every further URL of the same bytes */
    public array $otherSourceUrls = [];
}
