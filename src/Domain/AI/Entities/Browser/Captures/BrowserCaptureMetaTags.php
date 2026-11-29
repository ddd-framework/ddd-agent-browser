<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The Open Graph tags of a captured page
 *
 * @property BrowserCaptureMetaTag[] $elements
 * @method BrowserCaptureMetaTag[] getElements()
 * @method BrowserCaptureMetaTag|null first()
 * @method BrowserCaptureMetaTag|null getByUniqueKey(string $uniqueKey)
 */
class BrowserCaptureMetaTags extends ObjectSet
{
}
