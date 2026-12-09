<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Files;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Why the renderer's guarded fetch of a file failed (`cause` of a `FETCH_FAILED`, `TIMEOUT` or `TLS_INVALID`
 * outcome of `POST /browser/fetch`): the phase it reached, the error code, and the address it tried last with its family. Read
 * only through {@see fromRendererData()}, which keeps only values of the expected shape (a phase name, an upper-case
 * code, an IP address), so the description carries no text of the site.
 */
class BrowserFetchFailureCause extends ValueObject
{
    public const string PHASE_DNS = 'dns';
    public const string PHASE_CONNECT = 'connect';
    public const string PHASE_TLS = 'tls';
    public const string PHASE_HTTP = 'http';

    /** @var string[] The phases a fetch passes */
    public const array PHASES = [self::PHASE_DNS, self::PHASE_CONNECT, self::PHASE_TLS, self::PHASE_HTTP];

    public const string FAMILY_IPV4 = 'IPv4';
    public const string FAMILY_IPV6 = 'IPv6';

    /** @var string|null `dns`, `connect`, `tls` or `http` */
    public ?string $phase = null;

    /** @var string|null The system's error code (`ENETUNREACH`, `ECONNRESET`, `ETIMEDOUT`, …) */
    public ?string $code = null;

    /** @var string|null `IPv4` or `IPv6` */
    public ?string $family = null;

    /** @var string|null The address tried last */
    public ?string $address = null;

    /** @var int|null How many addresses were tried, when more than one */
    public ?int $triedAddressCount = null;

    /**
     * @param mixed $causeData the `cause` object of the renderer's answer
     * @return static|null null when it holds no phase or no code of the expected shape
     */
    public static function fromRendererData(mixed $causeData): ?static
    {
        if (!is_object($causeData)) {
            return null;
        }
        $phase = is_string($causeData->phase ?? null) && in_array($causeData->phase, static::PHASES, true) ? $causeData->phase : null;
        $code = is_string($causeData->code ?? null) && preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $causeData->code) === 1 ? $causeData->code : null;
        if ($phase === null || $code === null) {
            return null;
        }
        $browserFetchFailureCause = new static();
        $browserFetchFailureCause->phase = $phase;
        $browserFetchFailureCause->code = $code;
        $browserFetchFailureCause->family = in_array($causeData->family ?? null, [static::FAMILY_IPV4, static::FAMILY_IPV6], true) ? $causeData->family : null;
        $browserFetchFailureCause->address = is_string($causeData->address ?? null) && filter_var($causeData->address, FILTER_VALIDATE_IP) !== false ? $causeData->address : null;
        $browserFetchFailureCause->triedAddressCount = is_int($causeData->tried ?? null) && $causeData->tried > 1 && $causeData->tried <= 64 ? $causeData->tried : null;
        return $browserFetchFailureCause;
    }

    /** One short line: `connect ENETUNREACH IPv6 [2001:db8::1]`, `http ECONNRESET IPv4 [192.0.2.10] (2 addresses tried)` */
    public function describe(): string
    {
        $parts = [(string)$this->phase, (string)$this->code];
        if ($this->family !== null) {
            $parts[] = $this->family;
        }
        if ($this->address !== null) {
            $parts[] = '[' . $this->address . ']';
        }
        if ($this->triedAddressCount !== null) {
            $parts[] = '(' . $this->triedAddressCount . ' addresses tried)';
        }
        return implode(' ', $parts);
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
