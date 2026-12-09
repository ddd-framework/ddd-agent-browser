<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The answer of the `capture` analysis: the page facts and its files without bytes, the files the renderer left out,
 * and the capture id the `files` action takes
 */
class BrowserCapture extends ValueObject
{
    public ?string $captureId = null;

    public ?BrowserCapturePage $page = null;

    public ?BrowserCaptureFiles $files = null;

    public ?BrowserCaptureSkippedFiles $skippedFiles = null;

    /** @var int|null Bytes the renderer holds for this capture */
    public ?int $heldBytes = null;

    /** @var int|null `pageSnapshot`: the bytes the snapshot could store (what did not fit is skipped `cap`) */
    public ?int $capBytes = null;
}
