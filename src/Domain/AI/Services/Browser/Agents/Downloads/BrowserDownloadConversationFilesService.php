<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFile;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFiles;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileOrigin;
use DDD\Domain\AI\Services\Browser\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFilesRecorderService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * Records the files a download stored in the conversation's file list (ddd-agents' tagged
 * `AgentConversationFilesRecorder`, the conversation's workspace view): each stored file once
 * ({@see \DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFileOrigins::$isRecordedInConversation}).
 *
 * - The tool call records at its end what the download stored until then ({@see recordFilesOfCall()}), under the call
 *   (its step).
 * - A worker run of a detached download records after each slice what it stored ({@see recordFilesOfBackgroundJob()}),
 *   under the background job; a worker run inside the call's window (no background job yet) leaves its files to the
 *   call.
 *
 * The download services are handed in by the caller (its own, overridable ones).
 *
 * Fail-open: the recorder service logs and answers 0; a file not recorded is tried again by the next record.
 */
class BrowserDownloadConversationFilesService extends Service
{
    /** @var int The most stored files one record looks at */
    public const int MAX_FILES_PER_RECORD = 2000;

    public function recordFilesOfCall(BrowserDownload $browserDownload, AgentToolCallProvenance $agentToolCallProvenance, BrowserDownloadFilesService $browserDownloadFilesService): int
    {
        $agentConversationFileOrigin = static::buildOriginOfCall($agentToolCallProvenance, $browserDownload->toolName, $browserDownload->startUrl);
        $agentConversationFileOrigin->accountId = $browserDownload->accountId ?? $agentConversationFileOrigin->accountId;
        $agentConversationFileOrigin->agentSpaceId = $browserDownload->agentSpaceId ?? $agentConversationFileOrigin->agentSpaceId;
        return $this->recordFiles($browserDownload, $agentConversationFileOrigin, $browserDownloadFilesService);
    }

    /** Records files a tool stored itself, without a download row (`browserExportAssets`), under the call */
    public function recordStoredFilesOfCall(AgentToolCallProvenance $agentToolCallProvenance, AgentConversationDownloadedFiles $agentConversationDownloadedFiles, string $toolName, ?string $pageUrl): int
    {
        $agentConversationFileOrigin = static::buildOriginOfCall($agentToolCallProvenance, $toolName, $pageUrl);
        if ($agentConversationFileOrigin->aiConversationId === null) {
            return 0;
        }
        return $this->getAgentConversationFilesRecorderService()->recordDownloadedFiles($agentConversationFileOrigin, $agentConversationDownloadedFiles);
    }

    public static function buildOriginOfCall(AgentToolCallProvenance $agentToolCallProvenance, ?string $toolName, ?string $sourceUrl): AgentConversationFileOrigin
    {
        $agentConversationFileOrigin = new AgentConversationFileOrigin();
        $agentConversationFileOrigin->aiConversationId = $agentToolCallProvenance->conversationId;
        $agentConversationFileOrigin->rootConversationId = $agentToolCallProvenance->getTreeRootConversationIdForToolCall();
        $agentConversationFileOrigin->toolCallMessageId = $agentToolCallProvenance->getToolCallOriginMessageId();
        $agentConversationFileOrigin->toolCallId = $agentToolCallProvenance->toolCallId;
        $agentConversationFileOrigin->toolName = $agentToolCallProvenance->toolName ?? $toolName;
        $agentConversationFileOrigin->accountId = $agentToolCallProvenance->conversationOwnerAccountId;
        $agentConversationFileOrigin->agentSpaceId = $agentToolCallProvenance->agentSpaceId;
        $agentConversationFileOrigin->sourceUrl = $sourceUrl;
        return $agentConversationFileOrigin;
    }

    public function recordFilesOfBackgroundJob(
        BrowserDownload $browserDownload,
        BrowserDownloadBackgroundJobsService $browserDownloadBackgroundJobsService,
        BrowserDownloadFilesService $browserDownloadFilesService
    ): int {
        if ($browserDownload->conversationId === null) {
            return 0;
        }
        $agentBackgroundJob = $browserDownloadBackgroundJobsService->findBackgroundJobOfDownload($browserDownload);
        if (!$agentBackgroundJob instanceof AgentBackgroundJob) {
            return 0;
        }
        $agentConversationFileOrigin = new AgentConversationFileOrigin();
        $agentConversationFileOrigin->aiConversationId = $agentBackgroundJob->startedByConversationId ?? $browserDownload->conversationId;
        $agentConversationFileOrigin->rootConversationId = $agentBackgroundJob->rootConversationId ?? $browserDownload->conversationId;
        $agentConversationFileOrigin->toolCallMessageId = $agentBackgroundJob->toolCallMessageId ?? null;
        $agentConversationFileOrigin->toolCallId = $agentBackgroundJob->toolCallId ?? null;
        $agentConversationFileOrigin->toolName = $agentBackgroundJob->toolName ?? $browserDownload->toolName;
        $agentConversationFileOrigin->accountId = $browserDownload->accountId;
        $agentConversationFileOrigin->agentSpaceId = $browserDownload->agentSpaceId;
        $agentConversationFileOrigin->agentBackgroundJobId = isset($agentBackgroundJob->id) ? (int)$agentBackgroundJob->id : null;
        $agentConversationFileOrigin->sourceUrl = $browserDownload->startUrl;
        return $this->recordFiles($browserDownload, $agentConversationFileOrigin, $browserDownloadFilesService);
    }

    /** Records the stored files of the download not recorded yet and marks them; answers how many were recorded */
    public function recordFiles(BrowserDownload $browserDownload, AgentConversationFileOrigin $agentConversationFileOrigin, BrowserDownloadFilesService $browserDownloadFilesService): int
    {
        if (!isset($browserDownload->id) || $agentConversationFileOrigin->aiConversationId === null) {
            return 0;
        }
        $unrecordedFiles = static::filterUnrecordedStoredFiles($browserDownloadFilesService->findFiles((int)$browserDownload->id, null, static::MAX_FILES_PER_RECORD));
        if ($unrecordedFiles === []) {
            return 0;
        }
        $agentConversationDownloadedFiles = new AgentConversationDownloadedFiles();
        foreach ($unrecordedFiles as $browserDownloadFile) {
            $agentConversationDownloadedFile = static::buildDownloadedFile($browserDownloadFile);
            $agentConversationDownloadedFiles->add($agentConversationDownloadedFile);
        }
        $recordedCount = $this->getAgentConversationFilesRecorderService()->recordDownloadedFiles($agentConversationFileOrigin, $agentConversationDownloadedFiles);
        if ($recordedCount === 0) {
            return 0;
        }
        foreach ($unrecordedFiles as $browserDownloadFile) {
            $browserDownloadFile->getOrigins()->isRecordedInConversation = true;
            $browserDownloadFilesService->saveFile($browserDownloadFile);
        }
        return $recordedCount;
    }

    /** @return BrowserDownloadFile[] the stored files (stored, scan pending, locked) with a drive path not recorded yet */
    public static function filterUnrecordedStoredFiles(BrowserDownloadFiles $browserDownloadFiles): array
    {
        $unrecordedFiles = [];
        foreach ($browserDownloadFiles->getElements() as $browserDownloadFile) {
            if (!in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)
                || $browserDownloadFile->drivePath === null || $browserDownloadFile->drivePath === ''
                || $browserDownloadFile->getOrigins()->isRecordedInConversation) {
                continue;
            }
            $unrecordedFiles[] = $browserDownloadFile;
        }
        return $unrecordedFiles;
    }

    public static function buildDownloadedFile(BrowserDownloadFile $browserDownloadFile): AgentConversationDownloadedFile
    {
        $agentConversationDownloadedFile = AgentConversationDownloadedFile::of(
            (string)$browserDownloadFile->drivePath,
            $browserDownloadFile->role,
            $browserDownloadFile->sizeBytes,
            $browserDownloadFile->contentType,
            $browserDownloadFile->sha256,
            $browserDownloadFile->sourceUrl
        );
        $agentConversationDownloadedFile->driveNodeId = static::parseDriveNodeId($browserDownloadFile->getDriveReference());
        return $agentConversationDownloadedFile;
    }

    /** The node id of a drive reference (`drive/812` → 812); null for any other form */
    public static function parseDriveNodeId(?string $driveReference): ?int
    {
        if ($driveReference === null || preg_match('~^drive/(\d+)$~', trim($driveReference), $matches) !== 1) {
            return null;
        }
        return (int)$matches[1];
    }

    protected function getAgentConversationFilesRecorderService(): AgentConversationFilesRecorderService
    {
        /** @var AgentConversationFilesRecorderService $agentConversationFilesRecorderService */
        $agentConversationFilesRecorderService = DDDService::instance()->getService(AgentConversationFilesRecorderService::class);
        return $agentConversationFilesRecorderService;
    }


}
