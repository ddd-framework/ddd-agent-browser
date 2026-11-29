<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\DB\Browser\Downloads;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'BrowserDownloadFiles')]
class DBBrowserDownloadFileModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'BrowserDownloadFile';

	public const string TABLE_NAME = 'BrowserDownloadFiles';

	public const string ENTITY_CLASS = 'DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile';

	#[ORM\Column(type: 'integer')]
	public int $browserDownloadId;

	#[ORM\Column(type: 'integer')]
	public ?int $browserDownloadPageId;

	#[ORM\Column(type: 'integer')]
	public ?int $accountId;

	#[ORM\Column(type: 'string')]
	public ?string $captureFileId;

	#[ORM\Column(type: 'string')]
	public ?string $sourceUrl;

	#[ORM\Column(type: 'string')]
	public ?string $role;

	#[ORM\Column(type: 'string')]
	public ?string $name;

	#[ORM\Column(type: 'string')]
	public ?string $contentType;

	#[ORM\Column(type: 'string')]
	public ?string $claimedType;

	#[ORM\Column(type: 'string')]
	public ?string $sha256;

	#[ORM\Column(type: 'integer')]
	public ?int $sizeBytes;

	#[ORM\Column(type: 'integer')]
	public ?int $bytesTransferred = 0;

	#[ORM\Column(type: 'boolean')]
	public ?bool $isHeld = false;

	#[ORM\Column(type: 'integer')]
	public ?int $width;

	#[ORM\Column(type: 'integer')]
	public ?int $height;

	#[ORM\Column(type: 'string')]
	public ?string $alt;

	#[ORM\Column(type: 'json')]
	public mixed $origins;

	#[ORM\Column(type: 'string')]
	public string $state = 'PENDING';

	#[ORM\Column(type: 'string')]
	public ?string $drivePath;

	#[ORM\Column(type: 'string')]
	public ?string $reason;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}