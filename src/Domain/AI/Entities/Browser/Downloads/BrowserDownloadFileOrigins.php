<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\ValueObject;

/** Where a page uses a downloaded file and the further URLs the same bytes came from */
class BrowserDownloadFileOrigins extends ValueObject
{
    /** @var string[] `img`, `picture`, `background`, `og:image`, `link`, … */
    public array $usedAs = [];

    /** @var string[] Every further URL of the same bytes */
    public array $otherSourceUrls = [];

    /** @var string|null The stored file's reference in the drive (`drive/812`), when the sink named one */
    public ?string $driveReference = null;

    /** @var bool Whether the stored file is recorded in the conversation's file list (ddd-agents, once per file) */
    public bool $isRecordedInConversation = false;
}
