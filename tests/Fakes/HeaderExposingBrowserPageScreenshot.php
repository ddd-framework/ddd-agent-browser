<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot;

/** The package's page screenshot call with its request headers readable */
class HeaderExposingBrowserPageScreenshot extends ArgusBrowserPageScreenshot
{
    /**
     * @return array<string, string>
     */
    public function findRequestHeaders(): array
    {
        return $this->buildRequestHeaders();
    }
}
