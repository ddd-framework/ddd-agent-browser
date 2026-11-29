<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Files the renderer left out, each with its reason
 *
 * @property BrowserCaptureSkippedFile[] $elements
 * @method BrowserCaptureSkippedFile[] getElements()
 * @method BrowserCaptureSkippedFile|null first()
 * @method BrowserCaptureSkippedFile|null getByUniqueKey(string $uniqueKey)
 */
class BrowserCaptureSkippedFiles extends ObjectSet
{
}
