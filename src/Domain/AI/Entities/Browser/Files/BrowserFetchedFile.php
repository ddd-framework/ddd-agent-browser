<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Files;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;

/**
 * The outcome of one stream of `POST /browser/fetch` into a local file: the bytes are appended to the file from the
 * asked offset; `isComplete` says whether the file is whole. A transfer that stopped (time slice, idle cut, lost
 * connection) continues at `offset + bytesWritten`.
 */
class BrowserFetchedFile extends ValueObject
{
    /** @var string|null `OK`, or the renderer's reason (`BLOCKED`, `UNRESOLVABLE`, `HTTP_ERROR`, …), `TRANSPORT_FAILED` */
    public ?string $reason = null;

    public ?string $url = null;

    public ?string $finalUrl = null;

    /** @var int|null The HTTP status the source server answered */
    public ?int $statusCode = null;

    /** @var string|null The type the source server claimed (a hint; the type that counts is read from the bytes) */
    public ?string $claimedContentType = null;

    /** @var int|null The size of the whole file when the source named it */
    public ?int $totalSize = null;

    /** @var int The offset the stream started at */
    public int $offset = 0;

    /** @var int Bytes this stream appended to the file */
    public int $bytesWritten = 0;

    /** @var bool Whether the file is whole after this stream */
    public bool $isComplete = false;

    /** @var string|null Why the transfer stopped early (a time limit, a lost connection) */
    public ?string $interruption = null;

    public const string REASON_TRANSPORT_FAILED = 'TRANSPORT_FAILED';

    public function isOk(): bool
    {
        return $this->reason === BrowserRendererContract::REASON_OK;
    }
}
