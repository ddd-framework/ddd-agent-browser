<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Pages;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\Base\Entities\ValueObject;

/**
 * One render of a page of the host's OWN backend (a draft preview), built by the host's code and passed to
 * {@see \DDD\Domain\AI\Services\Browser\BrowserRendererService::renderOwnPage()}: the full-page image and, from the same
 * load, the value the page writes into `window[<readWindowValue>]`. Never built from a URL of a conversation, a tool
 * argument or a model: a non-public host of `AI.Browser.renderer.backendAllowedPrivateHosts` is reached only through it.
 */
class BrowserOwnPageRenderRequest extends ValueObject
{
    /** @var string|null The page (http or https) */
    public ?string $url = null;

    /** @var int The viewport width in px: the page's `window.innerWidth` (desktop device; 320 to the renderer's maximum, 1920) */
    public int $viewportWidth = 1440;

    /** @var int The viewport height in px (the full-page image extends below it) */
    public int $viewportHeight = 900;

    /** @var bool The whole scrollable page (true) or the viewport only */
    public bool $fullPage = true;

    /** @var int|null The tallest page captured in px; null = the renderer's default (20,000) */
    public ?int $maxPageHeight = null;

    /**
     * @var string|null The window property the page writes its measurement into, read when it is defined
     * ({@see BrowserRendererContract::isValidWindowValueName()}: a name, never a path or code); null = none
     */
    public ?string $readWindowValue = null;

    /** @var int|null How long the renderer waits for the property in ms; null = its setting (10 s) */
    public ?int $readWindowValueTimeoutMilliseconds = null;

    /** @var int|null The largest JSON text of the property in bytes; null = the renderer's setting (256 KiB) */
    public ?int $readWindowValueMaxBytes = null;

    /** @var int Page-load timeout in seconds (the renderer accepts 5–45) */
    public int $domTimeoutSeconds = 30;

    /** @var int Seconds to wait after the load before the value is looked for and the page captured */
    public int $minWaitSeconds = 1;

    /**
     * Why this request cannot be sent, null when it can: no http(s) URL, an invalid property name, a viewport outside
     * 320–1920 px.
     * @return string|null
     */
    public function findInvalidOptionMessage(): ?string
    {
        $scheme = strtolower((string)parse_url((string)$this->url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || (string)parse_url((string)$this->url, PHP_URL_HOST) === '') {
            return 'url must be an http or https URL';
        }
        if ($this->readWindowValue !== null && !BrowserRendererContract::isValidWindowValueName($this->readWindowValue)) {
            return 'readWindowValue must be one property name (letters, digits, _ and $, at most '
                . BrowserRendererContract::WINDOW_VALUE_NAME_MAX_LENGTH . ' characters)';
        }
        if ($this->viewportWidth < 320 || $this->viewportWidth > 1920 || $this->viewportHeight < 320) {
            return 'the viewport must be 320 to 1920 px wide and at least 320 px high';
        }
        return null;
    }
}
