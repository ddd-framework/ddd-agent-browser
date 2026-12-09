<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Storage;

use DDD\Domain\AI\Entities\Storage\AgentStoragePlace;
use DDD\Domain\AI\Entities\Storage\AgentStoragePlaces;
use DDD\Domain\AI\Services\Browser\Agents\Storage\BrowserStorageFactsProviderService;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Tests\Browser\Fakes\ConfiguredRootBrowserFileSinksService;
use DDD\Tests\Browser\Fakes\Downloads\RecordingDownloadFileSink;
use PHPUnit\Framework\TestCase;

/**
 * The browser states its web download folder for `describeStorage`: `<web root>/<domain>/` from
 * `AI.Browser.downloads.rootFolder`, living as the own drive keeps that folder (the drive states the lifetime), with the
 * rule to list first and save only what the task needs; nothing without a file sink.
 */
class BrowserStorageFactsProviderTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists('DDD\\Domain\\AI\\Services\\Storage\\AgentStorageFactsProvider')) {
            self::markTestSkipped('ddd-agents before 0.45.0 has no storage facts port');
        }
    }

    public function testTheWebRootIsADrivePlaceWhoseLifetimeTheDriveStates(): void
    {
        $agentStoragePlaces = $this->buildProvider('.agent/web', true)->findStoragePlaces(null);
        self::assertSame(1, $agentStoragePlaces->count());
        $webDownloadsPlace = $agentStoragePlaces->first();
        self::assertSame('.agent/web/<domain>/', $webDownloadsPlace->location);
        self::assertSame('.agent/web/', $webDownloadsPlace->drivePathPrefix);
        self::assertSame('.agent/web/', $webDownloadsPlace->lifetimeFromDrivePath);
        self::assertStringContainsString('browserFindLogo', (string)$webDownloadsPlace->note);

        // beside the drive's `.agent/` system folder it takes that folder's lifetime
        $agentFolderPlace = new AgentStoragePlace();
        $agentFolderPlace->system = 'Own drive';
        $agentFolderPlace->location = '.agent/';
        $agentFolderPlace->drivePathPrefix = '.agent/';
        $agentFolderPlace->lifetimeDays = 30;
        $agentFolderPlace->lifetime = '30 days after its last change';
        $agentFolderPlace->isHidden = true;
        $withDrivePlaces = new AgentStoragePlaces();
        $withDrivePlaces->add($agentFolderPlace);
        $withDrivePlaces->add($webDownloadsPlace);
        $withDrivePlaces->resolveLifetimesFromDrivePaths();
        self::assertSame(
            'Stored under .agent/web/acme.de/: lives 30 days after its last change, hidden from people\'s file lists.',
            $withDrivePlaces->findPlaceOfDrivePath('.agent/web/acme.de')->describeStoredUnder('.agent/web/acme.de')
        );
    }

    public function testTheDefaultRootAndNoPlaceWithoutAFileSink(): void
    {
        self::assertSame('web/<domain>/', $this->buildProvider(null, true)->findStoragePlaces(null)->first()->location);
        self::assertSame(0, $this->buildProvider('.agent/web', false)->findStoragePlaces(null)->count());
    }

    protected function buildProvider(?string $configuredRootFolder, bool $hasFileSink): BrowserStorageFactsProviderService
    {
        $browserFileSinksService = new ConfiguredRootBrowserFileSinksService($configuredRootFolder);
        $browserFileSinksService->setFileSinks($hasFileSink ? [new RecordingDownloadFileSink()] : []);
        return new class ($browserFileSinksService) extends BrowserStorageFactsProviderService {
            public function __construct(public BrowserFileSinksService $fixedBrowserFileSinksService)
            {
            }

            protected function getBrowserFileSinksService(): BrowserFileSinksService
            {
                return $this->fixedBrowserFileSinksService;
            }
        };
    }
}
