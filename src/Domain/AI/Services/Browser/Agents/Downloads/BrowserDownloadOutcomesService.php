<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcome;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeFileReference;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeIssue;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeTarget;
use DDD\Domain\AI\Entities\Conversations\Messages\Outcomes\ToolCallOutcomeText;
use DDD\Infrastructure\Services\Service;

/**
 * The outcome of a browser tool call for the conversation view (ddd-agents `ToolCallOutcome`): keys only, the
 * model's text is unchanged. A download names its start address, the files and pages it stored, one issue per page or
 * file it did not store (NOT_FOUND, BLOCKED, TOO_LARGE, TIMEOUT, REFUSED, NOT_SAVED), a redirect of its first page
 * (`web.redirected`), its stored files and, when it went on in a background job, the note `web.runsInBackground`.
 * A logo search carries the attempt key `logo@<host>`, so the view groups the tries across tools.
 */
class BrowserDownloadOutcomesService extends Service
{
    /** @var array<string, string> The action key of each storing tool */
    public const array ACTION_KEYS_BY_TOOL = [
        'saveWebPage' => 'web.pageSaved',
        'saveWebSite' => 'web.siteSaved',
        'saveWebFile' => 'web.filesSaved',
        'browserSaveAssets' => 'web.assetsSaved',
        'browserSavePageSnapshot' => 'web.snapshotSaved',
        'browserFindLogo' => 'web.logoSaved',
        'browserClick' => 'web.clickDownloadSaved',
        'browserExportAssets' => 'web.assetsExported',
        'getWebDownload' => 'web.downloadChecked',
    ];

    /** @var string The action key of a tool not in {@see ACTION_KEYS_BY_TOOL} */
    public const string DEFAULT_ACTION_KEY = 'web.saved';

    public const string ACTION_LOGO_CANDIDATES_LISTED = 'web.logoCandidatesListed';
    public const string ACTION_ASSETS_LISTED = 'web.assetsListed';
    public const string ACTION_PICTURES_LISTED = 'web.picturesListed';

    public const string NOTE_REDIRECTED = 'web.redirected';
    public const string NOTE_RUNS_IN_BACKGROUND = 'web.runsInBackground';

    public const string REASON_NOT_FOUND = 'NOT_FOUND';
    public const string REASON_BLOCKED = 'BLOCKED';
    public const string REASON_TOO_LARGE = 'TOO_LARGE';
    public const string REASON_TIMEOUT = 'TIMEOUT';
    public const string REASON_REFUSED = 'REFUSED';
    public const string REASON_NOT_SAVED = 'NOT_SAVED';

    /** @var int The most files and pages one outcome reads */
    public const int MAX_ROWS_READ = 2000;

    public static function buildOutcome(
        BrowserDownload $browserDownload,
        BrowserDownloadFiles $browserDownloadFiles,
        BrowserDownloadPages $browserDownloadPages,
        string $toolName,
        ?int $agentBackgroundJobId = null
    ): ToolCallOutcome {
        $startUrl = $browserDownload->startUrl;
        $toolCallOutcome = ToolCallOutcome::of(
            static::ACTION_KEYS_BY_TOOL[$toolName] ?? static::DEFAULT_ACTION_KEY,
            ToolCallOutcome::STATUS_DONE,
            $startUrl !== null && $startUrl !== '' ? ToolCallOutcomeTarget::url($startUrl) : null
        );
        $storedFileCount = 0;
        $unsavedCount = 0;
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            if (in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)) {
                $storedFileCount++;
                $toolCallOutcomeFileReference = ToolCallOutcomeFileReference::of(
                    (string)$browserDownloadFile->drivePath,
                    $browserDownloadFile->role,
                    $browserDownloadFile->sizeBytes,
                    $browserDownloadFile->contentType,
                    BrowserDownloadConversationFilesService::parseDriveNodeId($browserDownloadFile->getDriveReference())
                );
                $toolCallOutcome->addFileReference($toolCallOutcomeFileReference);
                continue;
            }
            if (in_array($browserDownloadFile->state, [BrowserDownloadFile::STATE_FAILED, BrowserDownloadFile::STATE_QUARANTINED], true)) {
                $unsavedCount++;
                $toolCallOutcome->addIssue(
                    $browserDownloadFile->role,
                    $browserDownloadFile->sourceUrl !== null ? ToolCallOutcomeText::shortenAddress($browserDownloadFile->sourceUrl) : $browserDownloadFile->name,
                    static::mapReasonCode($browserDownloadFile->reason, $browserDownloadFile->state === BrowserDownloadFile::STATE_QUARANTINED),
                    ToolCallOutcomeIssue::SEVERITY_WARNING
                );
            }
        }
        $donePageCount = 0;
        $firstPage = null;
        foreach ($browserDownloadPages->getElements() as $browserDownloadPage) {
            $firstPage ??= $browserDownloadPage;
            if ($browserDownloadPage->state === BrowserDownloadPage::STATE_DONE) {
                $donePageCount++;
                continue;
            }
            if ($browserDownloadPage->state === BrowserDownloadPage::STATE_FAILED) {
                $unsavedCount++;
                $toolCallOutcome->addIssue(
                    'page',
                    $browserDownloadPage->url !== null ? ToolCallOutcomeText::shortenAddress($browserDownloadPage->url) : null,
                    $browserDownloadPage->statusCode === 404 || $browserDownloadPage->statusCode === 410
                        ? static::REASON_NOT_FOUND
                        : static::mapReasonCode($browserDownloadPage->reason, false),
                    ToolCallOutcomeIssue::SEVERITY_WARNING
                );
            }
        }
        $toolCallOutcome->addCount('files', $storedFileCount);
        if ($browserDownloadPages->count() > 0) {
            $toolCallOutcome->addCount('pages', $donePageCount);
        }
        if ($firstPage !== null && static::isRedirect($firstPage->url, $firstPage->finalUrl)) {
            $toolCallOutcome->addNote(static::NOTE_REDIRECTED, ['target' => (string)ToolCallOutcomeText::shortenAddress($firstPage->finalUrl)]);
        }
        $isRunning = $browserDownload->isRunning();
        if ($isRunning && $agentBackgroundJobId !== null) {
            $toolCallOutcome->addNote(static::NOTE_RUNS_IN_BACKGROUND, ['job' => (string)$agentBackgroundJobId]);
        }
        $toolCallOutcome->setStatus(static::findStatus($browserDownload, $storedFileCount + $donePageCount, $unsavedCount, $isRunning));
        return $toolCallOutcome;
    }

    /**
     * DONE: stored and nothing missed (or still running); PARTIAL: stored and missed; FAILED: the job failed or
     * nothing stored but something missed; STOPPED: stopped or stalled; NOTHING: finished without anything stored.
     */
    public static function findStatus(BrowserDownload $browserDownload, int $storedCount, int $unsavedCount, bool $isRunning): string
    {
        return match (true) {
            $browserDownload->state === BrowserDownload::STATE_FAILED => ToolCallOutcome::STATUS_FAILED,
            in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true) => ToolCallOutcome::STATUS_STOPPED,
            $storedCount > 0 && $unsavedCount > 0 => ToolCallOutcome::STATUS_PARTIAL,
            $storedCount > 0, $isRunning => ToolCallOutcome::STATUS_DONE,
            $unsavedCount > 0 => ToolCallOutcome::STATUS_FAILED,
            default => ToolCallOutcome::STATUS_NOTHING,
        };
    }

    /** The status of a call that stored `$storedCount` items and left out `$unsavedCount` */
    public static function findStatusOfCounts(int $storedCount, int $unsavedCount): string
    {
        return match (true) {
            $storedCount > 0 && $unsavedCount > 0 => ToolCallOutcome::STATUS_PARTIAL,
            $storedCount > 0 => ToolCallOutcome::STATUS_DONE,
            $unsavedCount > 0 => ToolCallOutcome::STATUS_FAILED,
            default => ToolCallOutcome::STATUS_NOTHING,
        };
    }

    /** The reason code of a page or file not stored, read from its stored reason text */
    public static function mapReasonCode(?string $reason, bool $isQuarantined): string
    {
        if ($isQuarantined) {
            return static::REASON_BLOCKED;
        }
        $reason = mb_strtolower((string)$reason);
        return match (true) {
            $reason === '' => static::REASON_NOT_SAVED,
            (bool)preg_match('~\b(404|410)\b|not found|gone~', $reason) => static::REASON_NOT_FOUND,
            (bool)preg_match('~too large|too big|size limit|above the limit|exceeds~', $reason) => static::REASON_TOO_LARGE,
            (bool)preg_match('~time ?out|timed out~', $reason) => static::REASON_TIMEOUT,
            (bool)preg_match('~blocked|quarantin|infected|malware|type policy|bot challenge|\b403\b|forbidden~', $reason) => static::REASON_BLOCKED,
            (bool)preg_match('~refused|not allowed|consent~', $reason) => static::REASON_REFUSED,
            default => static::REASON_NOT_SAVED,
        };
    }

    /** Whether a page ended on another address than asked (a trailing slash or `www.` alone is no redirect) */
    public static function isRedirect(?string $url, ?string $finalUrl): bool
    {
        if ($url === null || $finalUrl === null || $finalUrl === '') {
            return false;
        }
        $normalize = static fn(string $address): string => rtrim((string)preg_replace('~^(https?://)www\.~i', '$1', mb_strtolower(trim($address))), '/');
        return $normalize($url) !== $normalize($finalUrl);
    }

    /** `browserListAssets`: the page and how many assets it listed */
    public static function buildOutcomeOfAssetList(?string $pageUrl, int $shownCount, ?int $totalCount): ToolCallOutcome
    {
        $toolCallOutcome = ToolCallOutcome::of(
            static::ACTION_ASSETS_LISTED,
            $shownCount > 0 ? ToolCallOutcome::STATUS_DONE : ToolCallOutcome::STATUS_NOTHING,
            $pageUrl !== null && $pageUrl !== '' ? ToolCallOutcomeTarget::url($pageUrl) : null
        );
        $toolCallOutcome->addCount('assets', $totalCount ?? $shownCount);
        return $toolCallOutcome;
    }

    /** `browserListPictures`: one page of the picture list (count `pictures` = the matching lines) */
    public static function buildOutcomeOfPictureList(?string $pageUrl, int $shownCount, int $matchingCount): ToolCallOutcome
    {
        $toolCallOutcome = ToolCallOutcome::of(
            static::ACTION_PICTURES_LISTED,
            $shownCount > 0 ? ToolCallOutcome::STATUS_DONE : ToolCallOutcome::STATUS_NOTHING,
            $pageUrl !== null && $pageUrl !== '' ? ToolCallOutcomeTarget::url($pageUrl) : null
        );
        $toolCallOutcome->addCount('pictures', $matchingCount);
        return $toolCallOutcome;
    }

    /** `browserFindLogo`: a search of the logo of a host (attempt key `logo@<host>`); without candidates NOT_FOUND */
    public static function buildOutcomeOfLogoSearch(?string $pageUrl, int $candidateCount, ?ToolCallOutcome $downloadOutcome = null, bool $isCandidateChosen = false): ToolCallOutcome
    {
        $target = $pageUrl !== null && $pageUrl !== '' ? ToolCallOutcomeTarget::url($pageUrl) : null;
        if ($downloadOutcome !== null) {
            $toolCallOutcome = $downloadOutcome;
            if (!$isCandidateChosen) {
                // a list stores only the contact sheet: no logo is saved yet
                $toolCallOutcome->actionKey = static::ACTION_LOGO_CANDIDATES_LISTED;
            }
            $toolCallOutcome->target ??= $target;
        } else {
            $toolCallOutcome = ToolCallOutcome::of(static::ACTION_LOGO_CANDIDATES_LISTED, ToolCallOutcome::STATUS_NOTHING, $target);
            if ($candidateCount === 0) {
                $toolCallOutcome->addIssue('logo', $pageUrl !== null ? ToolCallOutcomeText::shortenAddress($pageUrl) : null, static::REASON_NOT_FOUND, ToolCallOutcomeIssue::SEVERITY_WARNING);
            }
        }
        $toolCallOutcome->addCount('candidates', $candidateCount);
        if ($pageUrl !== null && $pageUrl !== '') {
            $toolCallOutcome->setAttemptKey(ToolCallOutcome::buildAttemptKey('logo', $pageUrl));
        }
        return $toolCallOutcome;
    }


}
