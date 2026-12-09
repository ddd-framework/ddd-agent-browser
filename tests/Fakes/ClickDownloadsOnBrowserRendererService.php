<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

/** A scripted renderer in a host that switched click downloads on (`AI.Browser.downloads.acceptClickDownloads`) */
class ClickDownloadsOnBrowserRendererService extends ScriptedSessionBrowserRendererService
{
    public function acceptsClickDownloads(): bool
    {
        return true;
    }
}
