<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Agents;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcome;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeTarget;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadOutcomesService;
use PHPUnit\Framework\TestCase;

/** The outcome a browser download reports for the conversation view: keys, counts, issues, files, notes */
class BrowserDownloadOutcomesTest extends TestCase
{
    public function testAPageSaveNamesItsAddressFilesMissedItemsAndTheRedirect(): void
    {
        $browserDownload = $this->buildDownload(BrowserDownload::KIND_PAGE, BrowserDownload::STATE_DONE);
        $browserDownloadFiles = new BrowserDownloadFiles();
        $storedFile = $this->buildFile(1, BrowserDownloadFile::STATE_STORED, 'web/example.com/page.html', 'html', 'drive/812');
        $browserDownloadFiles->add($storedFile);
        $pendingFile = $this->buildFile(2, BrowserDownloadFile::STATE_SCAN_PENDING, 'web/example.com/logo.png', 'image', null);
        $browserDownloadFiles->add($pendingFile);
        $missingFile = $this->buildFile(3, BrowserDownloadFile::STATE_FAILED, null, 'image', null);
        $missingFile->sourceUrl = 'https://cdn.example.com/hero.jpg?token=secret';
        $missingFile->reason = 'HTTP 404';
        $browserDownloadFiles->add($missingFile);
        $browserDownloadPages = new BrowserDownloadPages();
        $browserDownloadPage = new BrowserDownloadPage();
        $browserDownloadPage->url = 'https://example.com/';
        $browserDownloadPage->finalUrl = 'https://example.com/de/start';
        $browserDownloadPage->state = BrowserDownloadPage::STATE_DONE;
        $browserDownloadPages->add($browserDownloadPage);

        $toolCallOutcome = BrowserDownloadOutcomesService::buildOutcome($browserDownload, $browserDownloadFiles, $browserDownloadPages, 'saveWebPage');

        self::assertSame('web.pageSaved', $toolCallOutcome->actionKey);
        self::assertSame(ToolCallOutcome::STATUS_PARTIAL, $toolCallOutcome->status, 'stored files and a missed one');
        self::assertSame(ToolCallOutcomeTarget::KIND_URL, $toolCallOutcome->target?->kind);
        self::assertSame(2, $toolCallOutcome->findCountOfUnit('files'));
        self::assertSame(1, $toolCallOutcome->findCountOfUnit('pages'));
        self::assertCount(2, $toolCallOutcome->fileReferences?->getElements() ?? []);
        self::assertSame(812, $toolCallOutcome->fileReferences?->getElements()[0]->driveNodeId);
        $issue = $toolCallOutcome->issues?->getElements()[0];
        self::assertSame('NOT_FOUND', $issue?->reasonCode);
        self::assertStringNotContainsString('secret', (string)$issue?->subjectLabel, 'addresses as host and path only');
        $note = $toolCallOutcome->notes?->getElements()[0];
        self::assertSame('web.redirected', $note?->noteKey);
        self::assertArrayHasKey('target', $note?->parameters ?? []);
    }

    public function testAJobThatGoesOnInTheBackgroundIsDoneWithItsJobNote(): void
    {
        $browserDownload = $this->buildDownload(BrowserDownload::KIND_SITE, BrowserDownload::STATE_RUNNING);

        $toolCallOutcome = BrowserDownloadOutcomesService::buildOutcome($browserDownload, new BrowserDownloadFiles(), new BrowserDownloadPages(), 'saveWebSite', 41);

        self::assertSame('web.siteSaved', $toolCallOutcome->actionKey);
        self::assertSame(ToolCallOutcome::STATUS_DONE, $toolCallOutcome->status);
        self::assertSame('web.runsInBackground', $toolCallOutcome->notes?->getElements()[0]->noteKey);
        self::assertSame('41', $toolCallOutcome->notes?->getElements()[0]->parameters['job'] ?? null);
    }

    public function testStatusAndReasonRules(): void
    {
        $stopped = $this->buildDownload(BrowserDownload::KIND_FILES, BrowserDownload::STATE_STOPPED);
        self::assertSame(ToolCallOutcome::STATUS_STOPPED, BrowserDownloadOutcomesService::findStatus($stopped, 3, 0, false));
        $failed = $this->buildDownload(BrowserDownload::KIND_FILES, BrowserDownload::STATE_FAILED);
        self::assertSame(ToolCallOutcome::STATUS_FAILED, BrowserDownloadOutcomesService::findStatus($failed, 3, 0, false));
        $done = $this->buildDownload(BrowserDownload::KIND_FILES, BrowserDownload::STATE_DONE);
        self::assertSame(ToolCallOutcome::STATUS_NOTHING, BrowserDownloadOutcomesService::findStatus($done, 0, 0, false));
        self::assertSame(ToolCallOutcome::STATUS_FAILED, BrowserDownloadOutcomesService::findStatus($done, 0, 2, false));

        self::assertSame('TOO_LARGE', BrowserDownloadOutcomesService::mapReasonCode('the file is too large for the download cap', false));
        self::assertSame('TIMEOUT', BrowserDownloadOutcomesService::mapReasonCode('renderer timed out', false));
        self::assertSame('BLOCKED', BrowserDownloadOutcomesService::mapReasonCode(null, true));
        self::assertSame('NOT_SAVED', BrowserDownloadOutcomesService::mapReasonCode('something odd', false));
        self::assertFalse(BrowserDownloadOutcomesService::isRedirect('https://www.example.com/', 'https://example.com'));
    }

    public function testALogoSearchCarriesItsAttemptKeyAndNoCandidateIsNotFound(): void
    {
        $withoutCandidate = BrowserDownloadOutcomesService::buildOutcomeOfLogoSearch('https://www.example.com/about', 0);
        self::assertSame('logo@example.com', $withoutCandidate->attemptKey);
        self::assertSame(ToolCallOutcome::STATUS_NOTHING, $withoutCandidate->status);
        self::assertSame('NOT_FOUND', $withoutCandidate->issues?->getElements()[0]->reasonCode);

        $downloadOutcome = ToolCallOutcome::of('web.logoSaved');
        $listed = BrowserDownloadOutcomesService::buildOutcomeOfLogoSearch('https://example.com', 3, $downloadOutcome);
        self::assertSame('web.logoCandidatesListed', $listed->actionKey, 'a list saved no logo yet');
        self::assertSame(3, $listed->findCountOfUnit('candidates'));

        $chosen = BrowserDownloadOutcomesService::buildOutcomeOfLogoSearch('https://example.com', 3, ToolCallOutcome::of('web.logoSaved'), true);
        self::assertSame('web.logoSaved', $chosen->actionKey);
        self::assertSame('logo@example.com', $chosen->attemptKey);

        $assetList = BrowserDownloadOutcomesService::buildOutcomeOfAssetList('https://example.com', 0, 0);
        self::assertSame(ToolCallOutcome::STATUS_NOTHING, $assetList->status);
        self::assertSame('web.assetsListed', $assetList->actionKey);
    }

    protected function buildDownload(string $kind, string $state): BrowserDownload
    {
        $browserDownload = new BrowserDownload();
        $browserDownload->id = 7;
        $browserDownload->kind = $kind;
        $browserDownload->state = $state;
        $browserDownload->startUrl = 'https://example.com/?utm_source=x';
        return $browserDownload;
    }

    protected function buildFile(int $id, string $state, ?string $drivePath, string $role, ?string $driveReference): BrowserDownloadFile
    {
        $browserDownloadFile = new BrowserDownloadFile();
        $browserDownloadFile->id = $id;
        $browserDownloadFile->browserDownloadId = 7;
        $browserDownloadFile->state = $state;
        $browserDownloadFile->drivePath = $drivePath;
        $browserDownloadFile->role = $role;
        $browserDownloadFile->sizeBytes = 1200;
        $browserDownloadFile->contentType = 'image/png';
        $browserDownloadFile->getOrigins()->driveReference = $driveReference;
        return $browserDownloadFile;
    }
}
