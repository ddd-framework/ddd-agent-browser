<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * One page of the session page's asset list
 *
 * @property BrowserPageAsset[] $elements
 * @method BrowserPageAsset[] getElements()
 * @method BrowserPageAsset|null first()
 * @method BrowserPageAsset|null getByUniqueKey(string $uniqueKey)
 */
class BrowserPageAssets extends ObjectSet
{
    /** @var int|null Assets of the asked kinds in all */
    public ?int $total = null;

    /** @var int|null The cursor of the next page; null at the end */
    public ?int $nextCursor = null;

    /** @var int[] Assets per kind (`image` => 4, …) */
    public array $countsByKind = [];

    /** @var string|null The filter that selected this page, as the list's header names it (`match "logo" in header`) */
    public ?string $filterNote = null;
}
