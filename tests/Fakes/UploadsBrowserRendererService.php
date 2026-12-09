<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;

/** A scripted renderer whose host setting `allowFileUploads` and `/healthz` features a test sets */
class UploadsBrowserRendererService extends ScriptedBrowserRendererService
{
    public bool $uploadsAllowed = true;

    /** @var string[] */
    public array $features = [BrowserRendererContract::FEATURE_FILE_UPLOADS];

    public function allowsFileUploads(): bool
    {
        return $this->uploadsAllowed;
    }

    public function getSessionFeatures(): array
    {
        return $this->features;
    }
}
