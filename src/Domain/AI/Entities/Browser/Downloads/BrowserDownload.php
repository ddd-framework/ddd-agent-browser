<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownload;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;

/**
 * One download job: a page (or several), a whole site or files, saved into the own drive of the agent space. The
 * rows of the job are its bookkeeping (state, counters, progress); the files stay in the drive and never expire. A
 * worker run takes a time slice and queues itself again; after a stop it continues at the first open file. A file or
 * page that fails gets its reason, the job goes on. The rows are purged with the sessions (`purge-sessions`).
 *
 * Beside ddd-agents each run section in the worker is a background job of the conversation (`AgentBackgroundJob`,
 * kind `browser.download`, reference = this id): its lifecycle towards the conversation and its one end notification
 * are ddd-agents'. This row keeps the data of the download and its own resumable states STOPPED and STALLED.
 *
 * Rows stored before that move: the column `reportedAt` (when the module wrote its own end signal
 * `BROWSER_DOWNLOAD_ENDED`) is no longer read or written; the schema diff of the host drops it. A RUNNING row without a
 * background job gets one at its next worker slice; ended rows stay as they are.
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBBrowserDownload::class)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['conversationId', 'id'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['state', 'lastProgressAt'])]
class BrowserDownload extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = BrowserDownloadsService::class;

    public const string KIND_PAGE = 'PAGE';
    public const string KIND_SITE = 'SITE';
    public const string KIND_FILES = 'FILES';
    /** The whole rendered page of the session as one folder (`browserSavePageSnapshot`): the renderer's files and manifest */
    public const string KIND_SNAPSHOT = 'SNAPSHOT';
    /** Single files the session's renderer holds: saved assets, logo candidates or files, click downloads */
    public const string KIND_ASSETS = 'ASSETS';

    /** @var string[] The kinds whose files the renderer holds already: stored as named, never deduplicated, no PHP manifest */
    public const array HELD_FILE_KINDS = [self::KIND_SNAPSHOT, self::KIND_ASSETS];

    /** Queued or running (a worker run or the tool call itself) */
    public const string STATE_RUNNING = 'RUNNING';

    /** Every page and file has its outcome */
    public const string STATE_DONE = 'DONE';

    /** Stopped (the operator's `getWebDownload stop`, the admin, the stop hook of its background job, its time limit); `resume` continues */
    public const string STATE_STOPPED = 'STOPPED';

    /** No progress for `stallTimeoutSeconds` (marked by the check of its background job); `resume` continues */
    public const string STATE_STALLED = 'STALLED';

    /** The job could not run at all (no renderer, no drive); the reason says why */
    public const string STATE_FAILED = 'FAILED';

    /** @var string[] Every state of a job */
    public const array STATES = [self::STATE_RUNNING, self::STATE_DONE, self::STATE_STOPPED, self::STATE_STALLED, self::STATE_FAILED];

    public const string VIA_URL = 'url';
    public const string VIA_SESSION = 'session';

    #[NotNull]
    #[Length(max: 8)]
    #[Choice(choices: [self::KIND_PAGE, self::KIND_SITE, self::KIND_FILES, self::KIND_SNAPSHOT, self::KIND_ASSETS])]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $kind = self::KIND_PAGE;

    #[NotNull]
    #[Length(max: 16)]
    #[Choice(choices: [self::STATE_RUNNING, self::STATE_DONE, self::STATE_STOPPED, self::STATE_STALLED, self::STATE_FAILED])]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $state = self::STATE_RUNNING;

    /** @var int|null The conversation that started the job (its end report goes there) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $conversationId = null;

    /** @var int|null The agent space whose drive takes the files */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $agentSpaceId = null;

    /** @var int|null The account the job runs for */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $accountId = null;

    /** @var string|null The sandbox workspace of the starting call (the sink marks its working copy for a pull) */
    #[Length(max: 128)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $workspaceKey = null;

    /** @var string|null The tool that started the job */
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $toolName = null;

    /** @var string|null The start URL (a site), the first URL (pages, files); null: the page of the browser session */
    #[Length(max: 2048)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $startUrl = null;

    /** @var string|null `url` (own renderer session) or `session` (the conversation's session as it is now) */
    #[Length(max: 8)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $via = self::VIA_URL;

    /** @var string|null The site folder in the drive (`<web root>/<domain>`), or the folder the operator named */
    #[Length(max: 1024)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $folderPath = null;

    /** @var BrowserDownloadParameters|null What the operator asked for (parts, pictures, device, site limits) */
    public ?BrowserDownloadParameters $parameters = null;

    /** @var string|null The renderer session key the job drives (one per job; a new one when it is gone) */
    #[Length(max: 128)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $sessionKey = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $pageCount = 0;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $pagesDone = 0;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $fileCount = 0;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $filesDone = 0;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $failedCount = 0;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $bytesStored = 0;

    /** @var string|null Why the job failed, stalled or was stopped */
    #[Length(max: 1000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $reason = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $lastProgressAt = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $finishedAt = null;

    public function getParameters(): BrowserDownloadParameters
    {
        $this->parameters ??= new BrowserDownloadParameters();
        return $this->parameters;
    }

    public function isRunning(): bool
    {
        return $this->state === self::STATE_RUNNING;
    }

    /** Whether the job stores files the session's renderer holds already ({@see self::HELD_FILE_KINDS}) */
    public function isOfHeldFiles(): bool
    {
        return in_array($this->kind, self::HELD_FILE_KINDS, true);
    }

    public function isFinished(): bool
    {
        return in_array($this->state, [self::STATE_DONE, self::STATE_FAILED], true);
    }

    /** The id the tools show (`dl-42`) */
    public function getPublicKey(): string
    {
        return 'dl-' . (int)$this->id;
    }

    public static function parsePublicKey(string $publicKey): ?int
    {
        return preg_match('/^(?:dl-)?(\d{1,18})$/', trim($publicKey), $matches) === 1 ? (int)$matches[1] : null;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->id ?? spl_object_id($this));
    }
}
