<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\ValueObject;

/** What one time slice of a download job did and whether the next run must wait (the renderer had no free session) */
class BrowserDownloadSliceResult extends ValueObject
{
    public int $pagesHandled = 0;

    public int $filesHandled = 0;

    /** @var int Seconds the next run waits; 0 = at once */
    public int $waitSeconds = 0;

    /** @var bool Whether the job has an outcome for every page and file now */
    public bool $isFinished = false;

    /** @var bool The slice runs inside a tool call (inline budget), not in the worker */
    public bool $isInlineRun = false;

    /** @var bool The inline slice left a file to the worker because storing it would outlast the inline budget */
    public bool $isHandedToWorker = false;
}
