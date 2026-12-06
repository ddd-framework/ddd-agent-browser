<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Domain\AI\Entities\MCPPackages\ToolResultUntrustedSegments;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadWorkService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;

/**
 * The markdown answers of the download tools: per page its exact folder, manifest and text paths, title, status, counts
 * and bytes per role, the largest pictures (path, size, alt text, source), what failed with its reason; for a running
 * job the id, the progress and the folders of the pages saved so far. Every string of the page stands in untrusted
 * marks; foreign pictures carry their source. Facts only: the platform's guidance on the paths and on foreign content
 * ({@see buildGuidanceLines()}) goes beside the result as the platform note, outside what the injection screening reads.
 */
class BrowserDownloadAnswersService extends Service
{
    public const string UNTRUSTED_SOURCE = 'web page';

    /** @var int The largest pictures one page answer names */
    public const int LISTED_PICTURES = 6;

    /** @var int The saved pages a progress answer or an end report names with their folders (a site lists all in site.json) */
    public const int LISTED_SAVED_PAGES = 10;

    /**
     * @var string Guidance beside the result: page folders are slugs of the whole address path, so a path built from the
     *      address misses (a page under /de-de/funktionen is saved in pages/de-de-funktionen/)
     */
    public const string EXACT_PATHS_SENTENCE = 'Use the folder and file paths exactly as this result names them: a page folder is a slug of the whole address path (for /de-de/funktionen it is pages/de-de-funktionen/), so a path built from the address is not found. getWebDownload with the download names them again.';

    /** @var int The failure lines one answer names */
    public const int LISTED_FAILURES = 12;

    /** @var string The sentence on files whose malware scan still runs (`%d` = their count, `%s` = the job's key: a job done within the call names it nowhere else) */
    public const string SCAN_PENDING_SENTENCE = 'The malware scan of %d stored file(s) is still running: they stay locked until it is clean. Tell the operator; getWebDownload with download %s shows the current state.';

    /** @var string The heading of the stored files too large for the malware scan */
    public const string LOCKED_HEADING = 'Stored but locked (too large for the malware scan; nobody can read them until a scan with a higher limit releases them):';

    /** @var string The sentence of a running job without a background job text of ddd-agents */
    public const string RUNNING_SENTENCE = 'It runs on in the background; the conversation is told when it ends (also when it stalls). Ask again with getWebDownload, or stop it.';

    /**
     * @var string Where the saved paths are: in the own drive, which the shell sees as `/workspace` while its start folder
     *      is `work/<conversation>/` (a small file saved within the call was searched relative to the start folder and
     *      not found)
     */
    public const string PATHS_SENTENCE = 'The paths are in the own drive: readDocument and viewImages take them as they are; in the shell write /workspace/<path> (the shell starts in work/<conversation>/, where the bare path is not found).';

    public const string FOREIGN_NOTE = 'Third-party content: the pictures and logos belong to the site (source in each line and in manifest.json). Ask the operator before any of them goes into the media library, a campaign or a shared space.';

    /**
     * The answer of a page job: each page, or the progress while it runs or after it was stopped.
     * @param string|null $backgroundJobText ddd-agents' sentence of the background job the job runs on as
     *        (`AgentBackgroundJob::buildDetachedAnswerText()`); it replaces {@see RUNNING_SENTENCE}
     */
    public function buildPagesAnswer(BrowserDownload $browserDownload, ?string $backgroundJobText = null): string
    {
        if (!$browserDownload->isFinished()) {
            return $this->buildProgressAnswer($browserDownload, $backgroundJobText);
        }
        $lines = [];
        $browserDownloadFilesService = $this->getBrowserDownloadFilesService();
        foreach ($this->getBrowserDownloadPagesService()->findPagesOfDownload((int)$browserDownload->id, 20)->getElements() as $browserDownloadPage) {
            $lines[] = $this->buildPageLines($browserDownloadPage, $browserDownloadFilesService->findFiles((int)$browserDownload->id, (int)$browserDownloadPage->id));
        }
        $scanPendingLine = $this->buildScanPendingLine($browserDownload);
        if ($scanPendingLine !== null) {
            $lines[] = $scanPendingLine;
        }
        return $this->capAnswer(implode("\n\n", $lines));
    }

    /**
     * The answer of a site job when it starts (or ends within the call, or was stopped at the end of the window)
     * @param string|null $backgroundJobText see {@see buildPagesAnswer()}
     */
    public function buildSiteAnswer(BrowserDownload $browserDownload, ?string $backgroundJobText = null): string
    {
        $lines = [$this->buildStateLine($browserDownload)];
        $lines[] = 'Folder: ' . $browserDownload->folderPath . ' (pages under pages/<slug>/, every file of the site once under assets/; site.json lists the pages when the job ends).';
        if ($browserDownload->isRunning()) {
            $lines[] = $backgroundJobText ?? 'The job runs on in the background; the conversation is told when it ends (also when it stalls). Progress: getWebDownload with download ' . $browserDownload->getPublicKey() . '.';
        }
        array_push($lines, ...$this->buildStoppedLines($browserDownload));
        array_push($lines, ...$this->buildSavedPageLines($browserDownload));
        return $this->capAnswer(implode("\n", $lines));
    }

    /**
     * The answer of a file job: each file, or the progress while it runs or after it was stopped
     * @param string|null $backgroundJobText see {@see buildPagesAnswer()}
     */
    public function buildFilesAnswer(BrowserDownload $browserDownload, ?string $backgroundJobText = null): string
    {
        if (!$browserDownload->isFinished()) {
            return $this->buildProgressAnswer($browserDownload, $backgroundJobText);
        }
        $lines = ['Saved files (third-party content, never run):'];
        foreach ($this->getBrowserDownloadFilesService()->findFiles((int)$browserDownload->id, null, 40)->getElements() as $browserDownloadFile) {
            $lines[] = $this->buildFileLine($browserDownloadFile);
        }
        $scanPendingLine = $this->buildScanPendingLine($browserDownload);
        if ($scanPendingLine !== null) {
            $lines[] = $scanPendingLine;
        }
        return $this->capAnswer(implode("\n", $lines));
    }

    /**
     * State and progress of a job, the failures with their reasons and the site list
     * @param string|null $backgroundJobText see {@see buildPagesAnswer()}
     */
    public function buildProgressAnswer(BrowserDownload $browserDownload, ?string $backgroundJobText = null): string
    {
        $lines = [$this->buildStateLine($browserDownload)];
        if ($browserDownload->isRunning()) {
            $lines[] = $backgroundJobText ?? static::RUNNING_SENTENCE;
        }
        if ($browserDownload->reason !== null) {
            $lines[] = 'Reason: ' . $browserDownload->reason;
        }
        array_push($lines, ...$this->buildStoppedLines($browserDownload, false));
        $scanPendingLine = $this->buildScanPendingLine($browserDownload);
        if ($scanPendingLine !== null) {
            $lines[] = $scanPendingLine;
        }
        $failureLines = $this->buildFailureLines((int)$browserDownload->id);
        if ($failureLines !== []) {
            $lines[] = 'Not saved:';
            array_push($lines, ...$failureLines);
        }
        $lockedLines = $this->buildLockedLines((int)$browserDownload->id);
        if ($lockedLines !== []) {
            $lines[] = static::LOCKED_HEADING;
            array_push($lines, ...$lockedLines);
        }
        array_push($lines, ...$this->buildSavedPageLines($browserDownload));
        return $this->capAnswer(implode("\n", $lines));
    }

    /**
     * The platform's guidance on a download answer, for the platform note beside the result (never inside it): where the
     * paths are, that they are used as named, and (pages and sites) that the pictures belong to the site
     * @return string[]
     */
    public function buildGuidanceLines(BrowserDownload $browserDownload): array
    {
        $guidanceLines = [static::PATHS_SENTENCE];
        if ($browserDownload->kind !== BrowserDownload::KIND_FILES) {
            $guidanceLines[] = static::EXACT_PATHS_SENTENCE;
            $guidanceLines[] = static::FOREIGN_NOTE;
        }
        return $guidanceLines;
    }

    /**
     * The saved pages of a job (done or repeated, so their manifest is written) with their exact folder and manifest, at
     * most {@see LISTED_SAVED_PAGES}; for a finished site job first the path of site.json, which lists them all
     * @return string[]
     */
    public function buildSavedPageLines(BrowserDownload $browserDownload): array
    {
        if ($browserDownload->kind === BrowserDownload::KIND_FILES || $browserDownload->id === null) {
            return [];
        }
        $lines = [];
        if ($browserDownload->kind === BrowserDownload::KIND_SITE && $browserDownload->isFinished()) {
            $lines[] = 'Pages and their folders: ' . $this->buildSiteListPath($browserDownload);
        }
        $savedPageLines = [];
        $browserDownloadFilesService = $this->getBrowserDownloadFilesService();
        foreach ($this->findSavedPages($browserDownload)->getElements() as $browserDownloadPage) {
            if (count($savedPageLines) >= static::LISTED_SAVED_PAGES) {
                $savedPageLines[] = '- … (' . ($browserDownload->kind === BrowserDownload::KIND_SITE ? 'every page in ' . $this->buildSiteListPath($browserDownload) : 'more pages') . ')';
                break;
            }
            $pageFolderPath = $this->findPageFolderPath($browserDownloadPage, $browserDownloadFilesService->findFiles((int)$browserDownload->id, (int)$browserDownloadPage->id));
            if ($pageFolderPath === null) {
                continue;
            }
            $savedPageLines[] = '- ' . ($browserDownloadPage->finalUrl ?? $browserDownloadPage->url) . ': folder ' . $pageFolderPath
                . '/, manifest ' . static::buildManifestPathOfFolder($pageFolderPath);
        }
        if ($savedPageLines !== []) {
            $lines[] = 'Saved pages:';
            array_push($lines, ...$savedPageLines);
        }
        return $lines;
    }

    /**
     * The exact folders of the saved pages of a job (done or repeated), at most {@see LISTED_SAVED_PAGES}
     * @return string[]
     */
    public function findSavedPageFolderPaths(BrowserDownload $browserDownload): array
    {
        if ($browserDownload->kind === BrowserDownload::KIND_FILES || $browserDownload->id === null) {
            return [];
        }
        $pageFolderPaths = [];
        $browserDownloadFilesService = $this->getBrowserDownloadFilesService();
        foreach ($this->findSavedPages($browserDownload)->getElements() as $browserDownloadPage) {
            if (count($pageFolderPaths) >= static::LISTED_SAVED_PAGES) {
                break;
            }
            $pageFolderPath = $this->findPageFolderPath($browserDownloadPage, $browserDownloadFilesService->findFiles((int)$browserDownload->id, (int)$browserDownloadPage->id));
            if ($pageFolderPath !== null) {
                $pageFolderPaths[] = $pageFolderPath;
            }
        }
        return $pageFolderPaths;
    }

    /** The pages of a job whose manifest is written (done or repeated), in the order they were found */
    public function findSavedPages(BrowserDownload $browserDownload): BrowserDownloadPages
    {
        $savedPages = new BrowserDownloadPages();
        foreach ($this->getBrowserDownloadPagesService()->findPagesOfDownload((int)$browserDownload->id)->getElements() as $browserDownloadPage) {
            if (in_array($browserDownloadPage->state, [BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_REPEATED], true)) {
                $savedPages->add($browserDownloadPage);
            }
        }
        return $savedPages;
    }

    /**
     * The folder the drive holds a page's files in: the folder of a stored file of the page folder (page.md, page.html,
     * a screenshot) as the sink answered its path, else the folder the job asked for; null when the page has none
     */
    public function findPageFolderPath(BrowserDownloadPage $browserDownloadPage, BrowserDownloadFiles $browserDownloadFiles): ?string
    {
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            if (
                $browserDownloadFile->drivePath !== null
                && in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)
                && in_array($browserDownloadFile->role, [BrowserCaptureFile::ROLE_HTML, BrowserCaptureFile::ROLE_SCREENSHOT, 'text'], true)
                && str_contains($browserDownloadFile->drivePath, '/')
            ) {
                return substr($browserDownloadFile->drivePath, 0, (int)strrpos($browserDownloadFile->drivePath, '/'));
            }
        }
        return $browserDownloadPage->folderPath !== null && $browserDownloadPage->folderPath !== '' ? rtrim($browserDownloadPage->folderPath, '/') : null;
    }

    /** The manifest of a page folder: `<folder>/manifest.json` */
    public static function buildManifestPathOfFolder(string $pageFolderPath): string
    {
        return rtrim($pageFolderPath, '/') . '/' . BrowserDownloadWorkService::MANIFEST_FILE_NAME;
    }

    /** The stored page.md of a page, or null (no part `text`, not stored) */
    public function findPageMarkdownPath(BrowserDownloadFiles $browserDownloadFiles): ?string
    {
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            if ($browserDownloadFile->name === BrowserDownloadWorkService::PAGE_MARKDOWN_FILE_NAME && $browserDownloadFile->drivePath !== null
                && in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)) {
                return $browserDownloadFile->drivePath;
            }
        }
        return null;
    }

    /** `<folder>/site.json` of a site job */
    public function buildSiteListPath(BrowserDownload $browserDownload): string
    {
        return $browserDownload->folderPath . '/' . BrowserDownloadWorkService::SITE_LIST_FILE_NAME;
    }

    /**
     * A stopped or stalled job: its reason (unless the answer names it already) and that it is resumable
     * @return string[]
     */
    public function buildStoppedLines(BrowserDownload $browserDownload, bool $withReason = true): array
    {
        if (!in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true)) {
            return [];
        }
        $lines = [];
        if ($withReason && $browserDownload->reason !== null) {
            $lines[] = 'Reason: ' . $browserDownload->reason;
        }
        $lines[] = BrowserDownloadReportsService::RESUME_SENTENCE;
        return $lines;
    }

    /** The stored files of a job that are too large for the malware scan (counted from the rows, as the job's other counters) */
    public function countLockedFiles(BrowserDownload $browserDownload): int
    {
        return $this->getBrowserDownloadFilesService()->countFiles((int)$browserDownload->id, [BrowserDownloadFile::STATE_LOCKED]);
    }

    /** `, 2 locked` after the failed count; empty when no file is locked */
    public static function buildLockedCountText(int $lockedCount): string
    {
        return $lockedCount > 0 ? ', ' . $lockedCount . ' locked' : '';
    }

    /**
     * The stored files too large for the malware scan: stored (their bytes count as stored), not failed
     * @return string[]
     */
    public function buildLockedLines(int $browserDownloadId): array
    {
        $lines = [];
        foreach ($this->getBrowserDownloadFilesService()->findFilesInState($browserDownloadId, BrowserDownloadFile::STATE_LOCKED, static::LISTED_FAILURES)->getElements() as $browserDownloadFile) {
            $lines[] = $this->buildFileLine($browserDownloadFile);
        }
        return $lines;
    }

    /** The sentence on stored files whose malware scan still runs; null when there is none */
    public function buildScanPendingLine(BrowserDownload $browserDownload): ?string
    {
        $pendingScanCount = $this->getBrowserDownloadFilesService()->countFiles((int)$browserDownload->id, [BrowserDownloadFile::STATE_SCAN_PENDING]);
        return $pendingScanCount > 0 ? sprintf(static::SCAN_PENDING_SENTENCE, $pendingScanCount, $browserDownload->getPublicKey()) : null;
    }

    public function buildStateLine(BrowserDownload $browserDownload): string
    {
        return sprintf(
            'Download %s (%s of %s): %s. Pages %d of %d, files %d of %d, %d failed%s, %s stored in %s.',
            $browserDownload->getPublicKey(),
            strtolower((string)$browserDownload->kind),
            ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, (string)$browserDownload->startUrl),
            strtolower((string)$browserDownload->state),
            (int)$browserDownload->pagesDone,
            (int)$browserDownload->pageCount,
            (int)$browserDownload->filesDone,
            (int)$browserDownload->fileCount,
            (int)$browserDownload->failedCount,
            static::buildLockedCountText($this->countLockedFiles($browserDownload)),
            BrowserDownloadReportsService::formatBytes((int)$browserDownload->bytesStored),
            (string)$browserDownload->folderPath
        );
    }

    /** One page: folder, title, status, counts per role, the largest pictures, failures, the manifest */
    public function buildPageLines(BrowserDownloadPage $browserDownloadPage, BrowserDownloadFiles $browserDownloadFiles): string
    {
        $lines = [];
        $lines[] = '## ' . ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, (string)($browserDownloadPage->title ?? $browserDownloadPage->finalUrl ?? $browserDownloadPage->url));
        $lines[] = 'Page: ' . ($browserDownloadPage->finalUrl ?? $browserDownloadPage->url) . ' · ' . strtolower((string)$browserDownloadPage->state)
            . ($browserDownloadPage->statusCode !== null ? ' · HTTP ' . $browserDownloadPage->statusCode : '')
            . ($browserDownloadPage->reason !== null ? ' · ' . $browserDownloadPage->reason : '');
        $pageFolderPath = $this->findPageFolderPath($browserDownloadPage, $browserDownloadFiles);
        if ($pageFolderPath !== null) {
            $lines[] = 'Folder: ' . $pageFolderPath . '/';
            if (in_array($browserDownloadPage->state, [BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_REPEATED], true)) {
                $lines[] = 'Manifest: ' . static::buildManifestPathOfFolder($pageFolderPath);
            }
            $pageMarkdownPath = $this->findPageMarkdownPath($browserDownloadFiles);
            if ($pageMarkdownPath !== null) {
                $lines[] = 'Text: ' . $pageMarkdownPath;
            }
        }
        $countsByRole = [];
        $pictures = [];
        $failures = [];
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            $role = (string)$browserDownloadFile->role;
            if (in_array($browserDownloadFile->state, [BrowserDownloadFile::STATE_FAILED, BrowserDownloadFile::STATE_QUARANTINED], true)) {
                $failures[] = $this->buildFileLine($browserDownloadFile);
                continue;
            }
            $countsByRole[$role] ??= ['count' => 0, 'bytes' => 0];
            $countsByRole[$role]['count']++;
            $countsByRole[$role]['bytes'] += (int)$browserDownloadFile->sizeBytes;
            if (in_array($role, BrowserCaptureFile::PICTURE_ROLES, true) && $browserDownloadFile->drivePath !== null) {
                $pictures[] = $browserDownloadFile;
            }
        }
        $countTexts = [];
        foreach ($countsByRole as $role => $count) {
            $countTexts[] = $role . ' ' . $count['count'] . ' (' . BrowserDownloadReportsService::formatBytes($count['bytes']) . ')';
        }
        if ($countTexts !== []) {
            $lines[] = 'Files: ' . implode(', ', $countTexts);
        }
        usort($pictures, [static::class, 'comparePictureArea']);
        if ($pictures !== []) {
            $lines[] = 'Largest pictures:';
            foreach (array_slice($pictures, 0, static::LISTED_PICTURES) as $browserDownloadFile) {
                $lines[] = '- ' . $browserDownloadFile->drivePath
                    . ($browserDownloadFile->width !== null && $browserDownloadFile->height !== null ? ' · ' . $browserDownloadFile->width . '×' . $browserDownloadFile->height : '')
                    . ' · alt: ' . ($browserDownloadFile->alt === null ? '(none)' : ($browserDownloadFile->alt === '' ? '(empty, decorative)' : ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $browserDownloadFile->alt)))
                    . ' · foreign, from ' . $browserDownloadFile->sourceUrl;
            }
        }
        if ($failures !== []) {
            $lines[] = 'Not saved:';
            array_push($lines, ...array_slice($failures, 0, static::LISTED_FAILURES));
        }
        return implode("\n", $lines);
    }

    /** Larger rendered area first */
    public static function comparePictureArea(BrowserDownloadFile $firstFile, BrowserDownloadFile $secondFile): int
    {
        return ((int)$secondFile->width * (int)$secondFile->height) <=> ((int)$firstFile->width * (int)$firstFile->height);
    }

    public function buildFileLine(BrowserDownloadFile $browserDownloadFile): string
    {
        $stateText = match ($browserDownloadFile->state) {
            BrowserDownloadFile::STATE_STORED => (string)$browserDownloadFile->drivePath,
            BrowserDownloadFile::STATE_DUPLICATE => (string)$browserDownloadFile->drivePath . ' (same bytes as a file saved before)',
            BrowserDownloadFile::STATE_SCAN_PENDING => (string)$browserDownloadFile->drivePath . ' (the malware scan is still running; the file stays locked until it is clean)',
            BrowserDownloadFile::STATE_LOCKED => (string)$browserDownloadFile->drivePath . ' (stored, locked)',
            // the drive's reason names the cause (a find, or a file too large for the scan); without one it was a find
            BrowserDownloadFile::STATE_QUARANTINED => $browserDownloadFile->reason !== null ? 'quarantined' : 'quarantined: the malware scan found something; nobody can read the file',
            BrowserDownloadFile::STATE_FAILED => 'failed',
            default => strtolower((string)$browserDownloadFile->state),
        };
        return '- ' . ($browserDownloadFile->name ?? $browserDownloadFile->role ?? 'file') . ': ' . $stateText
            . ($browserDownloadFile->contentType !== null ? ' · ' . $browserDownloadFile->contentType : '')
            . ($browserDownloadFile->sizeBytes !== null ? ' · ' . BrowserDownloadReportsService::formatBytes((int)$browserDownloadFile->sizeBytes) : '')
            . ($browserDownloadFile->reason !== null ? ' · ' . $browserDownloadFile->reason : '')
            . ($browserDownloadFile->sourceUrl !== null ? ' · from ' . $browserDownloadFile->sourceUrl : '');
    }

    /** @return string[] */
    public function buildFailureLines(int $browserDownloadId): array
    {
        $lines = [];
        foreach ($this->getBrowserDownloadPagesService()->findPagesOfDownload($browserDownloadId)->getElements() as $browserDownloadPage) {
            if ($browserDownloadPage->state === BrowserDownloadPage::STATE_FAILED) {
                $lines[] = '- page ' . $browserDownloadPage->url . ': ' . $browserDownloadPage->reason;
            }
            if (count($lines) >= static::LISTED_FAILURES) {
                return $lines;
            }
        }
        foreach ($this->getBrowserDownloadFilesService()->findFiles($browserDownloadId)->getElements() as $browserDownloadFile) {
            if (in_array($browserDownloadFile->state, [BrowserDownloadFile::STATE_FAILED, BrowserDownloadFile::STATE_QUARANTINED], true)) {
                $lines[] = $this->buildFileLine($browserDownloadFile);
            }
            if (count($lines) >= static::LISTED_FAILURES) {
                break;
            }
        }
        return $lines;
    }

    /** Cuts an answer to `maxAnswerCharacters` at a line end */
    public function capAnswer(string $answer): string
    {
        $maxCharacters = max(1000, (int)(Config::get('AI.Browser.downloads.maxAnswerCharacters') ?? 6000));
        if (mb_strlen($answer) <= $maxCharacters) {
            return $answer;
        }
        $cutAnswer = mb_substr($answer, 0, $maxCharacters - 120);
        $lastLineEnd = mb_strrpos($cutAnswer, "\n");
        return ($lastLineEnd !== false ? mb_substr($cutAnswer, 0, $lastLineEnd) : $cutAnswer)
            . "\n… (cut; every file and failure is in manifest.json of each page folder)";
    }

    protected function getBrowserDownloadPagesService(): BrowserDownloadPagesService
    {
        /** @var BrowserDownloadPagesService $browserDownloadPagesService */
        $browserDownloadPagesService = DDDService::instance()->getService(BrowserDownloadPagesService::class);
        return $browserDownloadPagesService;
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        /** @var BrowserDownloadFilesService $browserDownloadFilesService */
        $browserDownloadFilesService = DDDService::instance()->getService(BrowserDownloadFilesService::class);
        return $browserDownloadFilesService;
    }
}
