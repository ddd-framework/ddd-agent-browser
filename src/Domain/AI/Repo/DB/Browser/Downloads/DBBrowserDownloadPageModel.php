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
#[ORM\Table(name: 'BrowserDownloadPages')]
class DBBrowserDownloadPageModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'BrowserDownloadPage';

	public const string TABLE_NAME = 'BrowserDownloadPages';

	public const string ENTITY_CLASS = 'DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage';

	#[ORM\Column(type: 'integer')]
	public int $browserDownloadId;

	#[ORM\Column(type: 'integer')]
	public ?int $accountId;

	#[ORM\Column(type: 'string')]
	public string $url;

	#[ORM\Column(type: 'string')]
	public string $urlHash;

	#[ORM\Column(type: 'string')]
	public ?string $finalUrl;

	#[ORM\Column(type: 'integer')]
	public ?int $depth = 0;

	#[ORM\Column(type: 'string')]
	public string $state = 'PENDING';

	#[ORM\Column(type: 'integer')]
	public ?int $statusCode;

	#[ORM\Column(type: 'string')]
	public ?string $title;

	#[ORM\Column(type: 'string')]
	public ?string $folderPath;

	#[ORM\Column(type: 'string')]
	public ?string $textHash;

	#[ORM\Column(type: 'string')]
	public ?string $captureId;

	#[ORM\Column(type: 'json')]
	public mixed $capture;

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