<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The headings of a captured page, in page order
 *
 * @property BrowserCaptureHeading[] $elements
 * @method BrowserCaptureHeading[] getElements()
 * @method BrowserCaptureHeading|null first()
 * @method BrowserCaptureHeading|null getByUniqueKey(string $uniqueKey)
 */
class BrowserCaptureHeadings extends ObjectSet
{
}
