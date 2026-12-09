<?php

declare(strict_types=1);

namespace DDD\Domain\AI\MessageHandlers\Browser;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;

/**
 * One worker run of a download job: a time slice of `AI.Browser.downloads.workerSliceSeconds`, then the job queues
 * itself again until it is done. The host routes it to the transport `agent_browser_downloads` and gives that
 * transport a consumer.
 */
class BrowserDownloadMessage extends AppMessage
{
    public static string $messageHandler = BrowserDownloadHandler::class;

    public ?int $browserDownloadId = null;

    /** @var int The worker runs before this one that failed in a row (0 after a run that worked) */
    public int $failedSliceCount = 0;

    /**
     * @var int|null The moment (Unix seconds) the detach window of the tool call that queued this run ends: until then
     *      (and {@see \DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS}
     *      after it) the call waits for the job itself and starts its background job only when the window ends, so the
     *      run starts none of its own. Null for every other run.
     */
    public ?int $toolCallWindowEndsAt = null;

    public function __construct(?int $browserDownloadId = null, int $failedSliceCount = 0, ?int $toolCallWindowEndsAt = null)
    {
        parent::__construct();
        $this->browserDownloadId = $browserDownloadId;
        $this->failedSliceCount = $failedSliceCount;
        $this->toolCallWindowEndsAt = $toolCallWindowEndsAt;
    }
}
