<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The bytes of one held capture file, as the `files` action answers them
 */
class BrowserCapturePacketFile extends ValueObject
{
    public ?string $fileId = null;

    public ?int $size = null;

    /** @var string|null The bytes, base64 */
    public ?string $content = null;

    public function decodeBytes(): ?string
    {
        $bytes = base64_decode((string)$this->content, true);
        return $bytes === false ? null : $bytes;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->fileId);
    }
}
