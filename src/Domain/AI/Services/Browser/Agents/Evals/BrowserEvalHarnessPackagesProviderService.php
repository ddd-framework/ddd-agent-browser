<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents\Evals;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Eval\AgentEvalHarnessPackagesProvider;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Presentation\Mcp\Client\Browser\Evals\BrowserEvalHarnessMCPPackage;

/**
 * The browser module's harness-only tools for ddd-agents' evaluation harness (`checkEvalPicturePageDrift`): offered to
 * the harness when the session renderer names `pictureContext`. Registered only beside a ddd-agents with
 * {@see AgentEvalHarnessPackagesProvider} ({@see \DDD\Modules\AgentBrowser\AgentBrowserModule::EVAL_HARNESS_PACKAGES_PROVIDER_CLASS}).
 */
class BrowserEvalHarnessPackagesProviderService extends Service implements AgentEvalHarnessPackagesProvider
{
    public function findHarnessPackageClasses(): array
    {
        /** @var BrowserRendererService $browserRendererService */
        $browserRendererService = DDDService::instance()->getService(BrowserRendererService::class);
        return $browserRendererService->hasSessionFeature(BrowserRendererContract::FEATURE_PICTURE_CONTEXT) ? [BrowserEvalHarnessMCPPackage::class] : [];
    }
}
