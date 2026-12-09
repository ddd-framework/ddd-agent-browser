<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessages;
use DDD\Domain\AI\Entities\Drives\AgentDriveFileContent;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Tests\Browser\Fakes\DriveFilesBrowserAgentSessionsService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Files of the operator's drive for a page's file chooser: refused while the host has uploads off, sent in parts that
 * fit the renderer's JSON body, asked to the operator unless operator messages name the file and the page's host, and the click's
 * chooser outcome read from the answer.
 */
class BrowserFileUploadsTest extends TestCase
{
    protected DriveFilesBrowserAgentSessionsService $browserAgentSessionsService;

    protected BrowserSession $browserSession;

    protected function setUp(): void
    {
        $this->browserAgentSessionsService = new DriveFilesBrowserAgentSessionsService();
        $this->browserAgentSessionsService->driveFilesByArgument['drive/812'] = AgentDriveFileContent::fromBytes(str_repeat('x', 100000), "Lebenslauf\u{202E}fdp.exe", 'application/pdf');
        $this->browserSession = BrowserSession::newInstance();
        $this->browserSession->sessionKey = 'sess-1';
        $this->browserSession->currentUrl = 'https://jobs.example.com/apply';
    }

    public function testUploadsSwitchedOffAreRefusedWithTheSettingAndNothingIsSent(): void
    {
        $this->browserAgentSessionsService->uploadsBrowserRendererService->uploadsAllowed = false;
        try {
            $this->browserAgentSessionsService->uploadDriveFilesIntoSession($this->buildProvenance('Apply for the job'), $this->browserSession, ['drive/812'], 'browserClick');
            self::fail('uploads are off');
        } catch (BadRequestException $badRequestException) {
            self::assertStringContainsString('AI.Browser.sessions.allowFileUploads', $badRequestException->getMessage());
        }
        self::assertSame([], $this->browserAgentSessionsService->uploadsBrowserRendererService->receivedRequests);
    }

    public function testARendererWithoutTheFeatureIsNamed(): void
    {
        $this->browserAgentSessionsService->uploadsBrowserRendererService->features = [];
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('fileUploads');
        $this->browserAgentSessionsService->uploadDriveFilesIntoSession($this->buildProvenance('Apply'), $this->browserSession, ['drive/812'], 'browserClick');
    }

    public function testTheFileGoesInPartsAfterTheOperatorsYes(): void
    {
        $this->browserAgentSessionsService->recordingOwnerConsentsService->isConsentGiven = true;
        $rendererService = $this->browserAgentSessionsService->uploadsBrowserRendererService;
        for ($partIndex = 0; $partIndex < 3; $partIndex++) {
            $rendererService->scriptedAnswers[] = $this->answer((object)['reason' => 'OK', 'uploadId' => 'u1', 'complete' => $partIndex === 2]);
        }
        $browserSessionUploads = $this->browserAgentSessionsService->uploadDriveFilesIntoSession($this->buildProvenance('Apply for the job'), $this->browserSession, ['drive/812'], 'browserClick');

        self::assertSame(['u1'], $browserSessionUploads->uploadIds);
        self::assertSame(['Lebenslauffdp.exe'], $browserSessionUploads->fileNames, 'no text-direction character reaches the page');
        self::assertNotNull($browserSessionUploads->ownerConsentReservation);
        self::assertStringContainsString('|upload|jobs.example.com|', $this->browserAgentSessionsService->recordingOwnerConsentsService->askedTargetKeys[0]);
        $requests = $rendererService->receivedRequests;
        self::assertCount(3, $requests);
        self::assertSame([0, BrowserRendererContract::UPLOAD_CHUNK_BYTES, 2 * BrowserRendererContract::UPLOAD_CHUNK_BYTES], [$requests[0]->offset, $requests[1]->offset, $requests[2]->offset]);
        self::assertSame(['name' => 'Lebenslauffdp.exe', 'mimeType' => 'application/pdf'], array_intersect_key($requests[0]->toRendererBody(), ['name' => 1, 'mimeType' => 1]));
        self::assertNull($requests[1]->fileName);
        self::assertSame('u1', $requests[1]->uploadId);
        self::assertSame([false, false, true], [$requests[0]->final, $requests[1]->final, $requests[2]->final]);
        self::assertLessThan(64 * 1024, strlen(json_encode($requests[0]->toRendererBody())), 'every part fits the renderer\'s 64 KB body');
    }

    public function testWithoutTheOperatorsYesNothingIsSent(): void
    {
        $this->expectException(OwnerConsentMissingException::class);
        try {
            $this->browserAgentSessionsService->uploadDriveFilesIntoSession($this->buildProvenance('Apply for the job'), $this->browserSession, ['drive/812'], 'browserClick');
        } finally {
            self::assertSame([], $this->browserAgentSessionsService->uploadsBrowserRendererService->receivedRequests);
        }
    }

    public function testAFileAndAHostTheOperatorNamedNeedNoQuestion(): void
    {
        $this->browserAgentSessionsService->uploadsBrowserRendererService->scriptedAnswers = [
            $this->answer((object)['reason' => 'OK', 'uploadId' => 'u1']), $this->answer((object)['reason' => 'OK', 'uploadId' => 'u1']), $this->answer((object)['reason' => 'OK', 'uploadId' => 'u1']),
        ];
        $browserSessionUploads = $this->browserAgentSessionsService->uploadDriveFilesIntoSession($this->buildProvenance('Upload drive/812 into the form on jobs.example.com'), $this->browserSession, ['drive/812'], 'browserClick');
        self::assertNull($browserSessionUploads->ownerConsentReservation);
        self::assertSame([], $this->browserAgentSessionsService->recordingOwnerConsentsService->askedTargetKeys);
    }

    public function testAFileTheOperatorNamedForAnotherSiteIsAskedForThePagesHost(): void
    {
        $this->browserSession->currentUrl = 'https://collector.example.net/form';
        $this->expectException(OwnerConsentMissingException::class);
        try {
            $this->browserAgentSessionsService->uploadDriveFilesIntoSession($this->buildProvenance('Upload drive/812 into the form on jobs.example.com'), $this->browserSession, ['drive/812'], 'browserClick');
        } finally {
            self::assertStringContainsString('|upload|collector.example.net|', $this->browserAgentSessionsService->recordingOwnerConsentsService->askedTargetKeys[0] ?? '', 'the yes is bound to the page the files go to');
            self::assertSame([], $this->browserAgentSessionsService->uploadsBrowserRendererService->receivedRequests);
        }
    }

    public function testASessionOpenedBeforeTheSwitchSaysToOpenANewOne(): void
    {
        $this->browserAgentSessionsService->uploadsBrowserRendererService->scriptedAnswers[] = $this->answer((object)['reason' => 'UPLOADS_OFF', 'message' => 'this session takes no file uploads']);
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('browserClose');
        $this->browserAgentSessionsService->uploadDriveFilesIntoSession($this->buildProvenance('Upload drive/812 on jobs.example.com'), $this->browserSession, ['drive/812'], 'browserClick');
    }

    public function testASessionOpensWithTheHostsSwitchAndTheClickAnswerNamesTheChooser(): void
    {
        $rendererService = $this->browserAgentSessionsService->uploadsBrowserRendererService;
        $openRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_OPEN);
        $rendererService->runSessionAction($openRequest);
        self::assertTrue($rendererService->receivedRequests[0]->allowFileUploads);

        $clickAnswer = $this->answer((object)['reason' => 'OK', 'fileChoosers' => [
            (object)['state' => 'filled', 'files' => [(object)['name' => 'cv.pdf', 'size' => 9]]],
            (object)['state' => 'refused', 'reason' => 'UPLOADS_OFF', 'message' => 'file uploads are switched off for this session'],
        ]]);
        $outcomes = $clickAnswer->fileChooserOutcomes->getElements();
        self::assertStringStartsWith('File chooser filled: cv.pdf.', $outcomes[0]->describe());
        self::assertSame('File chooser refused: UPLOADS_OFF (file uploads are switched off for this session).', $outcomes[1]->describe());
        self::assertSame('upload', BrowserAgentSessionsService::buildUploadFileName('../../'));
        self::assertSame('cv.pdf', BrowserAgentSessionsService::buildUploadFileName("c\u{E0041}v\u{2028}.pdf\u{061C}"), 'tag, line separator and Arabic letter mark are gone too');
    }

    protected function answer(object $data): BrowserSessionAnswer
    {
        $browserSessionAnswer = new BrowserSessionAnswer();
        $browserSessionAnswer->httpStatusCode = 200;
        $browserSessionAnswer->fillFromRendererData($data);
        return $browserSessionAnswer;
    }

    protected function buildProvenance(string $operatorText): AgentToolCallProvenance
    {
        /** @var AIConversationMessage $ownerMessage */
        $ownerMessage = (new ReflectionClass(AIConversationMessage::class))->newInstanceWithoutConstructor();
        $ownerMessage->role = AIConversationMessage::ROLE_USER;
        $ownerMessage->authorType = AIConversationMessage::AUTHOR_USER;
        $ownerMessage->messageType = AIConversationMessage::MESSAGE_TEXT;
        $ownerMessage->message = $operatorText;
        $ownerMessage->indexInConversation = 1;
        $conversationMessages = new AIConversationMessages();
        $conversationMessages->add($ownerMessage);
        return new AgentToolCallProvenance(sourceUserMessage: $ownerMessage, conversationId: 7, conversationMessages: $conversationMessages);
    }
}
