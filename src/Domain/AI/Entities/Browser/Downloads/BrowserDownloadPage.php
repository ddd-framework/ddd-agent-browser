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
use DDD\Domain\AI\Entities\Browser\Captures\BrowserCapture;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadPage;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;

/**
 * One page of a download job: its URL, link depth, state, HTTP status, title, folder and reason. A site job adds a
 * row per new normalized URL (each URL once); a page whose text hash is known already is not followed further.
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBBrowserDownloadPage::class)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['browserDownloadId', 'state', 'id'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['browserDownloadId', 'urlHash'])]
class BrowserDownloadPage extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = BrowserDownloadPagesService::class;

    public const string STATE_PENDING = 'PENDING';
    public const string STATE_CAPTURED = 'CAPTURED';
    public const string STATE_DONE = 'DONE';
    public const string STATE_FAILED = 'FAILED';

    /** A page whose text equals a saved page (a calendar, a filter permutation): saved, links not followed */
    public const string STATE_REPEATED = 'REPEATED';

    #[NotNull]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $browserDownloadId = null;

    /** @var int|null The account the job runs for */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $accountId = null;

    #[NotNull]
    #[Length(max: 2048)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $url = null;

    /** @var string|null SHA-256 of the normalized URL (the unique key per job) */
    #[NotNull]
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $urlHash = null;

    #[Length(max: 2048)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $finalUrl = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $depth = 0;

    #[NotNull]
    #[Length(max: 16)]
    #[Choice(choices: [self::STATE_PENDING, self::STATE_CAPTURED, self::STATE_DONE, self::STATE_FAILED, self::STATE_REPEATED])]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $state = self::STATE_PENDING;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $statusCode = null;

    /** @var string|null The page title (third-party text) */
    #[Length(max: 512)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $title = null;

    /** @var string|null `<web root>/<domain>/pages/<slug>` */
    #[Length(max: 1024)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $folderPath = null;

    /** @var string|null SHA-256 of the page text (the loop guard of a site) */
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX)]
    public ?string $textHash = null;

    /** @var string|null The renderer's capture id while the page's held files are taken */
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $captureId = null;

    /** @var BrowserCapture|null The capture as the renderer answered it (for the manifest; cleared when the page is done) */
    public ?BrowserCapture $capture = null;

    #[Length(max: 1000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $reason = null;

    public function isOpen(): bool
    {
        return in_array($this->state, [self::STATE_PENDING, self::STATE_CAPTURED], true);
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->id ?? spl_object_id($this));
    }
}
