<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One line of the picture list (`browserListPictures`): a picture with its text, or a card without a picture.
 */
class BrowserPictureLine extends ValueObject
{
    /** @var BrowserPageAsset|null The picture of the line; null for a card without a picture */
    public ?BrowserPageAsset $picture = null;

    /** @var BrowserPageAssetContext|null The card without a picture; null for a picture line */
    public ?BrowserPageAssetContext $card = null;

    public static function forPicture(BrowserPageAsset $browserPageAsset): static
    {
        $browserPictureLine = new static();
        $browserPictureLine->picture = $browserPageAsset;
        return $browserPictureLine;
    }

    public static function forCard(BrowserPageAssetContext $browserPageAssetContext): static
    {
        $browserPictureLine = new static();
        $browserPictureLine->card = $browserPageAssetContext;
        return $browserPictureLine;
    }

    /** The context the line shows: the picture's or the card's */
    public function findContext(): ?BrowserPageAssetContext
    {
        return $this->picture !== null ? $this->picture->context : $this->card;
    }

    /** Each line is its own (a picture id and a card may repeat across pages of the list) */
    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
