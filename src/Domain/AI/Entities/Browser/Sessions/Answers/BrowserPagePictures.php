<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

/**
 * The pictures of the session's page with their context (`pictures`), one entry per place, in page order, plus what the
 * renderer did not read and the cards without a picture beside pictured ones.
 *
 * @property BrowserPageAsset[] $elements
 * @method BrowserPageAsset[] getElements()
 * @method BrowserPageAsset|null first()
 * @method BrowserPageAsset|null getByUniqueKey(string $uniqueKey)
 */
class BrowserPagePictures extends BrowserPageAssets
{
    /** @var BrowserPageAssetContexts|null Cards like the pictured ones that have no picture (a person without a photo) */
    public ?BrowserPageAssetContexts $noPictureCards = null;

    /** @var int|null Pictures below `minSize` */
    public ?int $belowMinSizeCount = null;

    /** @var int|null Pictures in a closed or hidden part (a tab, an accordion, a folded menu) */
    public ?int $collapsedCount = null;

    /** @var int|null Frames on the page (never read) */
    public ?int $iframeCount = null;

    /** @var int|null Pictures beyond the renderer's list cap */
    public ?int $notListedCount = null;

    /** @var int|null The page height before the scroll that loads lazy pictures, when the page grew (infinite scroll) */
    public ?int $pageGrewFromHeight = null;

    public ?int $pageGrewToHeight = null;

    /** @var string|null A layer that covers the page (a cookie wall, an interstitial): `div#consent` */
    public ?string $coveredBy = null;

    /** @var int|null Milliseconds the renderer read */
    public ?int $readMs = null;
}
