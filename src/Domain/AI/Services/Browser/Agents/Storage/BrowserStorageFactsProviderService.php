<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents\Storage;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Storage\AgentStoragePlace;
use DDD\Domain\AI\Entities\Storage\AgentStoragePlaces;
use DDD\Domain\AI\Services\Browser\BrowserFileSinksService;
use DDD\Domain\AI\Services\Storage\AgentStorageFactsProvider;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The browser's place for the agent's knowledge of its storage (`describeStorage` of ddd-agents): the web root folder
 * of `AI.Browser.downloads.rootFolder` ({@see BrowserFileSinksService::getWebRootFolder()}, `web` by default, `.agent/web`
 * for a hidden system folder), where every tool that takes files from a site stores them (`<web root>/<domain>/`). The
 * folder is one of the own drive: its lifetime, scan and visibility are the drive's place of that path
 * ({@see AgentStoragePlace::$lifetimeFromDrivePath}), stated by the drive, never here. Nothing without a file sink.
 */
class BrowserStorageFactsProviderService extends Service implements AgentStorageFactsProvider
{
    /** @var string The system of the place */
    public const string SYSTEM = 'Web downloads (browser and download tools)';

    /** @var string How to fetch from websites without filling the drive */
    public const string FETCH_ONLY_WHAT_IS_NEEDED_NOTE = 'List before you save (browserListAssets, browserFindLogo) and save only what the task needs: one logo or file, never a whole page or site for it. What must stay goes into its record or is moved to a lasting folder.';

    public function findStoragePlaces(?AgentToolCallProvenance $callProvenance): AgentStoragePlaces
    {
        $agentStoragePlaces = new AgentStoragePlaces();
        $browserFileSinksService = $this->getBrowserFileSinksService();
        if (!$browserFileSinksService->hasFileSink()) {
            return $agentStoragePlaces;
        }
        $webRootFolder = $browserFileSinksService->getWebRootFolder() . '/';
        $webDownloadsPlace = new AgentStoragePlace();
        $webDownloadsPlace->system = static::SYSTEM;
        $webDownloadsPlace->location = $webRootFolder . '<domain>/';
        $webDownloadsPlace->holds = 'everything taken from a site: saved pages (pages/<slug>/), snapshots, pictures and files (assets/, files/), the logo';
        $webDownloadsPlace->drivePathPrefix = $webRootFolder;
        $webDownloadsPlace->lifetimeFromDrivePath = $webRootFolder;
        $webDownloadsPlace->note = static::FETCH_ONLY_WHAT_IS_NEEDED_NOTE;
        $agentStoragePlaces->add($webDownloadsPlace);
        return $agentStoragePlaces;
    }

    protected function getBrowserFileSinksService(): BrowserFileSinksService
    {
        /** @var BrowserFileSinksService $browserFileSinksService */
        $browserFileSinksService = DDDService::instance()->getService(BrowserFileSinksService::class);
        return $browserFileSinksService;
    }
}
