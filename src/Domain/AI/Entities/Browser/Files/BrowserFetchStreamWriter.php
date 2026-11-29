<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Files;

use DDD\Domain\AI\Services\Browser\BrowserRendererService;

/**
 * The curl callbacks of one stream of `POST /browser/fetch`: collects the response headers and writes the body to the
 * local file when the renderer answers a stream (`X-Fetch-Reason: OK`), otherwise keeps the JSON outcome (≤ 64 KB).
 * {@see BrowserRendererService::fetchToFile()} creates one per stream.
 */
class BrowserFetchStreamWriter
{
    /** @var int Bytes of a JSON outcome kept */
    public const int MAX_JSON_BYTES = 65536;

    /** @var array<string, string> Response headers, names in lower case */
    public array $headers = [];

    public string $jsonBody = '';

    public int $bytesWritten = 0;

    /** @param resource $fileHandle */
    public function __construct(protected mixed $fileHandle)
    {
    }

    public function collectHeader(mixed $curlHandle, string $headerLine): int
    {
        $separatorPosition = strpos($headerLine, ':');
        if ($separatorPosition !== false) {
            $this->headers[strtolower(trim(substr($headerLine, 0, $separatorPosition)))] = trim(substr($headerLine, $separatorPosition + 1));
        }
        return strlen($headerLine);
    }

    public function writeChunk(mixed $curlHandle, string $chunk): int
    {
        if (($this->headers['x-fetch-reason'] ?? null) === 'OK') {
            $written = fwrite($this->fileHandle, $chunk);
            if ($written === false) {
                return 0;
            }
            $this->bytesWritten += $written;
            return $written;
        }
        if (strlen($this->jsonBody) < static::MAX_JSON_BYTES) {
            $this->jsonBody .= substr($chunk, 0, static::MAX_JSON_BYTES - strlen($this->jsonBody));
        }
        return strlen($chunk);
    }
}
