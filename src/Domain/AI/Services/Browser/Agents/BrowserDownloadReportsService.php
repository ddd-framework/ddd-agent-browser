<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents;

use DDD\Domain\AI\Entities\AI\Conversations\SignalSources\BrowserConversationSignalSource;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\MCPPackages\ToolResultUntrustedSegments;
use DDD\Domain\AI\Services\Conversations\Agent\AIConversationTurnSignalsService;
use DDD\Domain\AI\Services\Conversations\AIConversationsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * The end report of a download job that ended in a worker: one signal into the conversation that started it
 * ({@see BrowserConversationSignalSource::BROWSER_DOWNLOAD_ENDED}). The conversation's next turn (or the running
 * one, at its next model call) answers it. The text names the job, its state, counts and folder; the start URL is
 * third-party text in marks.
 */
class BrowserDownloadReportsService extends Service
{
    public const string UNTRUSTED_SOURCE = 'web address';

    /** Writes the report; answers whether it was written (false: no conversation found) */
    public function reportEnd(BrowserDownload $browserDownload): bool
    {
        $aIConversation = $this->findConversation((int)$browserDownload->conversationId);
        if ($aIConversation === null) {
            return false;
        }
        /** @var AIConversationTurnSignalsService $aIConversationTurnSignalsService */
        $aIConversationTurnSignalsService = DDDService::instance()->getService(AIConversationTurnSignalsService::class);
        $aIConversationTurnSignalsService->injectSignal($aIConversation, $this->buildReportText($browserDownload), BrowserConversationSignalSource::BROWSER_DOWNLOAD_ENDED->value);
        return true;
    }

    public function buildReportText(BrowserDownload $browserDownload): string
    {
        $reportText = sprintf(
            'Download %s (%s of %s) ended: %s. Pages %d of %d, files %d of %d, %d failed%s, %s stored in %s.',
            $browserDownload->getPublicKey(),
            strtolower((string)$browserDownload->kind),
            ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, (string)$browserDownload->startUrl),
            strtolower((string)$browserDownload->state),
            (int)$browserDownload->pagesDone,
            (int)$browserDownload->pageCount,
            (int)$browserDownload->filesDone,
            (int)$browserDownload->fileCount,
            (int)$browserDownload->failedCount,
            BrowserDownloadAnswersService::buildLockedCountText($this->getBrowserDownloadFilesService()->countFiles((int)$browserDownload->id, [BrowserDownloadFile::STATE_LOCKED])),
            static::formatBytes((int)$browserDownload->bytesStored),
            (string)$browserDownload->folderPath
        );
        if ($browserDownload->reason !== null) {
            $reportText .= ' Reason: ' . $browserDownload->reason . '.';
        }
        $pendingScanCount = $this->getBrowserDownloadFilesService()->countFiles((int)$browserDownload->id, [BrowserDownloadFile::STATE_SCAN_PENDING]);
        if ($pendingScanCount > 0) {
            $reportText .= ' ' . sprintf(BrowserDownloadAnswersService::SCAN_PENDING_SENTENCE, $pendingScanCount, $browserDownload->getPublicKey());
        }
        return $reportText . ' Details: getWebDownload with download ' . $browserDownload->getPublicKey() . '. Tell the operator.';
    }

    /** A size as the drive's file lines show it (binary units: 256 MB, 1 GB), the one formatter of the download answers and of the sink's reasons */
    public static function formatBytes(int $bytes): string
    {
        return AgentDriveFile::formatSize($bytes);
    }

    protected function getBrowserDownloadFilesService(): BrowserDownloadFilesService
    {
        /** @var BrowserDownloadFilesService $browserDownloadFilesService */
        $browserDownloadFilesService = DDDService::instance()->getService(BrowserDownloadFilesService::class);
        return $browserDownloadFilesService;
    }

    protected function findConversation(int $conversationId): ?AIConversation
    {
        /** @var AIConversationsService $aIConversationsService */
        $aIConversationsService = DDDService::instance()->getService(AIConversationsService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $aIConversation = $aIConversationsService->find($conversationId);
            return $aIConversation instanceof AIConversation ? $aIConversation : null;
        } catch (NotFoundException) {
            DDDService::instance()->getLogger()->warning(sprintf('Download end report: conversation %d does not exist', $conversationId));
            return null;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }
}
