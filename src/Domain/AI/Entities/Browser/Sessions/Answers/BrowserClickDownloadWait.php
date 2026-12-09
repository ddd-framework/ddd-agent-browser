<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * How a click with `expectDownload` waited for its download (`downloadWait` of `act`): a download started (`download`),
 * a navigation of the click answered a file the renderer took as the download (`fileResponse`: a PDF the browser
 * showed), or nothing arrived within the wait (`none`): then whether the page shows a waiting page and the address of
 * the file it names, when one is known (page text).
 */
class BrowserClickDownloadWait extends ValueObject
{
    public const string STATE_DOWNLOAD = 'download';
    public const string STATE_FILE_RESPONSE = 'fileResponse';
    public const string STATE_NONE = 'none';

    /** @var string|null `download`, `fileResponse` or `none` */
    public ?string $state = null;

    /** @var int|null How long the renderer waited after the click settled */
    public ?int $waitedMs = null;

    /** @var bool|null `none`: whether the click navigated or loaded a frame (a waiting page) */
    public ?bool $waitingPage = null;

    /** @var string|null `none`: the address of a file the click's navigations or the new frames name; null when unknown */
    public ?string $fileUrl = null;

    /** Whether nothing arrived within the wait */
    public function startedNoDownload(): bool
    {
        return $this->state === static::STATE_NONE;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
