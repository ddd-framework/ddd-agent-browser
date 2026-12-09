<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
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
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFile;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;

/**
 * One file of a download job: the page it belongs to (none for `saveWebFile`), source URL, role, name, hash, size,
 * the bytes transferred so far (a large file continues at that offset), state, drive path and reason.
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBBrowserDownloadFile::class)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['browserDownloadId', 'state', 'id'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['browserDownloadPageId'])]
class BrowserDownloadFile extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = BrowserDownloadFilesService::class;

    public const string STATE_PENDING = 'PENDING';

    /** Bytes are arriving (a stream; `bytesTransferred` is the offset to continue at) */
    public const string STATE_TRANSFERRING = 'TRANSFERRING';

    public const string STATE_STORED = 'stored';
    public const string STATE_DUPLICATE = 'duplicate';

    /** Stored, the drive's malware scan has not decided yet: the file stays locked until it is clean */
    public const string STATE_SCAN_PENDING = 'scanPending';

    /** Stored, but too large for the drive's malware scan: nobody can read it until a scan with a higher limit releases it */
    public const string STATE_LOCKED = 'locked';

    /** @var string[] Every state of a file */
    public const array STATES = [self::STATE_PENDING, self::STATE_TRANSFERRING, self::STATE_STORED, self::STATE_DUPLICATE, self::STATE_SCAN_PENDING, self::STATE_LOCKED, self::STATE_QUARANTINED, self::STATE_FAILED];

    /** @var string[] The states of a file whose bytes the drive holds (the job's own dedupe finds them; their bytes count as stored) */
    public const array STORED_STATES = [self::STATE_STORED, self::STATE_SCAN_PENDING, self::STATE_LOCKED];
    public const string STATE_QUARANTINED = 'quarantined';
    public const string STATE_FAILED = 'failed';

    /** @var string The role of a page's `page.md`, a file PHP makes from the page's HTML (the renderer's roles: {@see BrowserCaptureFile}) */
    public const string ROLE_TEXT = 'text';

    /**
     * @var string The role of a page's `manifest.json`, which PHP writes when the page is done; its row keeps the path the
     *      drive answered (rows of pages done before 0.9.2 have none: the answers name `<page folder>/manifest.json`)
     */
    public const string ROLE_MANIFEST = 'manifest';

    /** @var string[] The roles of the files kept in a page's own folder (the other files of a site go to `assets/`) */
    public const array PAGE_FOLDER_ROLES = [BrowserCaptureFile::ROLE_HTML, BrowserCaptureFile::ROLE_SCREENSHOT, self::ROLE_TEXT, self::ROLE_MANIFEST];

    #[NotNull]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $browserDownloadId = null;

    /** @var int|null The page the file was found on; null for a file of `saveWebFile` */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $browserDownloadPageId = null;

    /** @var int|null The account the job runs for */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $accountId = null;

    /** @var string|null The renderer's file id in the page's capture (`f12`) */
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $captureFileId = null;

    #[Length(max: 2048)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $sourceUrl = null;

    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $role = null;

    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $name = null;

    /** @var string|null The type from the bytes */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contentType = null;

    /** @var string|null The type the source claimed */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $claimedType = null;

    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $sha256 = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $sizeBytes = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $bytesTransferred = 0;

    /** @var bool Whether the renderer holds the bytes (taken with `files`), otherwise streamed by URL */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public bool $isHeld = false;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $width = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $height = null;

    /** @var string|null The alt text (third-party text) */
    #[Length(max: 1000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $alt = null;

    /** @var BrowserDownloadFileOrigins|null Where the page uses the file and every further URL of the same bytes */
    public ?BrowserDownloadFileOrigins $origins = null;

    #[NotNull]
    #[Length(max: 16)]
    #[Choice(choices: [self::STATE_PENDING, self::STATE_TRANSFERRING, self::STATE_STORED, self::STATE_DUPLICATE, self::STATE_SCAN_PENDING, self::STATE_LOCKED, self::STATE_QUARANTINED, self::STATE_FAILED])]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $state = self::STATE_PENDING;

    /** @var string|null The path in the drive */
    #[Length(max: 1024)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $drivePath = null;

    #[Length(max: 1000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $reason = null;

    public function isOpen(): bool
    {
        return in_array($this->state, [self::STATE_PENDING, self::STATE_TRANSFERRING], true);
    }

    /** @return string[] */
    public function getSourceUrls(): array
    {
        return array_values(array_unique(array_filter([$this->sourceUrl, ...$this->getOrigins()->otherSourceUrls], 'is_string')));
    }

    /** The stored file's reference in the drive (`drive/812`); null when the sink named none */
    public function getDriveReference(): ?string
    {
        return $this->origins?->driveReference;
    }

    /** Whether the file is a picture (by its role or by the type read from its bytes) */
    public function isPicture(): bool
    {
        return in_array($this->role, [...BrowserCaptureFile::PICTURE_ROLES, 'svg'], true)
            || str_starts_with((string)$this->contentType, 'image/');
    }

    public function getOrigins(): BrowserDownloadFileOrigins
    {
        $this->origins ??= new BrowserDownloadFileOrigins();
        return $this->origins;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->id ?? spl_object_id($this));
    }
}
