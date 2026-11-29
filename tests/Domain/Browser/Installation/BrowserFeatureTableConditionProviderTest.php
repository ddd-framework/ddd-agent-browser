<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Installation;

use DDD\Domain\AI\Entities\Browser\BrowserAISkill;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionEvent;
use DDD\Domain\AI\Services\Installation\AgentFeatureTableConditionProvider;
use DDD\Modules\AgentBrowser\AgentBrowserModule;
use DDD\Tests\Browser\Fakes\SwitchableBrowserFeatureTableConditionProviderService;
use PHPUnit\Framework\TestCase;

/**
 * The session tables are required by app:agent:check-installation of ddd-agents only while sessions are switched on,
 * the download tables only while the skill Agent.Web.Downloads is bound
 */
class BrowserFeatureTableConditionProviderTest extends TestCase
{
    public function testTheSessionTablesAreNotRequiredWhileSessionsAreOff(): void
    {
        $providerService = new SwitchableBrowserFeatureTableConditionProviderService();
        $agentFeatureTableConditions = $providerService->getFeatureTableConditions();

        self::assertStringContainsString('switched off', (string)$agentFeatureTableConditions->findReasonTableIsNotRequired(BrowserSession::class, []));
        self::assertStringContainsString('switched off', (string)$agentFeatureTableConditions->findReasonTableIsNotRequired(BrowserSessionEvent::class, []));
    }

    public function testTheSessionTablesAreRequiredWhileSessionsAreOn(): void
    {
        $providerService = new SwitchableBrowserFeatureTableConditionProviderService();
        $providerService->sessionsEnabled = true;
        $agentFeatureTableConditions = $providerService->getFeatureTableConditions();

        self::assertNull($agentFeatureTableConditions->findReasonTableIsNotRequired(BrowserSession::class, []));
        self::assertNull($agentFeatureTableConditions->findReasonTableIsNotRequired(BrowserSessionEvent::class, []));
    }

    public function testTheDownloadTablesAreRequiredOnlyWhileTheDownloadsSkillIsBound(): void
    {
        $agentFeatureTableConditions = (new SwitchableBrowserFeatureTableConditionProviderService())->getFeatureTableConditions();

        foreach ([BrowserDownload::class, BrowserDownloadPage::class, BrowserDownloadFile::class] as $entityClassName) {
            self::assertNotNull($agentFeatureTableConditions->findReasonTableIsNotRequired($entityClassName, []), $entityClassName . ' without the skill');
            self::assertNull($agentFeatureTableConditions->findReasonTableIsNotRequired($entityClassName, [BrowserAISkill::AGENT_WEB_DOWNLOADS]), $entityClassName . ' with the skill');
        }
    }

    public function testTheProviderRegistersOnlyBesideTheTableConditionPort(): void
    {
        self::assertInstanceOf(AgentFeatureTableConditionProvider::class, new SwitchableBrowserFeatureTableConditionProviderService());
        self::assertSame(
            AgentFeatureTableConditionProvider::class,
            AgentBrowserModule::getNamespacesRequiringClasses()['DDD\\Domain\\AI\\Services\\Browser\\Installation\\']
        );
    }
}
