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
#[ORM\Table(name: 'BrowserDownloads')]
class DBBrowserDownloadModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'BrowserDownload';

	public const string TABLE_NAME = 'BrowserDownloads';

	public const string ENTITY_CLASS = 'DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload';

	#[ORM\Column(type: 'string')]
	public string $kind = 'PAGE';

	#[ORM\Column(type: 'string')]
	public string $state = 'RUNNING';

	#[ORM\Column(type: 'integer')]
	public ?int $conversationId;

	#[ORM\Column(type: 'integer')]
	public ?int $agentSpaceId;

	#[ORM\Column(type: 'integer')]
	public ?int $accountId;

	#[ORM\Column(type: 'string')]
	public ?string $workspaceKey;

	#[ORM\Column(type: 'string')]
	public ?string $toolName;

	#[ORM\Column(type: 'string')]
	public ?string $startUrl;

	#[ORM\Column(type: 'string')]
	public ?string $via = 'url';

	#[ORM\Column(type: 'string')]
	public ?string $folderPath;

	#[ORM\Column(type: 'json')]
	public mixed $parameters;

	#[ORM\Column(type: 'string')]
	public ?string $sessionKey;

	#[ORM\Column(type: 'integer')]
	public ?int $pageCount = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $pagesDone = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $fileCount = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $filesDone = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $failedCount = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $bytesStored = 0;

	#[ORM\Column(type: 'string')]
	public ?string $reason;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $lastProgressAt;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $finishedAt;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $reportedAt;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}