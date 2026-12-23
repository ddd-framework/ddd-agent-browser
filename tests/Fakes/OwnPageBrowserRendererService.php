<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot;
use DDD\Domain\AI\Repo\Argus\Browser\Sessions\ArgusBrowserSessionAnswer;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use LogicException;

/**
 * A renderer service with a fixed stateless and sessions endpoint, the stateless features of a script, and an own-page
 * call that never reaches the wire: each load records the body and headers it would send and reads the scripted answer.
 */
class OwnPageBrowserRendererService extends BrowserRendererService
{
    /** @var string[] The features the stateless deployment names */
    public array $statelessFeatures = [BrowserRendererContract::FEATURE_WINDOW_VALUE, BrowserRendererContract::FEATURE_OWN_PAGE_HOSTS];

    /** @var object|null The renderer's answer to the next own-page call */
    public ?object $scriptedAnswer = null;

    /** @var array<int, array<string, mixed>> The bodies sent, in call order */
    public array $sentBodies = [];

    /** @var array<int, array<string, string>> The headers sent, in call order */
    public array $sentHeaders = [];

    public function getBaseUrl(): ?string
    {
        return 'https://renderer.example.test';
    }

    public function getSessionBaseUrl(): ?string
    {
        return 'https://renderer.example.test';
    }

    public function getCallerToken(): ?string
    {
        return 'caller-token';
    }

    public function getExtraHeaders(): array
    {
        return [];
    }

    public function getStatelessFeatures(): array
    {
        return $this->statelessFeatures;
    }

    protected function loadOwnPageScreenshotCall(ArgusBrowserPageScreenshot $argusBrowserPageScreenshot): void
    {
        $loadPayload = (new \ReflectionMethod($argusBrowserPageScreenshot, 'getLoadPayload'))->invoke($argusBrowserPageScreenshot);
        $this->sentBodies[] = $loadPayload['body'];
        $this->sentHeaders[] = $loadPayload['headers'] ?? [];
        $callResponseData = $this->scriptedAnswer;
        $argusApiOperation = null;
        $argusBrowserPageScreenshot->handleLoadResponse($callResponseData, $argusApiOperation);
    }

    protected function createSessionAnswerCall(): ArgusBrowserSessionAnswer
    {
        throw new LogicException('the renderer was called');
    }
}
