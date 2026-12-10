<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchedFile;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Tests\Browser\Fakes\ScriptedSessionBrowserRendererService;

/**
 * A renderer with scripted session answers and scripted fetches: per URL a list of fetch outcomes in call order
 * (bytes written from the asked offset, whole or cut). Every address counts as public.
 */
class ScriptedDownloadRendererService extends ScriptedSessionBrowserRendererService
{
    /** @var array<string, ScriptedFetch[]> Fetch outcomes by URL, in call order */
    public array $scriptedFetches = [];

    /** @var string[] Every fetch as `url@offset` */
    public array $receivedFetches = [];

    /** @var string[] The Referer page each fetch was asked with (`url@offset` => page; none: no entry) */
    public array $receivedReferers = [];

    /** @var string[] The features its `/healthz` names */
    public array $features = [BrowserRendererContract::FEATURE_ASSET_LIST, BrowserRendererContract::FEATURE_PICTURE_CONTEXT];

    public function getSessionFeatures(): array
    {
        return $this->features;
    }

    /** The work service whose slice a cut stream uses up */
    public ?WiredBrowserDownloadWorkService $wiredBrowserDownloadWorkService = null;

    public function addFetch(string $url, ScriptedFetch $scriptedFetch): void
    {
        $this->scriptedFetches[$url][] = $scriptedFetch;
    }

    public function fetchToFile(string $url, int $offset, string $targetPath, int $maxSeconds, int $idleSeconds, ?string $referer = null, ?int $maxBytes = null): BrowserFetchedFile
    {
        $this->receivedFetches[] = $url . '@' . $offset;
        if ($referer !== null) {
            $this->receivedReferers[$url . '@' . $offset] = $referer;
        }
        $scriptedFetch = array_shift($this->scriptedFetches[$url]) ?? ScriptedFetch::failed(null, 404);
        $browserFetchedFile = new BrowserFetchedFile();
        $browserFetchedFile->url = $url;
        $browserFetchedFile->finalUrl = $scriptedFetch->finalUrl ?? $url;
        $browserFetchedFile->offset = $offset;
        $browserFetchedFile->claimedContentType = $scriptedFetch->contentType;
        $browserFetchedFile->totalSize = $scriptedFetch->totalSize;
        if ($scriptedFetch->reason !== BrowserRendererContract::REASON_OK) {
            $browserFetchedFile->reason = $scriptedFetch->reason;
            $browserFetchedFile->statusCode = $scriptedFetch->statusCode;
            $browserFetchedFile->interruption = $scriptedFetch->interruption;
            if ($scriptedFetch->bytes !== '') {
                file_put_contents($targetPath, $scriptedFetch->bytes, $offset > 0 ? FILE_APPEND : 0);
                $browserFetchedFile->bytesWritten = strlen($scriptedFetch->bytes);
            }
            return $browserFetchedFile;
        }
        file_put_contents($targetPath, $scriptedFetch->bytes, $offset > 0 ? FILE_APPEND : 0);
        $browserFetchedFile->reason = BrowserRendererContract::REASON_OK;
        $browserFetchedFile->statusCode = $offset > 0 ? 206 : 200;
        $browserFetchedFile->bytesWritten = strlen($scriptedFetch->bytes);
        $browserFetchedFile->isComplete = $scriptedFetch->isComplete;
        if (!$scriptedFetch->isComplete) {
            $this->wiredBrowserDownloadWorkService?->useUpSlice();
        }
        return $browserFetchedFile;
    }

    public function isPublicHttpUrl(string $url): bool
    {
        return (bool)preg_match('~^https?://~i', $url);
    }
}
