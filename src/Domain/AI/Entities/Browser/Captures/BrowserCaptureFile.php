<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One file of a page capture as the renderer lists it, without bytes. `isHeld`: the renderer holds the bytes (take
 * them with the `files` action); otherwise fetch `sourceUrl` with the stream route. `mimeType` is a hint, the type
 * that counts is read from the bytes.
 */
class BrowserCaptureFile extends ValueObject
{
    /** @var string|null The renderer's id within its capture (`f12`) */
    public ?string $fileId = null;

    /** @var string|null `image`, `background`, `poster`, `socialPreview`, `icon`, `logo`, `stylesheet`, `font`, `media`, `script`, `other`, `screenshot`, `html` */
    public ?string $role = null;

    public ?string $name = null;

    public ?string $mimeType = null;

    public ?string $sourceUrl = null;

    /** @var int|null Bytes, when the renderer read them */
    public ?int $size = null;

    /** @var string|null SHA-256 hex, when the renderer read the bytes */
    public ?string $sha256 = null;

    public ?int $width = null;

    public ?int $height = null;

    public ?int $renderedWidth = null;

    public ?int $renderedHeight = null;

    /** @var string|null The alt text; null when the element has none (`''` is a decorative picture) */
    public ?string $alt = null;

    /** @var string[] Where the page uses it (`img`, `picture`, `background`, `og:image`, `link`, …) */
    public array $usedAs = [];

    public bool $isHeld = false;

    /** @var int|null A screenshot part: its top edge in the page, CSS pixels */
    public ?int $top = null;

    /** @var string|null `pageSnapshot`: the file's path inside the snapshot folder (`index.html`, `css/site.css`) */
    public ?string $path = null;

    /** @var string|null `saveAssets`: the asset id the file was saved from (`a3`) */
    public ?string $assetId = null;

    /** @var string|null `saveAssets`: `source`, `svg` or `png` */
    public ?string $form = null;

    /** @var int|null `pageSnapshot`: the HTTP status the page loaded the file with */
    public ?int $status = null;

    /** @var bool `logo` without a candidate: the contact sheet of the candidates (`logo-candidates.png`) */
    public bool $isPreview = false;

    public function hasKnownHash(): bool
    {
        return $this->sha256 !== null && preg_match('/^[0-9a-f]{64}$/', $this->sha256) === 1;
    }

    /** Whether the renderer made the file itself (no URL to fetch it by) */
    public function isMadeByRenderer(): bool
    {
        return in_array($this->role, [self::ROLE_SCREENSHOT, self::ROLE_HTML, self::ROLE_LOGO], true);
    }

    public const string ROLE_IMAGE = 'image';
    public const string ROLE_BACKGROUND = 'background';
    public const string ROLE_POSTER = 'poster';
    public const string ROLE_SOCIAL_PREVIEW = 'socialPreview';
    public const string ROLE_ICON = 'icon';
    public const string ROLE_LOGO = 'logo';
    public const string ROLE_STYLESHEET = 'stylesheet';
    public const string ROLE_FONT = 'font';
    public const string ROLE_MEDIA = 'media';
    public const string ROLE_SCRIPT = 'script';
    public const string ROLE_OTHER = 'other';
    public const string ROLE_SCREENSHOT = 'screenshot';
    public const string ROLE_HTML = 'html';
    /** @var string `pageSnapshot`: the rendered DOM (`index.html`) */
    public const string ROLE_DOM = 'dom';
    /** @var string `pageSnapshot`: the renderer's `manifest.json` of the snapshot */
    public const string ROLE_MANIFEST = 'manifest';

    /** @var string[] The roles of pictures */
    public const array PICTURE_ROLES = [self::ROLE_IMAGE, self::ROLE_BACKGROUND, self::ROLE_POSTER, self::ROLE_SOCIAL_PREVIEW, self::ROLE_ICON, self::ROLE_LOGO];

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->fileId);
    }
}
