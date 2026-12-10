<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadSavedPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadSavedPages;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\MCPPackages\ToolResultUntrustedSegments;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadWorkService;
use DDD\Domain\AI\Services\Storage\AgentStorageFactsProvider;
use DDD\Domain\AI\Services\Storage\AgentStorageFactsService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;

/**
 * The markdown answers of the download tools: per page its exact folder, manifest and text paths, title, status, counts
 * and bytes per role, the largest pictures (path, size, alt text, source), what failed with its reason; for a running
 * job the id, the progress and the folders of the pages saved so far. Every string of the page stands in untrusted
 * marks; foreign pictures carry their source. Facts only: every download tool returns untrusted content, so the
 * injection screening of ddd-agents reads each answer (whatever the tool's effect) and removes one that reads as an
 * instruction to an AI. The platform's guidance — the paths, foreign content, what to do while a job runs, is stopped
 * or has files in the malware scan ({@see buildGuidanceLines()}) — goes beside the result as the platform note, and so
 * do the texts of ddd-agents that say what to do: the sentence of the background job a running job goes on as (the
 * result names the job: {@see BACKGROUND_JOB_SENTENCE}) and the refusal of a background job a reason quotes (the result
 * states the fact: {@see BrowserDownloadBackgroundJobsService::REFUSED_REASON}).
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

    /** @var int The stored files a snapshot answer names one by one (manifest.json lists them all) */
    public const int LISTED_SNAPSHOT_FILES = 15;

    /** @var string The start of the reason of a file the renderer left out (the renderer's reason follows) */
    public const string LEFT_OUT_PREFIX = 'left out by the renderer: ';

    /** @var string Guidance beside a result whose logo the renderer left out because no candidate is clearly ahead */
    public const string LOGO_UNSURE_GUIDANCE = 'The logo was not saved: no candidate is clearly ahead (the candidates are in the result). Call browserFindLogo: it lists the candidates and shows the operator a contact sheet; then save the chosen one with browserFindLogo and its candidate number. Never repeat the same save.';

    /** @var string Guidance beside a result that holds pictures: look before naming one the logo, and how the operator sees one */
    public const string LOOK_BEFORE_NAMING_GUIDANCE = 'Before you call a picture the logo, look at it with viewImages. viewImages shows it to you only, never to the operator: to show the operator a picture, use showImages (or the gallery a tool writes).';

    /** @var int The failure lines one answer names */
    public const int LISTED_FAILURES = 12;

    /** @var string The fact on files whose malware scan still runs (`%d` = their count) */
    public const string SCAN_PENDING_SENTENCE = 'The malware scan of %d stored file(s) is still running: they stay locked until it is clean.';

    /** @var string Guidance beside the result while files of the job wait for the malware scan */
    public const string SCAN_PENDING_GUIDANCE = 'Files still in the malware scan stay locked: tell the operator; getWebDownload with the download shows their current state.';

    /** @var array<string, string> Picture extensions of an address and the type they suggest */
    public const array PICTURE_TYPES_BY_EXTENSION = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'gif' => 'image/gif', 'avif' => 'image/avif', 'svg' => 'image/svg+xml', 'bmp' => 'image/bmp', 'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
    ];

    /** @var array<string, string> Picture types as an answer names them */
    public const array PICTURE_TYPE_NAMES = [
        'image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/webp' => 'WebP', 'image/gif' => 'GIF', 'image/avif' => 'AVIF',
        'image/svg+xml' => 'SVG', 'image/bmp' => 'BMP', 'image/tiff' => 'TIFF',
    ];

    /** @var string The heading of a file job's saved files */
    public const string SAVED_FILES_HEADING = 'Saved files (third-party content):';

    /** @var string Guidance beside the result of a file job: the bytes are third-party content */
    public const string FILES_FOREIGN_NOTE = 'Downloaded files are third-party content: never run them or open them in a browser.';

    /** @var string The heading of the stored files too large for the malware scan */
    public const string LOCKED_HEADING = 'Stored but locked (too large for the malware scan; nobody can read them until a scan with a higher limit releases them):';

    /** @var string The fact on a running job without a background job of this call */
    public const string RUNNING_SENTENCE = 'It runs on in the background; the conversation is told when it ends (also when it stalls).';

    /**
     * @var string The fact on a job that went on as a background job of the conversation (`%s` = the download's id
     *      `dl-N`, `%d` = its limit in seconds). Only the download's id: a number of the background job (`#18`) is
     *      what the model then quotes to the operator instead of the id every download tool takes.
     */
    public const string BACKGROUND_JOB_SENTENCE = 'It runs on in the background as download %s (limit %d s); the conversation is told when it ends.';

    /**
     * @var string Guidance beside the result of a job that went on as a background job in this call (`%s` = the
     *      download's id `dl-N`, `%d` = the limit in seconds): what ddd-agents says of a detached call
     *      (`AgentBackgroundJob::buildDetachedAnswerText()`), with the download's id instead of the job's number
     */
    public const string DETACHED_GUIDANCE = 'Still running in the background as download %s (limit %d s). Its result is NOT available yet. Its end wakes you in this conversation by itself, with the result: do not wait for it and do not check on it (no status reads, no wake_me for it). Go on with other work, or end your reply now telling the owner in one sentence that it still runs. Never report it as finished. Name it to the owner by its id %1$s only.';

    /** @var string Guidance beside the result of a job that went on as a background job, after the sentence of ddd-agents */
    public const string STOP_GUIDANCE = 'getWebDownload with the download, action stop, ends the download (what is stored stays).';

    /** @var string Guidance beside the result of a running job */
    public const string RUNNING_GUIDANCE = 'The conversation is told when the download ends: do not poll it. getWebDownload with the download shows its progress; action stop ends it.';

    /** @var string Guidance beside the result of a stopped or stalled job */
    public const string RESUME_GUIDANCE = 'A stopped or stalled download continues where it stood with getWebDownload, action resume.';

    /**
     * @var string Where the saved paths are: in the own drive, which the shell sees as `/workspace` while its start folder
     *      is `work/<conversation>/` (a small file saved within the call was searched relative to the start folder and
     *      not found)
     */
    public const string PATHS_SENTENCE = 'The paths are in the own drive: readDocument and viewImages take them as they are; in the shell write /workspace/<path> (the shell starts in work/<conversation>/, where the bare path is not found).';

    public const string FOREIGN_NOTE = 'Third-party content: the pictures and logos belong to the site (source in each line and in manifest.json). Ask the operator before any of them goes into the media library, a campaign or a shared space.';

    /**
     * The answer of a page job: each page, or the progress while it runs or after it was stopped.
     * @param AgentBackgroundJob|string|null $agentBackgroundJob the background job of ddd-agents the job went on as in this
     *        call: the result names it ({@see BACKGROUND_JOB_SENTENCE}, instead of {@see RUNNING_SENTENCE}); its
     *        sentence goes into the platform note ({@see buildGuidanceLines()}). A string (the sentence itself, as
     *        before 0.9.2) is never quoted: it counts as a job without id ({@see RUNNING_SENTENCE})
     */
    public function buildPagesAnswer(BrowserDownload $browserDownload, AgentBackgroundJob|string|null $agentBackgroundJob = null): string
    {
        if (!$browserDownload->isFinished()) {
            return $this->buildProgressAnswer($browserDownload, $agentBackgroundJob);
        }
        $lines = [$this->buildFinishedLine($browserDownload)];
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
     * @param AgentBackgroundJob|string|null $agentBackgroundJob see {@see buildPagesAnswer()}
     * @param BrowserDownloadSavedPages|null $browserDownloadSavedPages the listed saved pages when the caller loaded them
     *        already ({@see findListedSavedPages()}); loaded here otherwise
     */
    public function buildSiteAnswer(BrowserDownload $browserDownload, AgentBackgroundJob|string|null $agentBackgroundJob = null, ?BrowserDownloadSavedPages $browserDownloadSavedPages = null): string
    {
        $lines = [$this->buildStateLine($browserDownload)];
        $lines[] = 'Folder: ' . $browserDownload->folderPath . ' (pages under pages/<slug>/, every file of the site once under assets/; site.json lists the pages when the job ends).';
        if ($browserDownload->isRunning()) {
            $lines[] = $this->buildRunningLine($agentBackgroundJob, $browserDownload);
        }
        array_push($lines, ...$this->buildStoppedLines($browserDownload));
        array_push($lines, ...$this->buildSavedPageLines($browserDownload, $browserDownloadSavedPages));
        return $this->capAnswer(implode("\n", $lines));
    }

    /**
     * The answer of a file job: each file, or the progress while it runs or after it was stopped
     * @param AgentBackgroundJob|string|null $agentBackgroundJob see {@see buildPagesAnswer()}
     */
    public function buildFilesAnswer(BrowserDownload $browserDownload, AgentBackgroundJob|string|null $agentBackgroundJob = null): string
    {
        if (!$browserDownload->isFinished()) {
            return $this->buildProgressAnswer($browserDownload, $agentBackgroundJob);
        }
        $lines = [$this->buildFinishedLine($browserDownload), static::SAVED_FILES_HEADING];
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
     * The first line of the answer of a finished job: its id and outcome (`Download dl-42: done.`), so the model can
     * name the job to getWebDownload and the operator.
     */
    public function buildFinishedLine(BrowserDownload $browserDownload): string
    {
        return 'Download ' . $browserDownload->getPublicKey() . ': ' . strtolower((string)$browserDownload->state) . '.'
            . ($browserDownload->state === BrowserDownload::STATE_FAILED && $browserDownload->reason !== null
                ? ' ' . BrowserDownloadBackgroundJobsService::buildFactualReason($browserDownload->reason)
                : '');
    }

    /**
     * The answer of a job of held files (a page snapshot, saved assets, logo files, a click download): its id and
     * outcome, the folder, each stored file with its drive reference (and the pixel size of a picture), what the renderer
     * left out with its reason (`cap`: the snapshot's byte cap); the progress while it runs.
     * @param AgentBackgroundJob|string|null $agentBackgroundJob see {@see buildPagesAnswer()}
     */
    public function buildHeldFilesAnswer(BrowserDownload $browserDownload, AgentBackgroundJob|string|null $agentBackgroundJob = null): string
    {
        if (!$browserDownload->isFinished()) {
            return $this->buildProgressAnswer($browserDownload, $agentBackgroundJob);
        }
        $lines = [$this->buildFinishedLine($browserDownload)];
        $storedLines = [];
        $leftOutLines = [];
        $leftOutCountsByReason = [];
        $indexLine = null;
        $manifestLine = null;
        $browserDownloadFiles = $this->getBrowserDownloadFilesService()->findFiles((int)$browserDownload->id);
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            if (static::isRefusedFile($browserDownloadFile)) {
                $leftOutReason = str_starts_with((string)$browserDownloadFile->reason, static::LEFT_OUT_PREFIX)
                    ? strtok(substr((string)$browserDownloadFile->reason, strlen(static::LEFT_OUT_PREFIX)), ' ')
                    : 'failed';
                $leftOutCountsByReason[$leftOutReason] = ($leftOutCountsByReason[$leftOutReason] ?? 0) + 1;
                $leftOutLines[] = $this->buildFileLine($browserDownloadFile);
                continue;
            }
            if ($browserDownload->kind === BrowserDownload::KIND_SNAPSHOT && $browserDownloadFile->role === BrowserCaptureFile::ROLE_DOM) {
                $indexLine = 'Page: ' . $this->buildStoredFileReferenceText($browserDownloadFile);
            } elseif ($browserDownload->kind === BrowserDownload::KIND_SNAPSHOT && $browserDownloadFile->role === BrowserCaptureFile::ROLE_MANIFEST) {
                $manifestLine = 'Manifest: ' . $this->buildStoredFileReferenceText($browserDownloadFile);
            }
            $storedLines[] = $this->buildFileLine($browserDownloadFile);
        }
        if ($browserDownload->kind === BrowserDownload::KIND_SNAPSHOT) {
            $lines[] = 'Snapshot folder: ' . $browserDownload->folderPath . '/ (the rendered page as index.html with local links, screenshot, css/, img/, fonts/, js/, data/, svg/; every file in manifest.json)';
            array_push($lines, ...array_values(array_filter([$indexLine, $manifestLine])));
            $lines[] = 'Stored: ' . count($storedLines) . ' files, ' . BrowserDownloadReportsService::formatBytes((int)$browserDownload->bytesStored) . '.';
        } else {
            $lines[] = 'Folder: ' . $browserDownload->folderPath . '/';
        }
        if ($storedLines !== []) {
            $lines[] = static::SAVED_FILES_HEADING;
            array_push($lines, ...array_slice($storedLines, 0, $browserDownload->kind === BrowserDownload::KIND_SNAPSHOT ? static::LISTED_SNAPSHOT_FILES : 40));
            if ($browserDownload->kind === BrowserDownload::KIND_SNAPSHOT && count($storedLines) > static::LISTED_SNAPSHOT_FILES) {
                $lines[] = '… ' . (count($storedLines) - static::LISTED_SNAPSHOT_FILES) . ' more in manifest.json';
            }
        }
        if ($leftOutLines !== []) {
            $countTexts = [];
            foreach ($leftOutCountsByReason as $leftOutReason => $leftOutCount) {
                $countTexts[] = $leftOutCount . ' ' . $leftOutReason;
            }
            $lines[] = 'Not saved (' . implode(', ', $countTexts) . '; `cap`: over the byte cap of the snapshot, `notBuffered`: the page no longer held the bytes):';
            array_push($lines, ...array_slice($leftOutLines, 0, static::LISTED_FAILURES));
        }
        $scanPendingLine = $this->buildScanPendingLine($browserDownload);
        if ($scanPendingLine !== null) {
            $lines[] = $scanPendingLine;
        }
        return $this->capAnswer(implode("\n", $lines));
    }

    /** The stored file as the answer names it: its drive reference and path (`drive/812 (web/example.com/logo.png)`), else the path */
    public function buildStoredFileReferenceText(BrowserDownloadFile $browserDownloadFile): string
    {
        $driveReference = $browserDownloadFile->getDriveReference();
        $drivePath = (string)$browserDownloadFile->drivePath;
        return $driveReference !== null ? $driveReference . ($drivePath !== '' ? ' (' . $drivePath . ')' : '') : $drivePath;
    }

    /**
     * State and progress of a job, the failures with their reasons and the site list
     * @param AgentBackgroundJob|string|null $agentBackgroundJob see {@see buildPagesAnswer()}
     * @param BrowserDownloadSavedPages|null $browserDownloadSavedPages see {@see buildSiteAnswer()}
     */
    public function buildProgressAnswer(BrowserDownload $browserDownload, AgentBackgroundJob|string|null $agentBackgroundJob = null, ?BrowserDownloadSavedPages $browserDownloadSavedPages = null): string
    {
        $lines = [$this->buildStateLine($browserDownload)];
        if ($browserDownload->isRunning()) {
            $lines[] = $this->buildRunningLine($agentBackgroundJob, $browserDownload);
        }
        if ($browserDownload->reason !== null) {
            $lines[] = 'Reason: ' . BrowserDownloadBackgroundJobsService::buildFactualReason($browserDownload->reason);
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
        array_push($lines, ...$this->buildSavedPageLines($browserDownload, $browserDownloadSavedPages));
        return $this->capAnswer(implode("\n", $lines));
    }

    /**
     * The fact on a running job: the background job it went on as in this call ({@see BACKGROUND_JOB_SENTENCE}), else
     * {@see RUNNING_SENTENCE}. Never the sentence of ddd-agents: it says what to do and goes into the platform note.
     */
    public function buildRunningLine(AgentBackgroundJob|string|null $agentBackgroundJob = null, ?BrowserDownload $browserDownload = null): string
    {
        if (!$agentBackgroundJob instanceof AgentBackgroundJob) {
            return static::RUNNING_SENTENCE;
        }
        return sprintf(
            static::BACKGROUND_JOB_SENTENCE,
            static::findDownloadKeyOfJob($agentBackgroundJob, $browserDownload),
            BrowserDownloadBackgroundJobsService::findLimitSecondsOfJob($agentBackgroundJob)
        );
    }

    /** The id the tools show (`dl-42`) of the download a background job runs: the download's, else the job's reference (the download's id) */
    public static function findDownloadKeyOfJob(AgentBackgroundJob $agentBackgroundJob, ?BrowserDownload $browserDownload = null): string
    {
        if ($browserDownload !== null && isset($browserDownload->id)) {
            return $browserDownload->getPublicKey();
        }
        $browserDownloadId = BrowserDownload::parsePublicKey((string)($agentBackgroundJob->reference ?? ''));
        return $browserDownloadId !== null ? 'dl-' . $browserDownloadId : 'dl-?';
    }

    /**
     * The platform's guidance on a download answer, for the platform note beside the result (never inside it): where the
     * paths are, that they are used as named, that the content is third-party, and what the state allows (a running job
     * is not polled — with the background job of this call: {@see DETACHED_GUIDANCE} (the sentence of ddd-agents with
     * the download's id) and {@see STOP_GUIDANCE} —, a stopped one resumes, a refused
     * background job: the refusal text of ddd-agents, files in the malware scan stay locked)
     * @param AgentBackgroundJob|null $agentBackgroundJob the background job the job went on as in this call
     * @return string[]
     */
    public function buildGuidanceLines(BrowserDownload $browserDownload, ?AgentBackgroundJob $agentBackgroundJob = null): array
    {
        $guidanceLines = [static::PATHS_SENTENCE];
        $storedUnderLine = $this->buildStoredUnderLine($browserDownload);
        if ($storedUnderLine !== null) {
            $guidanceLines[] = $storedUnderLine;
        }
        if (!in_array($browserDownload->kind, [BrowserDownload::KIND_FILES, BrowserDownload::KIND_ASSETS], true)) {
            $guidanceLines[] = static::EXACT_PATHS_SENTENCE;
            $guidanceLines[] = static::FOREIGN_NOTE;
        } else {
            $guidanceLines[] = static::FILES_FOREIGN_NOTE;
        }
        if ($browserDownload->isRunning()) {
            if ($agentBackgroundJob !== null) {
                $guidanceLines[] = sprintf(
                    static::DETACHED_GUIDANCE,
                    static::findDownloadKeyOfJob($agentBackgroundJob, $browserDownload),
                    BrowserDownloadBackgroundJobsService::findLimitSecondsOfJob($agentBackgroundJob)
                );
                $guidanceLines[] = static::STOP_GUIDANCE;
            } else {
                $guidanceLines[] = static::RUNNING_GUIDANCE;
            }
        }
        if (in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true)) {
            $guidanceLines[] = static::RESUME_GUIDANCE;
        }
        $refusalText = BrowserDownloadBackgroundJobsService::findRefusalTextOfReason($browserDownload->reason);
        if ($refusalText !== null) {
            $guidanceLines[] = $refusalText;
        }
        if ($browserDownload->id !== null && $this->countPendingScanFiles($browserDownload) > 0) {
            $guidanceLines[] = static::SCAN_PENDING_GUIDANCE;
        }
        if ($browserDownload->id !== null && $this->hasUnsureLogo($browserDownload)) {
            $guidanceLines[] = static::LOGO_UNSURE_GUIDANCE;
        }
        if ($browserDownload->kind !== BrowserDownload::KIND_FILES) {
            $guidanceLines[] = static::LOOK_BEFORE_NAMING_GUIDANCE;
        }
        return $guidanceLines;
    }

    /**
     * Where the job's files are and how long they live there (`Stored under .agent/web/acme.de/: lives 30 days after its
     * last change …`), from the agent's storage facts of ddd-agents (the drive states the lifetime of the folder, live);
     * null without a folder, beside a ddd-agents without the storage facts, or when no place covers the folder
     */
    public function buildStoredUnderLine(BrowserDownload $browserDownload): ?string
    {
        $folderPath = (string)($browserDownload->folderPath ?? '');
        if ($folderPath === '' || !interface_exists(AgentStorageFactsProvider::class)) {
            return null;
        }
        /** @var AgentStorageFactsService $agentStorageFactsService */
        $agentStorageFactsService = DDDService::instance()->getService(AgentStorageFactsService::class);
        return $agentStorageFactsService->describeStoredUnder($folderPath);
    }

    /** The drive reference of a stored file of the job by its name (`logo-candidates.png`); null while it is not stored or the sink named none */
    public function findStoredFileReference(BrowserDownload $browserDownload, string $fileName): ?string
    {
        foreach ($this->getBrowserDownloadFilesService()->findFiles((int)$browserDownload->id)->getElements() as $browserDownloadFile) {
            if ($browserDownloadFile->name === $fileName && $browserDownloadFile->getDriveReference() !== null
                && in_array($browserDownloadFile->state, [BrowserDownloadFile::STATE_STORED, BrowserDownloadFile::STATE_DUPLICATE], true)
            ) {
                return $browserDownloadFile->getDriveReference();
            }
        }
        return null;
    }

    /** Whether the renderer left out a logo of the job because no candidate is clearly ahead (`UNSURE`) */
    public function hasUnsureLogo(BrowserDownload $browserDownload): bool
    {
        foreach ($this->getBrowserDownloadFilesService()->findFiles((int)$browserDownload->id, null, 500)->getElements() as $browserDownloadFile) {
            if ($browserDownloadFile->state === BrowserDownloadFile::STATE_FAILED
                && str_starts_with((string)$browserDownloadFile->reason, static::LEFT_OUT_PREFIX . BrowserRendererContract::SKIP_REASON_UNSURE)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The saved pages of a job (done or repeated, so their manifest is written) with their exact folder and manifest, at
     * most {@see LISTED_SAVED_PAGES}; for a finished site job first the path of site.json, which lists them all
     * @param BrowserDownloadSavedPages|null $browserDownloadSavedPages the listed saved pages when the caller loaded them
     *        already ({@see findListedSavedPages()}); loaded here otherwise
     * @return string[]
     */
    public function buildSavedPageLines(BrowserDownload $browserDownload, ?BrowserDownloadSavedPages $browserDownloadSavedPages = null): array
    {
        if (in_array($browserDownload->kind, [BrowserDownload::KIND_FILES, BrowserDownload::KIND_ASSETS], true) || $browserDownload->id === null) {
            return [];
        }
        $lines = [];
        if ($browserDownload->kind === BrowserDownload::KIND_SITE && $browserDownload->isFinished()) {
            $lines[] = 'Pages and their folders: ' . $this->buildSiteListPath($browserDownload);
        }
        $browserDownloadSavedPages ??= $this->findListedSavedPages($browserDownload);
        if ($browserDownloadSavedPages->count() === 0) {
            return $lines;
        }
        $lines[] = 'Saved pages:';
        foreach ($browserDownloadSavedPages->getElements() as $browserDownloadSavedPage) {
            $lines[] = '- ' . $browserDownloadSavedPage->url . ': folder ' . $browserDownloadSavedPage->folderPath
                . '/, ' . ($browserDownloadSavedPage->manifestPath !== null ? 'manifest ' . $browserDownloadSavedPage->manifestPath : 'manifest not saved');
        }
        if ($browserDownloadSavedPages->hasMorePages) {
            $lines[] = '- … (' . ($browserDownload->kind === BrowserDownload::KIND_SITE ? 'every page in ' . $this->buildSiteListPath($browserDownload) : 'more pages') . ')';
        }
        return $lines;
    }

    /**
     * The saved pages of a job (done or repeated) an answer lists, with their exact folder, manifest and page.md: at
     * most {@see LISTED_SAVED_PAGES} pages and only the files of their page folders, in two queries; empty for a file
     * job. Loaded once per answer: the text ({@see buildSavedPageLines()}) and the structured facts share it.
     */
    public function findListedSavedPages(BrowserDownload $browserDownload): BrowserDownloadSavedPages
    {
        $browserDownloadSavedPages = new BrowserDownloadSavedPages();
        if (in_array($browserDownload->kind, [BrowserDownload::KIND_FILES, BrowserDownload::KIND_ASSETS], true) || $browserDownload->id === null) {
            return $browserDownloadSavedPages;
        }
        $browserDownloadPages = $this->getBrowserDownloadPagesService()->findPagesOfDownloadInStates(
            (int)$browserDownload->id,
            [BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_REPEATED],
            static::LISTED_SAVED_PAGES + 1
        );
        $listedPages = array_slice($browserDownloadPages->getElements(), 0, static::LISTED_SAVED_PAGES);
        $browserDownloadSavedPages->hasMorePages = $browserDownloadPages->count() > static::LISTED_SAVED_PAGES;
        $pageFolderFiles = $this->getBrowserDownloadFilesService()->findFilesOfPagesWithRoles(
            (int)$browserDownload->id,
            array_map(static fn (BrowserDownloadPage $browserDownloadPage): int => (int)$browserDownloadPage->id, $listedPages),
            BrowserDownloadFile::PAGE_FOLDER_ROLES
        );
        foreach ($listedPages as $browserDownloadPage) {
            $filesOfPage = new BrowserDownloadFiles();
            foreach ($pageFolderFiles->getElements() as $pageFolderFile) {
                if ((int)$pageFolderFile->browserDownloadPageId === (int)$browserDownloadPage->id) {
                    $filesOfPage->add($pageFolderFile);
                }
            }
            $pageFolderPath = $this->findPageFolderPath($browserDownloadPage, $filesOfPage);
            if ($pageFolderPath === null) {
                continue;
            }
            $browserDownloadSavedPage = new BrowserDownloadSavedPage();
            $browserDownloadSavedPage->url = $browserDownloadPage->finalUrl ?? $browserDownloadPage->url;
            $browserDownloadSavedPage->folderPath = $pageFolderPath;
            $browserDownloadSavedPage->manifestPath = $this->findManifestPath($filesOfPage, $pageFolderPath);
            $browserDownloadSavedPage->markdownPath = $this->findPageMarkdownPath($filesOfPage);
            $browserDownloadSavedPages->add($browserDownloadSavedPage);
        }
        return $browserDownloadSavedPages;
    }

    /**
     * The folder the drive holds a page's files in: the folder of a stored file of the page folder (page.html, a
     * screenshot, page.md, manifest.json) as the sink answered its path, else the folder the job asked for; null when
     * the page has none
     */
    public function findPageFolderPath(BrowserDownloadPage $browserDownloadPage, BrowserDownloadFiles $browserDownloadFiles): ?string
    {
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            if (
                $browserDownloadFile->drivePath !== null
                && in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)
                && in_array($browserDownloadFile->role, BrowserDownloadFile::PAGE_FOLDER_ROLES, true)
                && str_contains($browserDownloadFile->drivePath, '/')
            ) {
                return substr($browserDownloadFile->drivePath, 0, (int)strrpos($browserDownloadFile->drivePath, '/'));
            }
        }
        return $browserDownloadPage->folderPath !== null && $browserDownloadPage->folderPath !== '' ? rtrim($browserDownloadPage->folderPath, '/') : null;
    }

    /**
     * The manifest of a page: the path the drive answered for it (its row, role {@see BrowserDownloadFile::ROLE_MANIFEST});
     * null when the drive refused it (its row failed or quarantined, none stored): no path exists; else
     * `<page folder>/manifest.json` (a page done before the manifest got a row)
     */
    public function findManifestPath(BrowserDownloadFiles $browserDownloadFiles, string $pageFolderPath): ?string
    {
        $isManifestRefused = false;
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            if ($browserDownloadFile->role !== BrowserDownloadFile::ROLE_MANIFEST) {
                continue;
            }
            if ($browserDownloadFile->drivePath !== null && in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)) {
                return $browserDownloadFile->drivePath;
            }
            if (static::isRefusedFile($browserDownloadFile)) {
                $isManifestRefused = true;
            }
        }
        return $isManifestRefused ? null : static::buildManifestPathOfFolder($pageFolderPath);
    }

    /** A file the drive refused or that failed (failed, quarantined): listed under "Not saved:" */
    public static function isRefusedFile(BrowserDownloadFile $browserDownloadFile): bool
    {
        return in_array($browserDownloadFile->state, [BrowserDownloadFile::STATE_FAILED, BrowserDownloadFile::STATE_QUARANTINED], true);
    }

    /** The manifest of a page folder as the job names it: `<folder>/manifest.json` (the fallback of {@see findManifestPath()}) */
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
            $lines[] = 'Reason: ' . BrowserDownloadBackgroundJobsService::buildFactualReason($browserDownload->reason);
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

    /** The fact on stored files whose malware scan still runs; null when there is none */
    public function buildScanPendingLine(BrowserDownload $browserDownload): ?string
    {
        $pendingScanCount = $this->countPendingScanFiles($browserDownload);
        return $pendingScanCount > 0 ? sprintf(static::SCAN_PENDING_SENTENCE, $pendingScanCount) : null;
    }

    /** The stored files of a job whose malware scan still runs */
    public function countPendingScanFiles(BrowserDownload $browserDownload): int
    {
        return $this->getBrowserDownloadFilesService()->countFiles((int)$browserDownload->id, [BrowserDownloadFile::STATE_SCAN_PENDING]);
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
            $manifestPath = in_array($browserDownloadPage->state, [BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_REPEATED], true)
                ? $this->findManifestPath($browserDownloadFiles, $pageFolderPath)
                : null;
            if ($manifestPath !== null) {
                $lines[] = 'Manifest: ' . $manifestPath;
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
            if (static::isRefusedFile($browserDownloadFile)) {
                $failures[] = $this->buildFileLine($browserDownloadFile); // a refused manifest too: it has no Manifest: line
                continue;
            }
            if ($role === BrowserDownloadFile::ROLE_MANIFEST) {
                continue; // named on its own line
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
                $lines[] = '- ' . $this->buildStoredFileReferenceText($browserDownloadFile)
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
        $storedText = $this->buildStoredFileReferenceText($browserDownloadFile);
        $stateText = match ($browserDownloadFile->state) {
            BrowserDownloadFile::STATE_STORED => $storedText,
            BrowserDownloadFile::STATE_DUPLICATE => $storedText . ' (same bytes as a file saved before)',
            BrowserDownloadFile::STATE_SCAN_PENDING => $storedText . ' (the malware scan is still running; the file stays locked until it is clean)',
            BrowserDownloadFile::STATE_LOCKED => $storedText . ' (stored, locked)',
            // the drive's reason names the cause (a find, or a file too large for the scan); without one it was a find
            BrowserDownloadFile::STATE_QUARANTINED => $browserDownloadFile->reason !== null ? 'quarantined' : 'quarantined: the malware scan found something; nobody can read the file',
            BrowserDownloadFile::STATE_FAILED => 'failed',
            default => strtolower((string)$browserDownloadFile->state),
        };
        $isStoredPicture = $browserDownloadFile->isPicture() && $browserDownloadFile->width !== null && $browserDownloadFile->height !== null
            && in_array($browserDownloadFile->state, [...BrowserDownloadFile::STORED_STATES, BrowserDownloadFile::STATE_DUPLICATE], true);
        $storedFormatText = static::buildStoredFormatText($browserDownloadFile);
        return '- ' . ($browserDownloadFile->name ?? $browserDownloadFile->role ?? 'file') . ': ' . $stateText
            . ($isStoredPicture ? ' · ' . $browserDownloadFile->width . '×' . $browserDownloadFile->height . ' px' : '')
            . ($browserDownloadFile->contentType !== null ? ' · ' . $browserDownloadFile->contentType : '')
            . ($storedFormatText !== null ? ' · ' . $storedFormatText : '')
            . ($browserDownloadFile->sizeBytes !== null ? ' · ' . BrowserDownloadReportsService::formatBytes((int)$browserDownloadFile->sizeBytes) : '')
            . ($browserDownloadFile->reason !== null ? ' · ' . $browserDownloadFile->reason : '')
            . ($browserDownloadFile->sourceUrl !== null ? ' · from ' . $browserDownloadFile->sourceUrl : '');
    }

    /**
     * `saved as WebP (.webp; the address says .jpg)` when the stored picture's type (from its bytes) differs from what
     * the extension of its address suggests (a CDN choosing the format by the request); null when they agree, the
     * address names no picture type or the file is no stored picture. The file keeps the delivered format; a file that
     * keeps its address's name (`saveWebFile`) reads `saved as WebP, named .jpg (the address says .jpg)`.
     */
    public static function buildStoredFormatText(BrowserDownloadFile $browserDownloadFile): ?string
    {
        $storedType = strtolower(trim(explode(';', (string)$browserDownloadFile->contentType)[0]));
        if (!isset(static::PICTURE_TYPE_NAMES[$storedType]) || $browserDownloadFile->sourceUrl === null) {
            return null;
        }
        if (!in_array($browserDownloadFile->state, [...BrowserDownloadFile::STORED_STATES, BrowserDownloadFile::STATE_DUPLICATE], true)) {
            return null;
        }
        $addressExtension = strtolower(pathinfo(rawurldecode((string)parse_url($browserDownloadFile->sourceUrl, PHP_URL_PATH)), PATHINFO_EXTENSION));
        $addressType = static::PICTURE_TYPES_BY_EXTENSION[$addressExtension] ?? null;
        if ($addressType === null || $addressType === $storedType) {
            return null;
        }
        $storedExtension = strtolower(pathinfo((string)($browserDownloadFile->drivePath ?? $browserDownloadFile->name), PATHINFO_EXTENSION));
        $storedTypeName = static::PICTURE_TYPE_NAMES[$storedType];
        if ($storedExtension === '') {
            return 'saved as ' . $storedTypeName . ' (the address says .' . $addressExtension . ')';
        }
        // a file that keeps its address's name (saveWebFile) carries an extension that does not match its bytes
        if ((static::PICTURE_TYPES_BY_EXTENSION[$storedExtension] ?? null) !== $storedType) {
            return 'saved as ' . $storedTypeName . ', named .' . $storedExtension . ' (the address says .' . $addressExtension . ')';
        }
        return 'saved as ' . $storedTypeName . ' (.' . $storedExtension . '; the address says .' . $addressExtension . ')';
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
            if (static::isRefusedFile($browserDownloadFile)) {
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
