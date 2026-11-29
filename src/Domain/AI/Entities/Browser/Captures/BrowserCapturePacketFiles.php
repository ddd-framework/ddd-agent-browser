<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * One packet of the `files` action (≤ 8 MB)
 *
 * @property BrowserCapturePacketFile[] $elements
 * @method BrowserCapturePacketFile[] getElements()
 * @method BrowserCapturePacketFile|null first()
 * @method BrowserCapturePacketFile|null getByUniqueKey(string $uniqueKey)
 */
class BrowserCapturePacketFiles extends ObjectSet
{
}
