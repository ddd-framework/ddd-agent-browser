<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Texts of cards on the session's page, each a {@see BrowserPageAssetContext}: the cards like the pictured ones that
 * have no picture (`pictures` answer `noPictureCards`), in page order.
 *
 * @property BrowserPageAssetContext[] $elements
 * @method BrowserPageAssetContext[] getElements()
 * @method BrowserPageAssetContext|null first()
 * @method BrowserPageAssetContext|null getByUniqueKey(string $uniqueKey)
 */
class BrowserPageAssetContexts extends ObjectSet
{
}
