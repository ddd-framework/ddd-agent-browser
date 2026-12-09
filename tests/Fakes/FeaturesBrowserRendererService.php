<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

/** A renderer whose `/healthz` names the given features */
class FeaturesBrowserRendererService extends ScriptedSessionBrowserRendererService
{
    /** @var string[] */
    public array $features = [];

    public function getSessionFeatures(): array
    {
        return $this->features;
    }
}
