<?php

declare(strict_types=1);

/**
 * Browser module: download jobs (pages, sites and files into the own drive of the agent space). Technical settings
 * only: there is no limit on pages, files or days; one file is capped at `maxDownloadBytes` (below). What the drive
 * limits (its quota, its largest file) stands as the reason at the file; the job goes on.
 *
 * A config file replaces the module's default file as a whole: keep every key.
 *
 * How long a tool call works on its job itself is the detach window of ddd-agents' background jobs
 * (`AI.backgroundJobs.detachWindowSeconds`, 30 s); a run section of a job in the worker ends after
 * `AI.backgroundJobs.maxRunSeconds` (its background job TIMED_OUT, the job STOPPED and resumable).
 */
return [
    // the folder of the drive the files of sites go under: `<rootFolder>/<domain>` (pages, assets, logo, files; also the
    // design tools' files). A string: a relative path of at most 2 segments, letters, digits, `.`, `-`, `_`, no `..`, no
    // leading slash, no segment ending in a dot; a leading dot is allowed (`.agent/web`: a hidden system folder of the
    // drive; the host's file sink must accept such a folder). An invalid value fails every store with the setting's name.
    'rootFolder' => 'web',
    // seconds one worker run works before it queues the job again (no worker is bound for long)
    'workerSliceSeconds' => 240,
    // store rate a tool call assumes for the drive (bytes per second, conservative): inside the detach window a fetched
    // file is only stored when it fits the rest of it; a larger one goes to the worker (the tool call never runs into
    // its own time limit)
    'inlineStoreBytesPerSecond' => 2000000,
    // seconds without progress after which a running job is STALLED (resumable with `resume`); read by the check of its
    // background job (ddd-agents), whose end notification then wakes the conversation
    'stallTimeoutSeconds' => 1800,
    // file ids one `files` call asks for (the renderer answers at most 8 MB per packet and names the rest)
    'packetFileIds' => 200,
    // seconds one stream may wait without a byte before it stops (it continues at its offset)
    'fileTimeoutSeconds' => 60,
    // seconds a worker waits before it tries again when the renderer has no free session (BUSY)
    'busyRetrySeconds' => 30,
    // characters of one tool answer
    'maxAnswerCharacters' => 6000,
    // whether a browser session stores the downloads a click starts (a PDF behind a button); sent when a session opens.
    // Off: the click's answer names the refused download (CLICK_DOWNLOADS_OFF). The renderer checks the final address
    // like every request; the file is stored, never opened (renderer feature `clickDownloads`)
    'acceptClickDownloads' => false,
    // bytes one downloaded file may have: a click download (sent when a session opens) and every file a download job
    // streams (`maxBytes` of `POST /browser/fetch`). The renderer caps both at its own limits (RENDER_DOWNLOAD_MAX_BYTES,
    // RENDER_FETCH_MAX_BYTES, 50 MiB each): a larger value needs those raised too. A file over it is TOO_LARGE
    'maxDownloadBytes' => 52428800,
];
