<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One saved page of a download job (done or repeated) as the answers name it: its address and the exact paths the
 * drive holds it under — the page folder (from the stored page.html, screenshot, page.md or manifest), the manifest
 * (the path the drive answered; `<folder>/manifest.json` for a page done before its manifest got a row) and page.md
 */
class BrowserDownloadSavedPage extends ValueObject
{
    /** @var string|null The page's final address (else the address it was asked for) */
    public ?string $url = null;

    /** @var string|null The page folder in the drive (`<web root>/<domain>/pages/<slug>`), without a trailing slash */
    public ?string $folderPath = null;

    /** @var string|null The page's manifest.json in the drive; null when the drive refused it */
    public ?string $manifestPath = null;

    /** @var string|null The page's page.md in the drive; null without the part `text` */
    public ?string $markdownPath = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->folderPath);
    }
}
