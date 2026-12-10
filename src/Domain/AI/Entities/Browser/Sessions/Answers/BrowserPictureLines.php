<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The lines of one answer of `browserListPictures` in page order: pictures and cards without a picture.
 *
 * @property BrowserPictureLine[] $elements
 * @method BrowserPictureLine[] getElements()
 * @method BrowserPictureLine|null first()
 * @method BrowserPictureLine|null getByUniqueKey(string $uniqueKey)
 */
class BrowserPictureLines extends ObjectSet
{
}
