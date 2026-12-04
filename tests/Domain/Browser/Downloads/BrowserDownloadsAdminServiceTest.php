<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadParameters;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloads;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsAdminService;
use DDD\Infrastructure\Exceptions\ConflictException;
use DDD\Presentation\Api\Admin\Browser\BrowserSessionsControllerTrait;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsAdminService;
use DDD\Tests\Browser\Fakes\Downloads\WiredBrowserDownloadsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** The downloads of the admin screen: stop and resume with their guards, pages of jobs, the endpoints of the trait */
class BrowserDownloadsAdminServiceTest extends TestCase
{
    public function testARunningJobIsStoppedAndAStoppedOneResumedAndQueued(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $adminService = new WiredBrowserDownloadsAdminService($wiredBrowserDownloadsService);
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, new BrowserFileSinkContext(), ['https://www.example.com/a.pdf'], new BrowserDownloadParameters());

        $browserDownload = $adminService->stopDownload($browserDownload);
        self::assertSame(BrowserDownload::STATE_STOPPED, $browserDownload->state);
        self::assertSame(BrowserDownloadsService::STOPPED_BY_ADMINISTRATOR_REASON, $browserDownload->reason);

        $browserDownload = $adminService->resumeDownload($browserDownload);
        self::assertSame(BrowserDownload::STATE_RUNNING, $browserDownload->state);
        self::assertSame([0], $wiredBrowserDownloadsService->queuedWaitSeconds, 'the resumed job is queued at once');
    }

    public function testAJobInTheWrongStateIsAConflict(): void
    {
        $wiredBrowserDownloadsService = new WiredBrowserDownloadsService();
        $adminService = new WiredBrowserDownloadsAdminService($wiredBrowserDownloadsService);
        $browserDownload = $wiredBrowserDownloadsService->createJob(BrowserDownload::KIND_FILES, new BrowserFileSinkContext(), ['https://www.example.com/a.pdf'], new BrowserDownloadParameters());
        try {
            $adminService->resumeDownload($browserDownload);
            self::fail('a running job is not resumed');
        } catch (ConflictException) {
        }
        $browserDownload->state = BrowserDownload::STATE_DONE;
        $this->expectException(ConflictException::class);
        $adminService->stopDownload($browserDownload);
    }

    public function testAPageOfJobsDropsItsProbeRow(): void
    {
        $adminService = new BrowserDownloadsAdminService();
        self::assertSame(50, $adminService->normalizeLimit(0));
        self::assertSame(200, $adminService->normalizeLimit(5000));
        $browserDownloads = new BrowserDownloads();
        foreach ([1, 2, 3] as $browserDownloadId) {
            $browserDownload = BrowserDownload::newInstance();
            $browserDownload->id = $browserDownloadId;
            $browserDownloads->add($browserDownload);
        }
        self::assertTrue($adminService->hasMoreThan($browserDownloads, 2));
        self::assertSame(2, $browserDownloads->count());
        self::assertFalse($adminService->hasMoreThan($browserDownloads, 2));
    }

    public function testTheTraitServesTheDownloadEndpoints(): void
    {
        $methodNames = [];
        foreach ((new ReflectionClass(BrowserSessionsControllerTrait::class))->getMethods() as $reflectionMethod) {
            $methodNames[] = $reflectionMethod->getName();
        }
        foreach (['listBrowserDownloads', 'getBrowserDownload', 'listBrowserDownloadFiles', 'stopBrowserDownload', 'resumeBrowserDownload'] as $methodName) {
            self::assertContains($methodName, $methodNames);
        }
    }
}
