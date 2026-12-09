<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Agents\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Conversations\BackgroundJobs\AgentBackgroundJob;
use DDD\Domain\Base\Entities\ValueObject;

/**
 * The run of a page or site job for its tool call: the job as stored after the run, and the background job it went on
 * as (null: it ended in the call's window, or it was not moved to the background and is STOPPED with its reason).
 */
class BrowserDownloadCallRun extends ValueObject
{
    /** @var BrowserDownload The job as stored after the run */
    public BrowserDownload $browserDownload;

    /** @var AgentBackgroundJob|null The background job the download went on as */
    public ?AgentBackgroundJob $agentBackgroundJob = null;

    public static function of(BrowserDownload $browserDownload, ?AgentBackgroundJob $agentBackgroundJob): static
    {
        $browserDownloadCallRun = new static();
        $browserDownloadCallRun->browserDownload = $browserDownload;
        $browserDownloadCallRun->agentBackgroundJob = $agentBackgroundJob;
        return $browserDownloadCallRun;
    }
}
