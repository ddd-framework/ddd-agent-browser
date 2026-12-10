<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The text that belongs to a picture of the session's page, as the renderer's `pictures` read it: the section heading
 * above it, its card's heading, caption and text, price (a struck one as `was`), mail and phone, short hidden text of
 * the card (shown on hover), the text before or after it, a legend entry, the link around it. Every string comes from
 * the page (third-party content).
 */
class BrowserPageAssetContext extends ValueObject
{
    /** @var string[] The fields in the order a line shows them */
    public const array TEXT_FIELDS = ['heading', 'caption', 'text', 'price', 'was', 'legend', 'before', 'after', 'hidden'];

    public ?string $section = null;

    public ?string $heading = null;

    public ?string $caption = null;

    public ?string $text = null;

    public ?string $price = null;

    /** @var string|null A struck price (`<del>`): the price before */
    public ?string $was = null;

    /** @var string|null The text before the picture (no text in its card) */
    public ?string $before = null;

    /** @var string|null The text after the picture (no text in its card) */
    public ?string $after = null;

    /** @var string|null The legend entry of the picture's marker (①) */
    public ?string $legend = null;

    /** @var string|null Text the card hides (shown on hover), at most 80 characters; unconfirmed */
    public ?string $hidden = null;

    /** @var string|null The http(s) link around the picture or the first of its card */
    public ?string $link = null;

    public ?string $linkLabel = null;

    public ?string $mail = null;

    public ?string $phone = null;

    /** @var int|null The top of the card on the page (CSS px; a card without a picture is placed by it) */
    public ?int $top = null;

    /** The context of the renderer's `context` object; null for anything but an object */
    public static function fromRendererData(mixed $data): ?static
    {
        if (!is_object($data)) {
            return null;
        }
        $browserPageAssetContext = new static();
        foreach (['section', 'heading', 'caption', 'text', 'price', 'was', 'before', 'after', 'legend', 'hidden', 'link', 'linkLabel', 'mail', 'phone'] as $fieldName) {
            $value = $data->{$fieldName} ?? null;
            if (is_string($value) && trim($value) !== '') {
                $browserPageAssetContext->{$fieldName} = mb_substr($value, 0, 400);
            }
        }
        if ($browserPageAssetContext->link !== null && preg_match('~^https?://~i', $browserPageAssetContext->link) !== 1) {
            $browserPageAssetContext->link = null;
        }
        return $browserPageAssetContext;
    }

    /** Each card is its own (two cards may carry the same text) */
    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }

    /** Whether the context names no text at all (section, link and mail aside) */
    public function hasNoText(): bool
    {
        foreach (static::TEXT_FIELDS as $fieldName) {
            if ($this->{$fieldName} !== null) {
                return false;
            }
        }
        return true;
    }
}
