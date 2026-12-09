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

    /** @var int|null The cap of the whole file in force (the renderer's `X-Fetch-Max-Bytes` or `maxBytes`, else the one asked for) */
    public ?int $maxBytes = null;

    /** @var BrowserFetchFailureCause|null Why a `FETCH_FAILED`, `TIMEOUT` or `TLS_INVALID` failed (phase, code, family, address) */
    public ?BrowserFetchFailureCause $cause = null;

    public const string REASON_TRANSPORT_FAILED = 'TRANSPORT_FAILED';

    /** @var string The file is larger than the cap (announced before its body, or cut at the cap while it streamed) */
    public const string REASON_TOO_LARGE = 'TOO_LARGE';

    /** @var string The sentence of a file over the cap: the one a click download over its cap answers */
    public const string TOO_LARGE_MESSAGE = 'the file is larger than the cap per download';

    public function isOk(): bool
    {
        return $this->reason === BrowserRendererContract::REASON_OK;
    }

    /**
     * Why the file was not fetched, as the job's file row and the answers state it: `TOO_LARGE (the file is larger than
     * the cap per download)` as for a click download over its cap, `FETCH_FAILED: connect ENETUNREACH IPv6
     * [2001:db8::1]` with the cause, `HTTP_ERROR: the server answered HTTP 404`, or the interruption.
     */
    public function describeFailure(): string
    {
        $reason = (string)$this->reason;
        if ($reason === static::REASON_TOO_LARGE) {
            return $reason . ' (' . static::TOO_LARGE_MESSAGE . ')';
        }
        if ($this->statusCode !== null) {
            return $reason . ': the server answered HTTP ' . $this->statusCode;
        }
        if ($this->cause !== null) {
            return $reason . ': ' . $this->cause->describe();
        }
        if ($this->interruption !== null) {
            return $reason . ': ' . $this->interruption;
        }
        return $reason;
    }
}
