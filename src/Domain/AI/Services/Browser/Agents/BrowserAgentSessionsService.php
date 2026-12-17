<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentRequest;
use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservation;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\AIConversations;
use DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessages;
use DDD\Domain\AI\Exceptions\Conversations\OwnerConsentMissingException;
use DDD\Domain\AI\Services\Conversations\Agent\OwnerConsentsService;
use DDD\Domain\AI\Services\Conversations\AIConversationsService;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Origins\BrowserOriginTexts;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserFileChooserOutcome;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSubmission;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionUploads;
use DDD\Domain\AI\Entities\Drives\AgentDriveFileContent;
use DDD\Domain\AI\Services\Drives\AgentDriveFileContentReader;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionEvent;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Services\Browser\BrowserAccessService;
use DDD\Domain\AI\Services\Browser\BrowserOriginRulesService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Domain\AI\Services\Browser\BrowserSessionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Untrusted\UnsafeNameCharacters;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The agent side of the browser sessions: who may browse, the session of the call's conversation, a session action
 * with its log, the origin rules for a model-written URL or text (operator consent otherwise), and the operator's
 * release of a submission the renderer stopped.
 */
class BrowserAgentSessionsService extends Service
{
    /**
     * Refuses a call that may not browse interactively: sessions off, or no account (a host's override may refuse more).
     * @throws ForbiddenException
     */
    public function requireInteractiveBrowsing(): void
    {
        $browserAccessService = $this->getBrowserAccessService();
        if (!$browserAccessService->areSessionsEnabled()) {
            throw new ForbiddenException('Interactive browsing is switched off on this platform (AI.Browser.sessions.enabled).');
        }
        if (!$browserAccessService->isInteractiveBrowsingAllowed(AuthService::instance()->getAccount())) {
            throw new ForbiddenException('Interactive browsing is not allowed for this account: nothing was opened. Use the page tools (markdown, screenshot) instead.');
        }
    }

    /**
     * The session of the call's conversation (the root of its delegation tree): the open one, or a new one.
     * @param AgentToolCallProvenance|null $callProvenance
     * @param bool $startWhenNone false: refuse when the conversation has no open session
     * @return BrowserSession
     * @throws BadRequestException
     */
    public function findSessionOfCall(?AgentToolCallProvenance $callProvenance, bool $startWhenNone): BrowserSession
    {
        $conversationId = $callProvenance?->getTreeRootConversationIdForToolCall();
        if ($conversationId === null) {
            throw new BadRequestException('A browser session belongs to an agent conversation; this call has none.');
        }
        $browserSessionsService = $this->getBrowserSessionsService();
        if (!$startWhenNone) {
            $browserSession = $browserSessionsService->findOpenSessionOfConversation($conversationId);
            if ($browserSession === null || $browserSession->sessionKey === null) {
                throw new BadRequestException('No browser session is open in this conversation: open a page with browserNavigate first.');
            }
            return $browserSession;
        }
        return $browserSessionsService->findOrStartSessionOfConversation(
            $conversationId,
            $callProvenance?->agentSpaceId,
            $callProvenance?->getConversationOwnerAccountIdOrAuthAccountId(AuthService::instance()->getAccount()?->id)
        );
    }

    /**
     * Runs a session action for the session, applies the answer to it and logs it.
     * @param BrowserSession $browserSession
     * @param BrowserSessionRequest $browserSessionRequest
     * @param string $toolName
     * @return BrowserSessionAnswer
     */
    public function runAction(BrowserSession $browserSession, BrowserSessionRequest $browserSessionRequest, string $toolName): BrowserSessionAnswer
    {
        if ($browserSessionRequest->sessionKey === null && $browserSessionRequest->action !== BrowserRendererContract::SESSION_ACTION_NAVIGATE) {
            $browserSessionRequest->sessionKey = $browserSession->sessionKey;
        }
        $browserSessionAnswer = $this->getBrowserRendererService()->runSessionAction($browserSessionRequest);
        $browserSessionsService = $this->getBrowserSessionsService();
        $browserSessionsService->applyAnswerToSession($browserSession, $browserSessionAnswer);
        $this->recordActionEvent($browserSession, $browserSessionRequest, $browserSessionAnswer, $toolName);
        return $browserSessionAnswer;
    }

    /**
     * The renderer's act and its submission rule: a submission the renderer stopped runs only after the operator's yes,
     * then exactly once with the renderer's release token.
     * @param AgentToolCallProvenance|null $callProvenance
     * @param BrowserSession $browserSession
     * @param BrowserSessionRequest $browserSessionRequest
     * @param string $toolName
     * @return BrowserSessionAnswer
     * @throws OwnerConsentMissingException
     */
    public function runActWithSubmissionRule(
        ?AgentToolCallProvenance $callProvenance,
        BrowserSession $browserSession,
        BrowserSessionRequest $browserSessionRequest,
        string $toolName
    ): BrowserSessionAnswer {
        $browserSessionAnswer = $this->runAction($browserSession, $browserSessionRequest, $toolName);
        if ($browserSessionAnswer->reason !== BrowserRendererContract::REASON_CONSENT_REQUIRED) {
            return $browserSessionAnswer;
        }
        $browserSubmission = null;
        foreach ($browserSessionAnswer->submissions?->getElements() ?? [] as $candidateSubmission) {
            if ($candidateSubmission->isReleasable()) {
                $browserSubmission = $candidateSubmission;
                break;
            }
        }
        if (!$browserSubmission instanceof BrowserSubmission) {
            // only dropped requests: no release exists, nothing to ask (the answer text says so)
            $this->getBrowserSessionsService()->recordEvent($browserSession, BrowserSessionEvent::EVENT_REFUSED, $toolName, $browserSessionAnswer->finalUrl, 'typed text to another site dropped by the renderer');
            return $browserSessionAnswer;
        }
        $ownerConsentsService = $this->getOwnerConsentsService();
        $ownerConsentReservation = $ownerConsentsService->reserveOwnerConsentForStep($callProvenance, OwnerConsentRequest::forAction(
            $toolName,
            'send data from a web form',
            $browserSubmission->buildDescription(),
            'the page receives these values; this cannot be taken back',
            $toolName . '|' . $browserSubmission->buildConsentKey()
        ));
        if (!$ownerConsentReservation->isWriteAllowed()) {
            $this->getBrowserSessionsService()->recordEvent($browserSession, BrowserSessionEvent::EVENT_CONSENT_REQUIRED, $toolName, $browserSubmission->target, $browserSubmission->buildDescription());
            throw new OwnerConsentMissingException(
                'The page wants to send data: ' . $browserSubmission->buildDescription() . '. Nothing was sent. '
                . $ownerConsentReservation->buildModelFacingText()
                . ' After the operator\'s yes, repeat exactly this action.'
            );
        }
        $releasingRequest = clone $browserSessionRequest;
        $releasingRequest->releaseToken = $browserSubmission->releaseToken;
        $releasedAnswer = $this->runAction($browserSession, $releasingRequest, $toolName);
        $ownerConsentsService->markConsentUsed($callProvenance, $ownerConsentReservation);
        $this->getBrowserSessionsService()->recordEvent($browserSession, BrowserSessionEvent::EVENT_SUBMISSION_RELEASED, $toolName, $browserSubmission->target, $browserSubmission->buildDescription());
        return $releasedAnswer;
    }

    /**
     * The origin rule for a URL the model wants to open: known (a known host of the agent space, an operator message,
     * the start page of a host an operator message or a tool result names, a result) runs; anything else needs the
     * operator's consent.
     * @param AgentToolCallProvenance|null $callProvenance
     * @param string $url
     * @param string $toolName
     * @return OwnerConsentReservation|null the reservation to mark used after the navigation; null when no consent was needed
     * @throws OwnerConsentMissingException
     */
    public function requireKnownOriginOfUrl(?AgentToolCallProvenance $callProvenance, string $url, string $toolName): ?OwnerConsentReservation
    {
        if ($this->getBrowserOriginRulesService()->isUrlOfKnownOrigin($url, $this->buildOriginTexts($callProvenance))) {
            return null;
        }
        $host = $this->getBrowserOriginRulesService()->extractHost($url) ?? $url;
        return $this->getOwnerConsentsService()->requireOwnerConsentForStep($callProvenance, OwnerConsentRequest::forAction(
            $toolName,
            'open an address the operator did not give',
            $url,
            'the address is sent to ' . $host . '; it may carry facts from this conversation',
            $toolName . '|' . $url
        ));
    }

    /**
     * The origin rule for a text the model wants to type: the operator's own words run; anything else needs consent.
     * @param AgentToolCallProvenance|null $callProvenance
     * @param string $text
     * @param string|null $pageUrl
     * @param string $toolName
     * @return OwnerConsentReservation|null
     * @throws OwnerConsentMissingException
     */
    public function requireKnownOriginOfText(?AgentToolCallProvenance $callProvenance, string $text, ?string $pageUrl, string $toolName): ?OwnerConsentReservation
    {
        if ($this->getBrowserOriginRulesService()->isTextFromOperator($text, $this->buildOriginTexts($callProvenance))) {
            return null;
        }
        $host = $pageUrl !== null ? ($this->getBrowserOriginRulesService()->extractHost($pageUrl) ?? $pageUrl) : 'the page';
        return $this->getOwnerConsentsService()->requireOwnerConsentForStep($callProvenance, OwnerConsentRequest::forAction(
            $toolName,
            'type a text the operator did not give',
            '"' . $text . '" on ' . $host,
            'the text goes to ' . $host,
            $toolName . '|' . $host . '|' . hash('sha256', $text)
        ));
    }

    /** @var string The ddd-agents service that resolves drive references and paths of a call */
    protected const string DRIVE_STORES_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveStoresService';

    /**
     * Hands files of the operator's drive to the session for the file chooser of the next click: refused while the host
     * has uploads off (`AI.Browser.sessions.allowFileUploads`) or the renderer cannot take them; each file read through
     * its drive store under the call's rights (at most `AI.Browser.sessions.maxUploadBytes`); the operator confirms the
     * files and the target unless an operator message names every file; then the bytes go to the renderer in parts.
     * The page only gets them when the click opens a file chooser; from then on its scripts can read them and send them
     * without a form, so the operator's yes before the choice is the control (a form's submission asks again).
     * @param string[] $fileArguments Drive references (`drive/812`) or paths of the own drive
     * @throws BadRequestException
     */
    public function uploadDriveFilesIntoSession(AgentToolCallProvenance $callProvenance, BrowserSession $browserSession, array $fileArguments, string $toolName): BrowserSessionUploads
    {
        $browserRendererService = $this->getBrowserRendererService();
        if (!$browserRendererService->allowsFileUploads()) {
            throw new BadRequestException('File uploads are switched off on this platform (AI.Browser.sessions.allowFileUploads): nothing was chosen or clicked. Tell the operator to upload the file on the page themselves.');
        }
        if (!$browserRendererService->hasSessionFeature(BrowserRendererContract::FEATURE_FILE_UPLOADS)) {
            throw new BadRequestException('The browser renderer of this platform cannot fill file fields yet (feature fileUploads): nothing was chosen or clicked.');
        }
        if ($fileArguments === [] || count($fileArguments) > static::MAX_UPLOAD_FILES_PER_CLICK) {
            throw new BadRequestException('`upload` takes 1–' . static::MAX_UPLOAD_FILES_PER_CLICK . ' files of the own drive (drive/812 or a path).');
        }
        $agentDriveFileContents = [];
        foreach ($fileArguments as $fileArgument) {
            $agentDriveFileContents[] = $this->readDriveFileForUpload($callProvenance, trim((string)$fileArgument));
        }
        $browserSessionUploads = new BrowserSessionUploads();
        foreach ($agentDriveFileContents as $agentDriveFileContent) {
            $browserSessionUploads->fileNames[] = static::buildUploadFileName($agentDriveFileContent->fileName);
        }
        $browserSessionUploads->ownerConsentReservation = $this->requireConsentForUpload($callProvenance, $fileArguments, $browserSessionUploads->fileNames, $agentDriveFileContents, $browserSession->currentUrl, $toolName);
        foreach ($agentDriveFileContents as $fileIndex => $agentDriveFileContent) {
            $browserSessionUploads->uploadIds[] = $this->sendUploadToRenderer($browserSession, $agentDriveFileContent, $browserSessionUploads->fileNames[$fileIndex], $toolName);
        }
        return $browserSessionUploads;
    }

    /** @var int Files one click may choose (the renderer's default `RENDER_UPLOAD_MAX_FILES_PER_CLICK`) */
    public const int MAX_UPLOAD_FILES_PER_CLICK = 5;

    /**
     * One file of the operator's drive with its bytes, read by its store under the call's rights.
     * @throws BadRequestException
     */
    protected function readDriveFileForUpload(AgentToolCallProvenance $callProvenance, string $fileArgument): AgentDriveFileContent
    {
        if (!class_exists(static::DRIVE_STORES_SERVICE_CLASS)) {
            throw new BadRequestException('This platform has no drive the browser can read files from: nothing was chosen or clicked.');
        }
        /** @var AgentDriveStoresService $agentDriveStoresService */
        $agentDriveStoresService = DDDService::instance()->getService(AgentDriveStoresService::class);
        $agentDrivePath = $agentDriveStoresService->resolveDrivePath($agentDriveStoresService->findMountsOfCall($callProvenance), $fileArgument);
        $agentDriveStore = $agentDriveStoresService->requireDriveStoreOfPath($agentDrivePath);
        if (!$agentDriveStore instanceof AgentDriveFileContentReader) {
            throw new BadRequestException('The files of ' . $fileArgument . ' cannot be read here: nothing was chosen or clicked.');
        }
        $maxUploadBytes = $this->getBrowserAccessService()->getMaxUploadBytes();
        $agentDriveFileContent = $agentDriveStore->readDriveFileContent($callProvenance, $agentDrivePath, $maxUploadBytes);
        if ($agentDriveFileContent->sizeBytes > $maxUploadBytes) {
            throw new BadRequestException($fileArgument . ' has ' . $agentDriveFileContent->sizeBytes . ' bytes; an upload may have at most ' . $maxUploadBytes . ' (AI.Browser.sessions.maxUploadBytes): nothing was chosen or clicked.');
        }
        return $agentDriveFileContent;
    }

    /**
     * The name the page sees: the file's own name without a path and without the characters Core refuses in names
     * people read ({@see UnsafeNameCharacters::UNSAFE_NAME_CHARACTERS_PATTERN}: control, text-direction, invisible, tags)
     */
    public static function buildUploadFileName(string $fileName): string
    {
        $baseName = basename(str_replace('\\', '/', $fileName));
        $safeName = trim((string)preg_replace(UnsafeNameCharacters::UNSAFE_NAME_CHARACTERS_PATTERN, '', $baseName));
        return $safeName !== '' && $safeName !== '.' && $safeName !== '..' ? mb_substr($safeName, 0, 200) : 'upload';
    }

    /**
     * The operator's yes before files of the drive go to a page, bound to the files and the page's host: once chosen, the
     * page's scripts can read a file and send it anywhere before any form is sent, so this yes is the control. None
     * needed only when operator messages name every file AND the page's host.
     * @param string[] $fileArguments
     * @param string[] $fileNames
     * @param AgentDriveFileContent[] $agentDriveFileContents
     */
    protected function requireConsentForUpload(AgentToolCallProvenance $callProvenance, array $fileArguments, array $fileNames, array $agentDriveFileContents, ?string $pageUrl, string $toolName): ?OwnerConsentReservation
    {
        $browserOriginRulesService = $this->getBrowserOriginRulesService();
        $browserOriginTexts = $this->buildOriginTexts($callProvenance);
        $pageHost = $pageUrl !== null ? $browserOriginRulesService->extractHost($pageUrl) : null;
        $namedByOperator = $pageHost !== null && $browserOriginRulesService->isHostNamedByOperator($pageHost, $browserOriginTexts);
        foreach ($fileArguments as $fileArgument) {
            if (!$browserOriginRulesService->isTextFromOperator(trim((string)$fileArgument), $browserOriginTexts)) {
                $namedByOperator = false;
            }
        }
        if ($namedByOperator) {
            return null;
        }
        $host = $pageUrl !== null ? ($browserOriginRulesService->extractHost($pageUrl) ?? $pageUrl) : 'the page';
        $fileHashes = [];
        foreach ($agentDriveFileContents as $agentDriveFileContent) {
            $fileHashes[] = $agentDriveFileContent->sha256;
        }
        return $this->getOwnerConsentsService()->requireOwnerConsentForStep($callProvenance, OwnerConsentRequest::forAction(
            $toolName,
            'hand files of the drive to a website',
            implode(', ', $fileNames) . ' into the file field on ' . $host,
            'the page on ' . $host . ' can read the files as soon as they are chosen and send them on',
            $toolName . '|upload|' . $host . '|' . hash('sha256', implode(',', $fileHashes))
        ));
    }

    /**
     * The bytes of one file in parts of {@see BrowserRendererContract::UPLOAD_CHUNK_BYTES}; the renderer's upload id.
     * @throws BadRequestException
     */
    protected function sendUploadToRenderer(BrowserSession $browserSession, AgentDriveFileContent $agentDriveFileContent, string $fileName, string $toolName): string
    {
        $bytes = $agentDriveFileContent->getBytes();
        $uploadId = null;
        $offset = 0;
        do {
            $chunk = substr($bytes, $offset, BrowserRendererContract::UPLOAD_CHUNK_BYTES);
            $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_UPLOAD, $browserSession->sessionKey);
            $browserSessionRequest->uploadId = $uploadId;
            if ($uploadId === null) {
                $browserSessionRequest->fileName = $fileName;
                $browserSessionRequest->mimeType = $agentDriveFileContent->contentType ?? 'application/octet-stream';
            }
            $browserSessionRequest->offset = $offset;
            $browserSessionRequest->content = base64_encode($chunk);
            $offset += strlen($chunk);
            $browserSessionRequest->final = $offset >= strlen($bytes);
            $browserSessionAnswer = $this->runAction($browserSession, $browserSessionRequest, $toolName);
            if ($browserSessionAnswer->reason === BrowserFileChooserOutcome::REASON_UPLOADS_OFF) {
                throw new BadRequestException('This browser session was opened before file uploads were switched on: close it with browserClose, open the page again with browserNavigate and repeat the click. Nothing was chosen or clicked.');
            }
            if (!$browserSessionAnswer->isOk() || $browserSessionAnswer->uploadId === null) {
                throw new BadRequestException($fileName . ' could not be handed to the browser (' . ($browserSessionAnswer->reason ?? $browserSessionAnswer->error ?? 'no answer') . ($browserSessionAnswer->reasonMessage !== null ? ': ' . $browserSessionAnswer->reasonMessage : '') . '). Nothing was clicked.');
            }
            $uploadId = $browserSessionAnswer->uploadId;
        } while ($offset < strlen($bytes));
        return $uploadId;
    }

    public function markConsentUsed(?AgentToolCallProvenance $callProvenance, ?OwnerConsentReservation $ownerConsentReservation): void
    {
        if ($ownerConsentReservation !== null) {
            $this->getOwnerConsentsService()->markConsentUsed($callProvenance, $ownerConsentReservation);
        }
    }

    /**
     * The address a link of the session's newest snapshot points to, by its ref: the ref's subtree in mode
     * interactive, its own line's target (`→ …`), resolved against the page. A ref that is no link, a target cut in the
     * snapshot or a non-http(s) target is refused with what to do instead.
     * @throws BadRequestException
     */
    public function findLinkUrlOfRef(?AgentToolCallProvenance $callProvenance, string $ref, string $toolName): string
    {
        $browserSession = $this->findSessionOfCall($callProvenance, false);
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_SNAPSHOT, $browserSession->sessionKey);
        $browserSessionRequest->mode = 'interactive';
        $browserSessionRequest->ref = $ref;
        $browserSessionRequest->maxChars = 2000;
        $browserSessionAnswer = $this->runAction($browserSession, $browserSessionRequest, $toolName);
        if ($browserSessionAnswer->reason === BrowserRendererContract::REASON_STALE_REF) {
            throw new BadRequestException('STALE_REF: ' . $ref . ' is not in the newest snapshot. Take browserSnapshot (mode interactive) and use a link\'s ref from it.');
        }
        if (!$browserSessionAnswer->isOk()) {
            throw new BadRequestException('The link of ' . $ref . ' could not be read (' . ($browserSessionAnswer->reason ?? $browserSessionAnswer->error ?? 'no answer') . ').');
        }
        $linkTarget = static::findLinkTargetOfRef((string)$browserSessionAnswer->snapshotText, $ref);
        $pageUrl = $browserSessionAnswer->finalUrl ?? $browserSession->currentUrl;
        $linkUrl = $linkTarget !== null ? static::resolveUrlAgainstPage($linkTarget, $pageUrl) : null;
        if ($linkUrl === null) {
            throw new BadRequestException($ref . ' is no link to a file of the page (no http(s) address, or the snapshot cut it): use a link\'s ref, or pass the full address as `url`.');
        }
        return $linkUrl;
    }

    /** The target of the line that carries the ref (`… [ref=e12] → /files/price.pdf`); null when it has none or the snapshot cut it */
    public static function findLinkTargetOfRef(string $snapshotText, string $ref): ?string
    {
        foreach (preg_split('/\R/', $snapshotText) ?: [] as $snapshotLine) {
            if (!str_contains($snapshotLine, '[ref=' . $ref . ']')) {
                continue;
            }
            if (preg_match('/→ (\S+)\s*$/u', $snapshotLine, $matches) !== 1 || str_ends_with($matches[1], '…')) {
                return null;
            }
            return $matches[1];
        }
        return null;
    }

    /** A link target as a snapshot shows it (a path of the page's site, or a full address) as a full http(s) address; null for anything else */
    public static function resolveUrlAgainstPage(string $linkTarget, ?string $pageUrl): ?string
    {
        if (preg_match('~^https?://~i', $linkTarget) === 1) {
            return $linkTarget;
        }
        if (!str_starts_with($linkTarget, '/') || str_starts_with($linkTarget, '//') || $pageUrl === null) {
            return null;
        }
        $scheme = parse_url($pageUrl, PHP_URL_SCHEME);
        $host = parse_url($pageUrl, PHP_URL_HOST);
        if (!is_string($scheme) || !is_string($host) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return null;
        }
        $port = parse_url($pageUrl, PHP_URL_PORT);
        return strtolower($scheme) . '://' . $host . ($port !== null ? ':' . $port : '') . $linkTarget;
    }

    /**
     * The characters one typed text may have: the host's `AI.Browser.sessions.maxTypedTextCharacters`, lowered to the
     * renderer's `limits.maxTypedChars` when an opening answer named it (a longer text the renderer would refuse).
     */
    public function findMaxTypedTextCharacters(): int
    {
        $maxTypedTextCharacters = $this->getBrowserAccessService()->getMaxTypedTextCharacters();
        $rendererMaxTypedCharacters = $this->getBrowserRendererService()->findRendererMaxTypedCharacters();
        return $rendererMaxTypedCharacters !== null ? min($maxTypedTextCharacters, $rendererMaxTypedCharacters) : $maxTypedTextCharacters;
    }

    /** @var string The start of the names of the browser session's tools (`browserNavigate`, `browserSnapshot`, `browserClick`, …) */
    public const string BROWSER_SESSION_TOOL_NAME_PREFIX = 'browser';

    /**
     * The page to send as Referer when a file's address is fetched (saveWebFile): the browser session's page (its
     * current address, http(s), without fragment) when that page showed or linked the address — the address is the
     * link of a ref (`$linkUrl`), lies on the page's own host, or a result of the session's tools showed it in full.
     * Null otherwise (no open session, another site's address no session result showed): then no Referer is sent.
     * The renderer sends it as Chrome would (strict-origin-when-cross-origin: the origin only for another host).
     */
    public function findRefererPageUrlOfShownUrl(?AgentToolCallProvenance $callProvenance, string $url, ?string $linkUrl = null): ?string
    {
        $conversationId = $callProvenance?->getTreeRootConversationIdForToolCall();
        $sessionPageUrl = $conversationId !== null ? $this->getBrowserSessionsService()->findOpenSessionOfConversation($conversationId)?->currentUrl : null;
        if ($sessionPageUrl === null || preg_match('~^https?://~i', $sessionPageUrl) !== 1) {
            return null;
        }
        $refererPageUrl = mb_substr(BrowserAgentAnswersService::removeFragment($sessionPageUrl), 0, 2048);
        if ($linkUrl !== null && $url === $linkUrl) {
            return $refererPageUrl;
        }
        $browserOriginRulesService = $this->getBrowserOriginRulesService();
        $host = $browserOriginRulesService->extractHost($url);
        if ($host !== null && $host === $browserOriginRulesService->extractHost($sessionPageUrl)) {
            return $refererPageUrl;
        }
        $sessionResultTexts = [];
        foreach ($this->findLoadedMessagesOfCall($callProvenance)?->getElements() ?? [] as $conversationMessage) {
            if (isset($conversationMessage->toolCall) && str_starts_with((string)($conversationMessage->toolCall->name ?? ''), static::BROWSER_SESSION_TOOL_NAME_PREFIX)) {
                array_push($sessionResultTexts, ...static::readShownTextsOfToolResult((string)($conversationMessage->toolCall->result ?? '')));
            }
        }
        return $browserOriginRulesService->isUrlShownInOneOfTexts($url, $sessionResultTexts) ? $refererPageUrl : null;
    }

    /**
     * @var string[] Tools whose result is a sub-agent's own answer (model-written text, not a tool's): ddd-agents'
     *      `DelegateTool::NAME`, `CheckDelegationsTool::NAME`, `MessageSubAgentTool::NAME` (names, so an older ddd-agents
     *      without one of the classes loads)
     */
    public const array SUB_AGENT_ANSWER_TOOL_NAMES = ['delegate', 'check_delegations', 'message_sub_agent'];

    /** @var int Levels of delegation children whose tool results are read (a child's child is level 2) */
    public const int MAX_DELEGATION_LEVELS_READ = 3;

    /** @var int Delegation children whose tool results are read at most per call */
    public const int MAX_DELEGATION_CHILDREN_READ = 50;

    /**
     * What the operator wrote, what the tool results of the conversation and of its delegation children showed, and
     * the known hosts of the agent space (the host hook {@see BrowserOriginRulesService::findKnownHostsOfAgentSpace()}).
     * The results of the sub-agent tools (`delegate`, …) are a model's words: kept apart, a host they merely name does
     * not count; the sub-agents' own tool results are read instead.
     * @param AgentToolCallProvenance|null $callProvenance
     * @return BrowserOriginTexts
     */
    public function buildOriginTexts(?AgentToolCallProvenance $callProvenance): BrowserOriginTexts
    {
        $conversationMessages = $this->findLoadedMessagesOfCall($callProvenance);
        $operatorTexts = [];
        $resultTexts = [];
        $subAgentAnswerTexts = [];
        foreach ($conversationMessages?->getElements() ?? [] as $conversationMessage) {
            if ($conversationMessage->isOwnerText()) {
                $operatorTexts[] = (string)($conversationMessage->message ?? '');
            }
            if (isset($conversationMessage->toolCall)) {
                $shownTexts = static::readShownTextsOfToolResult((string)($conversationMessage->toolCall->result ?? ''));
                if (in_array((string)($conversationMessage->toolCall->name ?? ''), static::SUB_AGENT_ANSWER_TOOL_NAMES, true)) {
                    array_push($subAgentAnswerTexts, ...$shownTexts);
                } else {
                    array_push($resultTexts, ...$shownTexts);
                }
            }
        }
        array_push($resultTexts, ...$this->readToolResultTextsOfDelegationChildren($conversationMessages));
        $browserOriginTexts = BrowserOriginTexts::fromTexts($operatorTexts, $resultTexts);
        $browserOriginTexts->subAgentAnswerTexts = $subAgentAnswerTexts;
        $agentSpace = $callProvenance?->agentSpace;
        if ($agentSpace !== null) {
            $browserOriginRulesService = $this->getBrowserOriginRulesService();
            $browserOriginTexts->knownHosts = $browserOriginRulesService->normalizeKnownHosts($browserOriginRulesService->findKnownHostsOfAgentSpace($agentSpace));
        }
        $conversationId = $callProvenance?->getTreeRootConversationIdForToolCall();
        if ($conversationId !== null) {
            $browserOriginTexts->sessionPageUrl = $this->getBrowserSessionsService()->findOpenSessionOfConversation($conversationId)?->currentUrl;
        }
        return $browserOriginTexts;
    }

    /**
     * The tool results of the delegation children the conversation's tool calls started, and of their children (up to
     * {@see MAX_DELEGATION_LEVELS_READ} levels, {@see MAX_DELEGATION_CHILDREN_READ} children), read under the caller's
     * rights. A child's own sub-agent answers are left out (model text); its tool results count like the
     * conversation's own.
     * @return string[]
     */
    protected function readToolResultTextsOfDelegationChildren(?AIConversationMessages $conversationMessages): array
    {
        $toolCallMessageIds = $this->collectToolCallMessageIds($conversationMessages);
        $resultTexts = [];
        $readChildrenCount = 0;
        for ($delegationLevel = 1; $delegationLevel <= static::MAX_DELEGATION_LEVELS_READ && $toolCallMessageIds !== []; $delegationLevel++) {
            $childToolCallMessageIds = [];
            foreach ($this->findDelegationChildrenOfMessages($toolCallMessageIds)->getElements() as $childConversation) {
                if ($readChildrenCount++ >= static::MAX_DELEGATION_CHILDREN_READ) {
                    break 2;
                }
                $childMessages = $childConversation->messages ?? null;
                foreach ($childMessages?->getElements() ?? [] as $childMessage) {
                    if (!isset($childMessage->toolCall) || in_array((string)($childMessage->toolCall->name ?? ''), static::SUB_AGENT_ANSWER_TOOL_NAMES, true)) {
                        continue;
                    }
                    array_push($resultTexts, ...static::readShownTextsOfToolResult((string)($childMessage->toolCall->result ?? '')));
                }
                array_push($childToolCallMessageIds, ...$this->collectToolCallMessageIds($childMessages));
            }
            $toolCallMessageIds = $childToolCallMessageIds;
        }
        return $resultTexts;
    }

    /**
     * The ids of the stored tool-call messages (a delegation child names the message that started it).
     * @return int[]
     */
    protected function collectToolCallMessageIds(?AIConversationMessages $conversationMessages): array
    {
        $toolCallMessageIds = [];
        foreach ($conversationMessages?->getElements() ?? [] as $conversationMessage) {
            if (isset($conversationMessage->toolCall) && isset($conversationMessage->id)) {
                $toolCallMessageIds[] = (int)$conversationMessage->id;
            }
        }
        return $toolCallMessageIds;
    }

    /**
     * The delegation children the given tool-call messages started (ddd-agents, under the caller's read rights).
     * @param int[] $toolCallMessageIds
     */
    protected function findDelegationChildrenOfMessages(array $toolCallMessageIds): AIConversations
    {
        /** @var AIConversationsService $aIConversationsService */
        $aIConversationsService = DDDService::instance()->getService(AIConversationsService::class);
        if (!method_exists($aIConversationsService, 'findDelegationChildrenOfMessages')) {
            return AIConversations::newInstance();
        }
        return $aIConversationsService->findDelegationChildrenOfMessages($toolCallMessageIds);
    }

    /**
     * The texts a stored tool result showed the model. The executor stores a result as the JSON of its MCP response
     * (`{"content":[{"type":"text","text":"…"}],…}`): every address in it is JSON-escaped (`https:\/\/…`) and a line
     * break after it is `\n`, so an address the result showed in full did not match as shown. The text parts and the
     * structured content are read back as the model saw them; the stored text stays as well (a result stored as plain
     * text, an older row).
     *
     * @return string[]
     */
    public static function readShownTextsOfToolResult(string $storedResult): array
    {
        $shownTexts = [$storedResult];
        $decodedResult = json_decode($storedResult, true);
        if (!is_array($decodedResult)) {
            return $shownTexts;
        }
        foreach (is_array($decodedResult['content'] ?? null) ? $decodedResult['content'] : [] as $contentPart) {
            if (is_array($contentPart) && is_string($contentPart['text'] ?? null) && $contentPart['text'] !== '') {
                $shownTexts[] = $contentPart['text'];
            }
        }
        if (is_array($decodedResult['structuredContent'] ?? null)) {
            $structuredContentText = json_encode($decodedResult['structuredContent'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if (is_string($structuredContentText)) {
                $shownTexts[] = $structuredContentText;
            }
        }
        return $shownTexts;
    }

    /**
     * Whose files a tool's file belongs to.
     * @param AgentToolCallProvenance|null $callProvenance
     * @param string $toolName
     * @return BrowserFileSinkContext
     */
    public function buildFileSinkContext(?AgentToolCallProvenance $callProvenance, string $toolName): BrowserFileSinkContext
    {
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->conversationId = $callProvenance?->getTreeRootConversationIdForToolCall();
        $browserFileSinkContext->agentSpaceId = $callProvenance?->agentSpaceId;
        $browserFileSinkContext->accountId = $callProvenance?->getConversationOwnerAccountIdOrAuthAccountId(AuthService::instance()->getAccount()?->id);
        $browserFileSinkContext->workspaceKey = $callProvenance?->workspaceKey;
        $browserFileSinkContext->toolName = $toolName;
        return $browserFileSinkContext;
    }

    protected function recordActionEvent(BrowserSession $browserSession, BrowserSessionRequest $browserSessionRequest, BrowserSessionAnswer $browserSessionAnswer, string $toolName): void
    {
        $browserSessionsService = $this->getBrowserSessionsService();
        if ($browserSessionAnswer->isRendererFault()) {
            $browserSessionsService->recordEvent($browserSession, BrowserSessionEvent::EVENT_REFUSED, $toolName, $browserSessionRequest->url, 'renderer: ' . ($browserSessionAnswer->httpStatusCode ?? 'no answer') . ' ' . $browserSessionAnswer->error);
            return;
        }
        if ($browserSessionAnswer->reason === BrowserRendererContract::REASON_CONSENT_REQUIRED) {
            // the submission rule logs the question or the release itself
            return;
        }
        $refusalReasons = [
            BrowserRendererContract::REASON_BLOCKED, BrowserRendererContract::REASON_BOT_CHALLENGE, BrowserRendererContract::REASON_FIELD_REFUSED,
            BrowserRendererContract::REASON_STALE_REF, BrowserRendererContract::REASON_TIMEOUT,
        ];
        if (in_array($browserSessionAnswer->reason, $refusalReasons, true)) {
            $browserSessionsService->recordEvent($browserSession, BrowserSessionEvent::EVENT_REFUSED, $toolName, $browserSessionRequest->url ?? $browserSessionAnswer->finalUrl, (string)$browserSessionAnswer->reason);
            return;
        }
        $eventType = match (true) {
            $browserSessionRequest->action === BrowserRendererContract::SESSION_ACTION_NAVIGATE => BrowserSessionEvent::EVENT_NAVIGATED,
            $browserSessionRequest->action === BrowserRendererContract::SESSION_ACTION_TABS => BrowserSessionEvent::EVENT_TAB_CHANGED,
            $browserSessionRequest->actAction === 'type' => BrowserSessionEvent::EVENT_TYPED,
            $browserSessionRequest->actAction === 'select' => BrowserSessionEvent::EVENT_SELECTED,
            $browserSessionRequest->actAction === 'press' => BrowserSessionEvent::EVENT_KEY_PRESSED,
            $browserSessionRequest->actAction === 'click' => BrowserSessionEvent::EVENT_CLICKED,
            default => null,
        };
        if ($eventType === BrowserSessionEvent::EVENT_TAB_CHANGED && $browserSessionRequest->tabAction === 'list') {
            return;
        }
        if ($eventType === null && $browserSessionAnswer->navigated !== true) {
            return;
        }
        $detailParts = [];
        if ($browserSessionAnswer->redirects !== []) {
            $detailParts[] = 'redirects: ' . implode(' → ', $browserSessionAnswer->redirects);
        }
        if ($browserSessionRequest->text !== null) {
            $detailParts[] = 'typed: "' . $browserSessionRequest->text . '" into ' . $browserSessionRequest->ref;
        } elseif ($browserSessionRequest->ref !== null) {
            $detailParts[] = 'ref ' . $browserSessionRequest->ref;
        }
        if ($browserSessionRequest->values !== null) {
            $detailParts[] = 'selected: ' . implode(', ', $browserSessionRequest->values);
        }
        if ($browserSessionRequest->releaseToken !== null) {
            $detailParts[] = 'released submission';
        }
        $browserSessionsService->recordEvent(
            $browserSession,
            $eventType ?? BrowserSessionEvent::EVENT_NAVIGATED,
            $toolName,
            $browserSessionAnswer->finalUrl ?? $browserSessionRequest->url,
            $detailParts === [] ? null : implode('; ', $detailParts)
        );
    }

    protected function findLoadedMessagesOfCall(?AgentToolCallProvenance $callProvenance): ?AIConversationMessages
    {
        if ($callProvenance?->conversationMessages !== null) {
            return $callProvenance->conversationMessages;
        }
        $conversation = $callProvenance?->conversation;
        return $conversation instanceof AIConversation && isset($conversation->messages) ? $conversation->messages : null;
    }

    protected function getBrowserAccessService(): BrowserAccessService
    {
        /** @var BrowserAccessService $browserAccessService */
        $browserAccessService = DDDService::instance()->getService(BrowserAccessService::class);
        return $browserAccessService;
    }

    protected function getBrowserSessionsService(): BrowserSessionsService
    {
        /** @var BrowserSessionsService $browserSessionsService */
        $browserSessionsService = DDDService::instance()->getService(BrowserSessionsService::class);
        return $browserSessionsService;
    }

    /** Whether the sessions deployment names `$feature` in `/healthz` (a tool refuses what an older renderer lacks) */
    public function hasRendererFeature(string $feature): bool
    {
        return $this->getBrowserRendererService()->hasSessionFeature($feature);
    }

    protected function getBrowserRendererService(): BrowserRendererService
    {
        /** @var BrowserRendererService $browserRendererService */
        $browserRendererService = DDDService::instance()->getService(BrowserRendererService::class);
        return $browserRendererService;
    }

    protected function getBrowserOriginRulesService(): BrowserOriginRulesService
    {
        /** @var BrowserOriginRulesService $browserOriginRulesService */
        $browserOriginRulesService = DDDService::instance()->getService(BrowserOriginRulesService::class);
        return $browserOriginRulesService;
    }

    protected function getOwnerConsentsService(): OwnerConsentsService
    {
        /** @var OwnerConsentsService $ownerConsentsService */
        $ownerConsentsService = DDDService::instance()->getService(OwnerConsentsService::class);
        return $ownerConsentsService;
    }
}
