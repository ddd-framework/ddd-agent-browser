<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Services\Browser\BrowserRendererService;

/** The real renderer service pointed at a local stub: no token, the target address counts as public unless told */
class LocalFetchBrowserRendererService extends BrowserRendererService
{
    public string $stubBaseUrl = '';

    public bool $isEveryAddressPublic = true;

    public function getSessionBaseUrl(): ?string
    {
        return $this->stubBaseUrl;
    }

    public function getCallerToken(): ?string
    {
        return null;
    }

    public function isPublicHttpUrl(string $url): bool
    {
        return $this->isEveryAddressPublic ? (bool)preg_match('~^https?://~i', $url) : parent::isPublicHttpUrl($url);
    }
}
