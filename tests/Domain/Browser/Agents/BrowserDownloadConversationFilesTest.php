<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Agents;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Services\Browser\Agents\Downloads\BrowserDownloadConversationFilesService;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFilesRecorderService;
use DDD\Tests\Browser\Fakes\Downloads\InMemoryBrowserDownloadFilesService;
use DDD\Tests\Browser\Fakes\Downloads\InMemoryBrowserDownloadRows;
use PHPUnit\Framework\TestCase;

/** The files a download stored go into the conversation's file list once, under the call that stored them */
class BrowserDownloadConversationFilesTest extends TestCase
{
    public function testTheCallRecordsEachStoredFileOnceWithItsOrigin(): void
    {
        $inMemoryBrowserDownloadRows = new InMemoryBrowserDownloadRows();
        $inMemoryBrowserDownloadRows->files[] = $this->buildFile(1, BrowserDownloadFile::STATE_STORED, 'web/example.com/page.html', 'drive/812');
        $inMemoryBrowserDownloadRows->files[] = $this->buildFile(2, BrowserDownloadFile::STATE_SCAN_PENDING, 'web/example.com/logo.png', null);
        $inMemoryBrowserDownloadRows->files[] = $this->buildFile(3, BrowserDownloadFile::STATE_FAILED, null, null);
        $inMemoryBrowserDownloadRows->files[] = $this->buildFile(4, BrowserDownloadFile::STATE_DUPLICATE, 'web/example.com/page.html', null);
        $inMemoryBrowserDownloadFilesService = new InMemoryBrowserDownloadFilesService($inMemoryBrowserDownloadRows);
        $recordingFilesRecorder = new RecordingConversationFilesRecorder();
        $agentConversationFilesRecorderService = new AgentConversationFilesRecorderService();
        $agentConversationFilesRecorderService->setAgentConversationFilesRecorders([$recordingFilesRecorder]);
        $browserDownloadConversationFilesService = new BrowserDownloadConversationFilesServiceWithRecorder($agentConversationFilesRecorderService);
        $browserDownload = new BrowserDownload();
        $browserDownload->id = 7;
        $browserDownload->toolName = 'saveWebPage';
        $browserDownload->startUrl = 'https://example.com/';
        $agentToolCallProvenance = new AgentToolCallProvenance(conversationId: 31, rootConversationId: 30, toolName: 'saveWebPage');
        $agentToolCallProvenance->toolCallId = 'call_1';

        self::assertSame(2, $browserDownloadConversationFilesService->recordFilesOfCall($browserDownload, $agentToolCallProvenance, $inMemoryBrowserDownloadFilesService));
        self::assertSame(0, $browserDownloadConversationFilesService->recordFilesOfCall($browserDownload, $agentToolCallProvenance, $inMemoryBrowserDownloadFilesService), 'a recorded file is never recorded again');

        self::assertCount(1, $recordingFilesRecorder->recordedCalls);
        [$agentConversationFileOrigin, $agentConversationDownloadedFiles] = $recordingFilesRecorder->recordedCalls[0];
        self::assertSame(31, $agentConversationFileOrigin->aiConversationId);
        self::assertSame(30, $agentConversationFileOrigin->rootConversationId);
        self::assertSame('call_1', $agentConversationFileOrigin->toolCallId);
        self::assertNull($agentConversationFileOrigin->agentBackgroundJobId);
        self::assertSame(['web/example.com/page.html', 'web/example.com/logo.png'], array_map(static fn($file) => $file->path, $agentConversationDownloadedFiles->getElements()));
        self::assertSame(812, $agentConversationDownloadedFiles->getElements()[0]->driveNodeId);
        self::assertSame(812, BrowserDownloadConversationFilesService::parseDriveNodeId('drive/812'));
        self::assertNull(BrowserDownloadConversationFilesService::parseDriveNodeId('web/x.png'));
    }

    protected function buildFile(int $id, string $state, ?string $drivePath, ?string $driveReference): BrowserDownloadFile
    {
        $browserDownloadFile = new BrowserDownloadFile();
        $browserDownloadFile->id = $id;
        $browserDownloadFile->browserDownloadId = 7;
        $browserDownloadFile->state = $state;
        $browserDownloadFile->drivePath = $drivePath;
        $browserDownloadFile->role = 'html';
        $browserDownloadFile->sourceUrl = 'https://example.com/';
        $browserDownloadFile->getOrigins()->driveReference = $driveReference;
        return $browserDownloadFile;
    }
}
