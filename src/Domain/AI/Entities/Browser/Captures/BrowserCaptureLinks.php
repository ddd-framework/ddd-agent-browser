<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The links of a captured page, one per target URL
 *
 * @property BrowserCaptureLink[] $elements
 * @method BrowserCaptureLink[] getElements()
 * @method BrowserCaptureLink|null first()
 * @method BrowserCaptureLink|null getByUniqueKey(string $uniqueKey)
 */
class BrowserCaptureLinks extends ObjectSet
{
}
