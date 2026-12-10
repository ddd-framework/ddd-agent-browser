# Web downloads (pages, sites, files into the own drive)

Short names are relative to `DDD\Domain\AI\{Entities,Services,Repo}\Browser\…` as in SKILL.md.

## Contents

- [Tools and skill](#tools-and-skill)
- [Job model](#job-model)
- [Background jobs of ddd-agents](#background-jobs-of-ddd-agents)
- [The conversation view (outcomes, phases, file list)](#the-conversation-view-outcomes-phases-file-list)
- [Referer of a saved file](#referer-of-a-saved-file)
- [Size cap and fetch failures](#size-cap-and-fetch-failures)
- [Where the files land](#where-the-files-land)
- [The file sink contract](#the-file-sink-contract)
- [Worker, transport and retries](#worker-transport-and-retries)
- [Configuration](#configuration)
- [Admin routes and screens](#admin-routes-and-screens)
- [Host checklist](#host-checklist)
- [Traps](#traps)
- [Troubleshooting](#troubleshooting)

## Tools and skill

| Tool | What it does |
|---|---|
| `saveWebPage` | one page or several (`url` / `urls`), or without an address the page open in the browser session as it is now (after clicks); `parts` (`AgentWebDownloadsMCPPackage::PARTS`: text, html, images, screenshots, logo, stylesheets, fonts, media, all), `images` content / all, `device` desktop / mobile |
| `saveWebSite` | a whole site as a job: from the start page every page of the same host (www. is the same host) reached by links, breadth first, each address once; a page whose text equals a saved one is not followed. `maxPages` (≥ 1), `maxDepth` (≥ 0), `pathPrefix` (normalised to a leading `/`), `folder` (a folder of the own drive the operator named; replaces `<web root>/<domain>`) |
| `saveWebFile` | files by address (`url` / `urls`) or a link's `ref` of the session's newest snapshot (`BrowserAgentSessionsService::findLinkUrlOfRef()`; runs like following the link, no operator question), each file up to the download cap ([Size cap and fetch failures](#size-cap-and-fetch-failures)): streamed, continued at its offset after an interruption; type read from the bytes, nothing is run; an address the browser session's page showed or linked is fetched with that page as Referer ([Referer of a saved file](#referer-of-a-saved-file)) |
| `browserSavePageSnapshot` | the session's page as one folder (`<web root>/<domain>/snapshots/<slug>-<YYYYmmdd-HHMMSS>` or below `folder`): the renderer's `index.html`, screenshot, `css/`, `img/`, … and its `manifest.json`; `maxMegabytes` asks for less than the store; what did not fit is listed (`cap`, `notBuffered`). Job kind `SNAPSHOT`. Package `agent.web.downloads.snapshot`, feature `pageSnapshot` |
| `browserListAssets` | the session page's assets with ids (`a3`), kind, region, pixel size, short type, alt, address; `kinds`, `match` (regex or text over path, file name, alt, region), `regions`, `urls` (relative / full / none), `cursor`, `limit` (≤ 200; default 50, filtered 20): [web-tooling.md](web-tooling.md). READ. Package `agent.web.downloads.assets`, feature `assetList` |
| `browserListPictures` | the session page's pictures, one line per place (`a5`, `a5#2`) with heading, caption, text, price, legend, `via` and `?` (a hover or file name shows the alt beside it, `alt confirms` when the alt names the same person); `kinds` image / background / svg, `match`, `regions`, `ref`, `minSize` (48), `details`, `picture` none / sheet / crop / page with `ids`, `urls` (name / relative / full / none), `cursor`, `limit` (30, ≤ 60): [web-tooling.md](web-tooling.md) › Pictures with their text. READ. Package `agent.web.downloads.pictures`, feature `pictureContext` |
| `browserSaveAssets` | `ids` (≤ 20; asset ids or places `a5#2` of `browserListPictures`) or one `ref`, `names` (parallel to `ids`: the record's name, a repeat gets `-2`), `form` source / svg / png, `folder` (default `<web root>/<domain>/assets`). Job kind `ASSETS`; refusals (`NOT_BUFFERED`, `NO_SVG`, `MOVED` = the page swapped the listed picture and its file could not be fetched, …) as failed rows with the reason |
| `browserFindLogo` | without `candidate`: the top 5 with confidence and the decision; stores only `logo-candidates.png` and shows it as an `ImageGallery` (one tile, `selection: none`, name `logo`) when the sink named a reference; never a saved logo. `candidate` 1–5 saves that candidate's files into `<web root>/<domain>`. `saveIfClear: true` (bulk tasks, 0.10.9): a clear best candidate (`BrowserLogoCandidates::findDirectSaveCandidate()`) is saved by the same call, no contact sheet stored or shown, guidance `AgentWebLogoMCPPackage::DIRECT_SAVE_GUIDANCE` (no `viewImages` needed); otherwise the list as without it. A choice made after the session ended (idle time) is saved with `saveWebFile` and the candidate's address from the list, without a new navigation and ranking (`AgentWebLogoMCPPackage::LATER_CHOICE_GUIDANCE`, part of the list's guidance); a candidate without an address needs the page again. Package `agent.web.downloads.logo`, feature `logoCandidates` |
| `browserClick` `download: true` | a stored click download goes into `<web root>/<domain>/files` (or `folder`) as an `ASSETS` job; a refused one is named with the renderer's reason (`CLICK_DOWNLOADS_OFF` adds the platform note to use `saveWebFile`); the renderer waits for a download a waiting page starts later and saves a PDF the click opened in the viewer (`BrowserSessionRequest::$expectDownload`); nothing within the wait: "No download started yet …" with the file's address when the page names one, for `saveWebFile` |
| `getWebDownload` | the state of a job of this conversation (`download`: `dl-…`; left out: the newest job, `BrowserDownloadsService::findNewestJobOfConversation()`); `action` `stop` (what is stored stays; its background job CANCELLED, no notification) or `resume` (a stopped or stalled job; a new background job, unless nothing is left: then it ends DONE at once, `BrowserDownloadsService::finishJobWithoutOpenWork()`; the answer reads the stored row after the start; refused for a job saved from the browser session whose session has ended or shows another page: `BrowserDownloadsService::findResumeRefusal()`, `SESSION_ENDED_RESUME_REFUSAL`, save the page again) |

- Package `Presentation\Mcp\Client\Browser\AgentWebDownloadsMCPPackage`, package id `agent.web.downloads`, right
  `BrowserAccountRights::USE_BROWSER`. `isAvailable()` needs the browser package available, a file sink
  (`BrowserFileSinksService::hasFileSink()`) and the renderer feature `pageCapture`
  (`BrowserRendererService::hasSessionFeature(BrowserRendererContract::FEATURE_PAGE_CAPTURE)`): a host without a sink or
  with an older renderer is not offered the tools.
- Skill `config/app/AI/Skills/Agent/Web/Downloads.md` (`Agent.Web.Downloads`, `BrowserAISkill::AGENT_WEB_DOWNLOADS`),
  a sub-skill of `Agent.Web.Search` and `Agent.Web.Browser`. The host binds it by class and lists it in its web search
  skill's `subSkillNames`.
- Origin rule: only public http(s) addresses (PHP before the job and the renderer on every hop: `BLOCKED`); an address
  the model wrote without an origin asks the operator first. The consents of one call are reserved as
  `OwnerConsentReservations` (ddd-agents) and marked used once the job exists.
- No robots or policy gate and no limit on pages, files or days. One file is capped at
  `AI.Browser.downloads.maxDownloadBytes` (the cap of a click download; [Size cap and fetch failures](#size-cap-and-fetch-failures));
  what the drive limits (quota, its largest file, its scan) stands as the reason at the file; the job goes on.

## Job model

| Entity (table) | Holds |
|---|---|
| `Entities\Downloads\BrowserDownload` (`BrowserDownloads`) | one job: `kind` PAGE / SITE / FILES, `state` RUNNING / DONE / STOPPED / STALLED / FAILED, conversation, agent space, account, workspace key, start URL, `via` url / session, `folderPath`, `parameters` (`BrowserDownloadParameters`), counters (`pageCount`, `pagesDone`, `fileCount`, `filesDone`, `failedCount`, `bytesStored`), `reason`, `lastProgressAt`, `finishedAt` (the former `reportedAt` is no longer mapped: the host's schema diff drops the column, only after the release is rolled out) |
| `BrowserDownloadPage` (`BrowserDownloadPages`) | one page: PENDING → CAPTURED → DONE, FAILED, REPEATED (text equal to a saved page) |
| `BrowserDownloadFile` (`BrowserDownloadFiles`) | one file: PENDING, TRANSFERRING, then the sink's state `stored`, `duplicate`, `scanPending`, `locked`, `quarantined`, `failed` |

- Services: `Services\Downloads\BrowserDownloadsService` (`createJob()`, `runJob()`, `runWorkerSlice()`, `queueJob()`,
  `handleFailedSlice()`, `abortJob()`, `stopJob()`, `resumeJob()`, `finishJob()`, `changeJobState()`,
  `markJobStalledIfWithoutProgress()`, `stopJobByAdministrator()`, `resumeJobByAdministrator()`, `endBackgroundJob()`,
  `ensureBackgroundJob()`, `purgeJobsEndedBefore()`), `BrowserDownloadWorkService` (capture, fetch, store),
  `BrowserDownloadPagesService`, `BrowserDownloadFilesService`, `BrowserDownloadsAdminService`; answers
  `Services\Agents\BrowserDownloadAnswersService` (a finished job's answer starts with `buildFinishedLine()`:
  `Download dl-<n>: done.`; held-file jobs answer `buildHeldFilesAnswer()`; file lines carry the drive reference and,
  for a picture, `W×H px`, and a stored picture whose type (from its bytes) differs from its address's extension
  `saved as WebP (.webp; the address says .jpg)`, or `saved as WebP, named .jpg (the address says .jpg)` when the
  stored name keeps the address's extension (`saveWebFile` names a file after its final address; `browserSaveAssets`
  after its bytes) (`BrowserDownloadAnswersService::buildStoredFormatText()` with
  `BrowserDownloadAnswersService::PICTURE_TYPES_BY_EXTENSION` and `BrowserDownloadAnswersService::PICTURE_TYPE_NAMES`;
  the file keeps the delivered format); guidance `LOGO_UNSURE_GUIDANCE` when the renderer skipped the logo `UNSURE`,
  `LOOK_BEFORE_NAMING_GUIDANCE`), jobs of held files `BrowserDownloadsService::createJobOfHeldFiles()` (kinds
  `SNAPSHOT`, `ASSETS`: one CAPTURED page with the capture id, rows from the renderer's answer), the end report `BrowserDownloadReportsService::buildReportText()`
  (the outcome text of the background job); the bridge to ddd-agents
  `Services\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService` and the provider
  `BrowserDownloadBackgroundJobProviderService` ([Background jobs of ddd-agents](#background-jobs-of-ddd-agents)).
- A tool call runs its job for the detach window (`AI.backgroundJobs.detachWindowSeconds`, 30 s): done within it, the
  answer carries the result; otherwise the job becomes a background job of the conversation, the answer names it by
  the download's id only ("Still running in the background as download dl-N", never the job's number `#N`, which a
  model then quotes to the operator) and the worker goes on; the model is told not to poll. A page or site job by
  address that ddd-agents would admit (`BrowserDownloadBackgroundJobsService::mayRunJobOfCallInWorker()`) runs in the
  worker from the start: the call queues the first run with `BrowserDownloadMessage::$toolCallWindowEndsAt` and reads
  the row every 500 ms (`BrowserDownloadsService::runJobInWorkerWithinWindow()`), so a page capture (up to 190 s) never
  holds it beyond the window (`BrowserDownloadsService::WINDOW_POLL_MILLISECONDS`). Still running at the window's end,
  the call starts the background job (`BrowserDownloadBackgroundJobsService::detachDownloadRunningInWorker()`); a job
  the worker ended between the last read and that start is ended at once and stamped as the call's result
  (`BrowserDownloadBackgroundJobsService::endBackgroundJobAnsweredByTheCall()`). A worker run belongs to the waiting
  call while `BrowserDownloadsService::isWithinToolCallWindow()` holds. A first run that cannot be queued stops the
  job (`BrowserDownloadsService::NOT_QUEUED_REASON`, resumable). A file job, the session save tools (held files), a
  save of the browser session's page (the turn must not move the session while it is captured) and a refused call
  (sub-agent, synchronous drive, evaluation) work on the job in the call, as before. The run of a call is the
  protected `AgentWebSavesMCPPackage::runJobOfCall()` (a subclass's hook): it answers `BrowserDownloadCallRun`
  (`BrowserDownloadCallRun::$browserDownload` as stored after the run, `BrowserDownloadCallRun::$agentBackgroundJob`
  or null). A subclass overriding `BrowserDownloadsService::runJob()`, `queueJob()` or `runWorkerSlice()` takes the
  optional last parameter `?int $toolCallWindowEndsAt = null`.
- The state of a job (`state`, `reason`, `finishedAt`) changes only by conditional UPDATEs (`changeJobState()`: `WHERE
  id AND state IN (…)`); `saveJob()` of a stored row writes every other column (`BrowserDownloadsService::WORK_COLUMNS`)
  and the reason only while the row is RUNNING. A slice that still holds RUNNING in memory never writes over a stop, a
  stall mark or an end: its `finishJob()` loses and answers the stored row.
- A 404, a 500 or a quarantined file is a failed page or file with its reason; the job keeps going.
- Duplicates: before a fetch the sink is asked for files with the same SHA-256 below the target folder
  (`findStoredFiles()`); a hit is recorded as `duplicate` without fetching again.
- `scanPending` / `locked`: the answer says that the malware scan still runs (files stay locked until it is clean), or
  lists files that are stored but too large for the scanner (`BrowserDownloadAnswersService::LOCKED_HEADING`); nobody
  reads them until a scan with a higher limit releases them.
- A worker slice answers a `BrowserDownloadSliceResult` (what the slice did, and whether the next run must wait because
  the renderer had no free session). `BrowserDownloadFile` keeps `BrowserDownloadFileOrigins`: the pages that use the
  file and the further URLs the same bytes came from.
- The end report reaches the conversation as the end notification of its background job (ddd-agents, signal sources
  `BACKGROUND_JOB_ENDED…`), its text `buildReportText()`. The former signal
  `BrowserConversationSignalSource::BROWSER_DOWNLOAD_ENDED` is no longer written; the enum case stays, so stored rows
  keep their meaning.
- What the renderer's `capture` answers is read into `BrowserCapture` (capture id for the `files` action):
  `BrowserCapturePage` (page facts, all third-party text) with `BrowserCaptureHeading` / `BrowserCaptureHeadings`, `BrowserCaptureLink` / `BrowserCaptureLinks`
  (target without fragment, text, same host or not) and `BrowserCaptureMetaTag` / `BrowserCaptureMetaTags` (Open Graph tags);
  `BrowserCaptureFile` / `BrowserCaptureFiles` (files without bytes; `isHeld` = the renderer holds the bytes, otherwise the stream route
  fetches `sourceUrl`); `BrowserCaptureSkippedFile` / `BrowserCaptureSkippedFiles` (left out with a reason such as `CAPTURE_STORE_FULL`,
  `NOT_BUFFERED`, `FETCH_FAILED`). The `files` action answers `BrowserCapturePacketFiles` (one packet, at most 8 MB) of
  `BrowserCapturePacketFile`.
- Stalled: the check of the background job (ddd-agents, every 30 s at the latest) reads the job; a RUNNING job without
  progress for `stallTimeoutSeconds` is marked STALLED (`resume` continues where it stood) and its background job ends
  FAILED, which wakes the conversation. The daily `app:agent-browser:purge-sessions` marks only RUNNING jobs without a
  worker chain (no slice, no running background job) STALLED (`markStalledJobsWithoutWorker()`, at most 200 per run) and
  deletes the rows of jobs that ended before `AI.Browser.sessions.retentionDays` (their files stay in the drive).

## Background jobs of ddd-agents

Each run section of a job in the worker is one `AgentBackgroundJob` of the conversation that started it: kind
`BrowserDownloadBackgroundJobProviderService::KIND` = `browser.download`, `reference` = the id of the `BrowserDownload`,
label `site download dl-7 of example.com`, deadline = start + `AI.backgroundJobs.maxRunSeconds`, delivery RESUME. A
resume is a new background job of the same download. `BrowserDownload` keeps the data and its own resumable states;
the lifecycle towards the conversation and the one end notification are ddd-agents'
(`ddd-module-agents-autonomy-specialist`, `references/background-jobs.md`).

| Moment | Code | ddd-agents |
|---|---|---|
| a page or site call by address, admitted | `mayRunJobOfCallInWorker()`, then `BrowserDownloadsService::runJobInWorkerWithinWindow()` (first run queued with the window's end) | `decideAdmission(…, 'browser.download', detachesRunningCall: true)`, writes nothing |
| that window ends, the job still runs | `detachDownloadRunningInWorker()` (no second `queueJob()`) | `startJob()`; ended meanwhile: `claimEndOfJob()`, outcome, `stampJobReported(TOOL_RESULT)`: answered in the step, no notification |
| a worker run inside the window (+ `TOOL_CALL_WINDOW_GRACE_SECONDS`, 30 s) | `runWorkerSlice(…, $toolCallWindowEndsAt)` skips `ensureBackgroundJob()` and hands the mark to its next run | – (after the grace a run without a job starts one: a call that died in its window still gets reported) |
| work left after the tool's window | `BrowserDownloadBackgroundJobsService::detachDownloadIntoBackgroundJob()` | `decideAdmission(…, 'browser.download', detachesRunningCall: true)`, `startJob()`, then `queueJob()` |
| refused (a sub-agent, a synchronous drive, no stored conversation, too many jobs) | the download STOPPED, reason `not moved to the background: [<REFUSAL_REASON>] …`; the result states the fact of that reason (`REFUSAL_FACTS`) | no job, no worker run |
| the turn stopped inside the window | the download STOPPED, `AgentRunClaimLostException` goes on | – |
| `getWebDownload resume` | `startBackgroundJobOfResumedDownload()` | `startJob()` |
| the admin's resume, a job from before the move | `startBackgroundJobOfConversation()` | `startJobOfConversation()`; refused: 409, the download STOPPED |
| DONE / FAILED in the worker | `endBackgroundJobOfDownload()` | `endJob()` SUCCEEDED / FAILED, one notification (wakes) |
| stalled | the provider's `readState()` marks STALLED | `ended(FAILED, 'stalled')`, notification (wakes) |
| `maxRunSeconds` passed | the provider's `cancel()`: the download STOPPED | `TIMED_OUT`, notification |
| `getWebDownload stop` | `stopDownloadByAgent()` | `stopJobByAgent()` (`AGENT_STOP`, no notification) |
| the admin's stop | `stopDownloadByAdministrator()` | `stopJobByOwner()` (`OWNER_STOP`, notified without waking) |
| stop, run cancel or deletion of the conversation | the provider's `cancel()` (the stop hook): the download STOPPED with the reason of the stamp | the stamp (`TURN_STOP`, `RUN_CANCEL`, `CONVERSATION_DELETED`), no notification |

Provider (`BrowserDownloadBackgroundJobProviderService`, registered by the tag of `AgentBackgroundJobProviderInterface`):
`isObservedByReading()` true (only for the stall); `readState()` RUNNING → `running('pages 12 of 40, files 88 of
310')`, DONE → SUCCEEDED, STOPPED → CANCELLED, STALLED / FAILED → FAILED, a purged row → LOST; `collectOutcome()` =
`buildReportText()` with `fullResultLocation` = the folder; `cancel()` = `stopJob()` with the reason of the stop
(`buildStopReason()`); `describeLive()` = the counts.

Before a worker slice `runWorkerSlice()` asks `ensureBackgroundJob()`: its background job runs → the slice runs; it
ended (stamped by a stop whose `cancel()` did not reach the download) → the download is STOPPED
(`BACKGROUND_JOB_ENDED_REASON`); there never was one (a job started before the move) → one is started on the
conversation, refused or the conversation deleted → STOPPED. A job without a conversation runs without a background
job. Without ddd-agents nothing of this runs (the agent part of the module is not registered).

Rows from before the move: `BrowserDownloads.reportedAt` is no longer read or written; a RUNNING row gets its
background job at its next slice; ended rows stay as they are; old `BROWSER_DOWNLOAD_ENDED` signal rows stay readable. A
RUNNING row whose worker chain is gone (no slice comes, no running background job) is marked STALLED by the daily purge
once it is past `stallTimeoutSeconds` (`BrowserDownloadsService::markStalledJobsWithoutWorker()`): with an existing
conversation and never a background job it is reported once
(`BrowserDownloadBackgroundJobsService::markStalledDownloadWithoutBackgroundJob()` starts a background job and ends it
FAILED at once; if that start fails the row stays RUNNING for the next pass); without a conversation, with a deleted
one or after a reported background job it turns STALLED without a report. Without ddd-agents the same pass marks
stalls.

## The conversation view (outcomes, phases, file list)

What the ddd-agents conversation view reads of a browser call; the model's text is
unchanged.

- Since 0.11.0 the ddd-agents floor is 0.46.0 (Composer `conflict` `<0.46.0`, before `<0.16.0`): `ToolCallOutcome`,
  `reportOutcome()` / `startPhase()` and the recorder port come from that release.
- **Addresses:** the target URL, issue addresses and the `web.redirected` target are shortened by ddd-agents
  (`ToolCallOutcomeText::shortenAddress()`: host and path, no query, no fragment); the source address of a recorded
  file likewise when ddd-agents writes the row.
- **Outcome** (`BrowserDownloadOutcomesService`, reported through `AgentToolCallProvenance::reportOutcome()`): a
  download tool reports `web.pageSaved` / `web.siteSaved` / `web.filesSaved` / `web.assetsSaved` /
  `web.snapshotSaved` / `web.logoSaved` / `web.clickDownloadSaved` / `web.downloadChecked`
  (`BrowserDownloadsService::buildOutcomeOfDownload()` reads the job's files and pages): target URL, counts `files`
  and `pages`, an issue per failed page or file (`mapReasonCode()`: NOT_FOUND, BLOCKED, TOO_LARGE, TIMEOUT, REFUSED,
  NOT_SAVED), `web.redirected` (`target`) when the first page ended on another address, `web.runsInBackground`
  (`job`) for a detached job, the stored files with their drive node (`drive/812`). `browserListAssets` reports
  `web.assetsListed` (`assets`), `browserListPictures` `web.picturesListed` (`pictures`), `browserExportAssets` `web.assetsExported`, `browserFindLogo` the attempt key
  `logo@<host>` (`web.logoCandidatesListed` for a list, `web.logoSaved` for a chosen candidate, NOT_FOUND without
  candidates), so the view groups the tries.
- **Phases** (`AgentToolCallProvenance::startPhase()`): `capture` (`AgentWebSavesMCPPackage::PHASE_CAPTURE`, budget =
  the detach window, followed by `backgroundJob` = `AgentWebSavesMCPPackage::PHASE_FOLLOWED_BY_BACKGROUND_JOB`) around
  the page or site run of the call (`runJobOfCall()`), `download` (`AgentWebSavesMCPPackage::PHASE_DOWNLOAD`) around the
  file run of `saveWebFile`.
- **File list**: each stored file once (`BrowserDownloadFileOrigins::$isRecordedInConversation`) through ddd-agents'
  tagged `AgentConversationFilesRecorder` (`BrowserDownloadConversationFilesService`): at the end of the call under
  the call (`BrowserDownloadsService::recordFilesOfCall()`, nothing without background jobs); after each worker slice of a detached job under its background job, before the job may end; a worker
  slice inside the call's window leaves its files to the call. `browserExportAssets` records its own files. A status
  check records nothing. Without a recorder (no ddd-clouddrive) nothing is written.

## Referer of a saved file

Sites refuse a file without the Referer of their own page (hotlink protection: HTTP 403). `saveWebFile` sends the
browser session's page as Referer for an address that page showed or linked
(`BrowserAgentSessionsService::findRefererPageUrlOfShownUrl()`): the link of a `ref`, an address on the page's own
host, or one a result of the session's tools (names starting with
`BrowserAgentSessionsService::BROWSER_SESSION_TOOL_NAME_PREFIX`, `browser…`) showed in full
(`BrowserOriginRulesService::isUrlShownInOneOfTexts()`). The job keeps it in its parameters
(`BrowserDownloadParameters::$refererPageUrl`, `BrowserDownloadParameters::$refererSourceUrls`,
`BrowserDownloadParameters::findRefererPageUrlOfSourceUrl()`); every worker slice passes it to
`BrowserRendererService::fetchToFile()` (a page's files keep their page's `finalUrl`). Another site's address that no
session result showed gets none; a job stored before 0.10.3 sends none.

The decision on the form: PHP sends the page's full address without its fragment (`http(s)` only), and the renderer
sends it as Chrome itself would under its default policy `strict-origin-when-cross-origin`: the full address (path and
query, no fragment) to the page's own origin, only the origin (`https://www.example.com/`) to another host, none from
https to http. A hotlink check that lets a real visitor through lets the fetch through, and no more of the session's
address leaves than Chrome would let leave (renderer/README.md › Click downloads › Referer of fetched files). Never
cookies. The renderer's click-navigated file and its own picture fetches follow the same rule, and every redirect hop
gets the Referer computed again for its own address (a redirect to another host: the origin only).

## Size cap and fetch failures

Every file a job streams goes through `BrowserRendererService::fetchToFile()` with `maxBytes` =
`BrowserRendererService::getMaxDownloadBytes()` (`AI.Browser.downloads.maxDownloadBytes`, 50 MiB; the parameter
`$maxBytes` overrides it). The renderer takes the smaller of it and `RENDER_FETCH_MAX_BYTES` and names the cap in force
(`BrowserRendererContract::FETCH_HEADER_MAX_BYTES`, `BrowserFetchedFile::$maxBytes`).

| Case | Outcome |
|---|---|
| size announced over the cap (`Content-Length`, a `Content-Range` total) | the renderer's JSON `TOO_LARGE` before a byte of the body is read |
| no size announced, more bytes than the cap | the renderer delivers the bytes up to the cap and cuts the answer; `fetchToFile()` reads the cut stream at the cap as `TOO_LARGE` |
| no size announced, the stream reaches exactly the cap and ends cleanly | `TOO_LARGE` too: a proxy between PHP and the renderer may close the renderer's cut answer as complete, so a file of exactly the cap without a size is never stored as complete (fail-closed) |
| a renderer before 0.10.4 (no cap) | `BrowserFetchStreamWriter` stops writing past the cap (`BrowserFetchStreamWriter::$isOverCap`): `TOO_LARGE`, never more than the cap on disk |

A click download (`browserClick` `download: true`) has the same cap in the renderer (`maxDownloadBytes`, or what the
session may still download): a document response the browser would download whose announced size is over it is
refused at its headers, before its body (`via: "headers"`, `size` = the announced size; 0 bytes on disk), a total
Chrome announces later cancels the download at that event, and a download without a size is watched on disk every
20 ms and at every progress event of Chrome and cancelled over the cap (on disk at most what the link delivers in
some tens of milliseconds over the cap: about 1.2 MB at 50 MB/s). The line
reads `Download refused: … from <address as page text> · TOO_LARGE (the file is larger than the cap per download)`.
The renderer log has one `click download` line per click download: host only, `totalBytes`, `receivedBytes`,
`outcome` (`STORED`, `TOO_LARGE`, `CANCELLED`, `FAILED`, `SIZE_UNWATCHABLE`), `durationMs` (renderer/README.md ›
Click downloads).

`TOO_LARGE` (`BrowserFetchedFile::REASON_TOO_LARGE`) fails the file at once with `TOO_LARGE (the file is larger than
the cap per download)` (`BrowserFetchedFile::TOO_LARGE_MESSAGE`, the sentence of a click download over its cap): no
retry and no second transfer. Before 0.10.4 a file over the cap was streamed whole in the tool call's window, then
handed to the worker (`BrowserDownloadWorkService::handFileToWorker()`: the bytes lie on the tool call's disk, the
worker starts again at offset 0), which streamed it whole a second time; only the drive refused it.

A server whose TLS certificate does not verify (expired, self-signed, incomplete chain, another host's name) is refused
`TLS_INVALID` (`BrowserRendererContract::REASON_TLS_INVALID`, since renderer 0.10.6; before, the guarded fetch did not
check certificates): no switch, no fetch without the check. A failed fetch names its cause: `FETCH_FAILED`, `TIMEOUT`
and `TLS_INVALID` carry `BrowserFetchedFile::$cause`
(`BrowserFetchFailureCause`: `phase` dns / connect / tls / http, `code`, `family`, `address`, `triedAddressCount`,
read by `BrowserFetchFailureCause::fromRendererData()`, which keeps only values of the expected shape). The file row's
reason is `BrowserFetchedFile::describeFailure()`: `FETCH_FAILED: connect ENETUNREACH IPv6 [2001:db8::1]`. The
renderer tries every checked address of a host, IPv4 first, and asks a server that cut the connection after a
browser's User-Agent once more under its own name (renderer/README.md › File fetch).

## Where the files land

| Path in the own drive | Content |
|---|---|
| `<web root>/<domain>/pages/<slug>/` | `manifest.json` (page facts, every file with role, type from the bytes, size, source URL, alt text), `page.md`, `page.html`, `source.html`, `screenshot-page-NN.jpg` in 2,000 px parts |
| `<web root>/<domain>/assets/` | pictures and other files, once per site (`<name>-<sha8>.<ext>`) |
| `<web root>/<domain>/` | the logo files (`logo.svg`, `logo-on-dark.svg`, `logo.png`, `logo-original.<ext>` = the very file `logo.png` was rendered from, in its served format, only when it is a still picture larger than `logo.png`'s drawing (same aspect ratio, at most 2 MB), `logo.<ext>` for a declared logo), `site.json` for a site |
| `<web root>/<domain>/files/` | `saveWebFile` without `folder` |
| `<folder>/` | `saveWebSite` / `saveWebFile` with `folder`: the folder takes the place of `<web root>/<domain>` |

The names are the sink contract's target convention (docblock of `Services\BrowserFileSink`): store them side by
side under these names, the manifests refer to the files by name.

**The web root.** `<web root>` is `AI.Browser.downloads.rootFolder` (`BrowserFileSinksService::getWebRootFolder()`,
default `DEFAULT_WEB_ROOT_FOLDER` `web`); `buildWebFolder()` answers `<web root>/<domain>` for the downloads and the
design tools alike. Valid: a relative path of at most `MAX_WEB_ROOT_FOLDER_SEGMENTS` (2) segments, each
`WEB_ROOT_FOLDER_SEGMENT_PATTERN` (letters, digits, `.`, `-`, `_`; a leading dot allowed, a trailing dot such as `web.`
not, `.` / `..` not), no leading or trailing slash (`findInvalidWebRootFolderReason()`). An invalid value throws `InternalErrorException` naming
`WEB_ROOT_FOLDER_SETTING`, the value and the reason wherever a site folder is built: a download tool call fails with
that text before a job row exists, a design tool's store fails, the worker run of a running page job fails and is
retried (`handleFailedSlice()`, FAILED with the reason after the fourth run). A value that is no string (an array, a
number, a bool) fails the same way ("is no valid folder: a string …, not array"); only a missing or empty setting is
`web`. The root is read when a folder is built, not stored per job: after a change, a running page job puts
the pages it captures later and their assets under the new root; a site job keeps its folder. A hidden system folder such as `.agent/web` keeps the downloads out of the
operator's file view; the drive's names allow a leading dot and ddd-agents resolves such a path, but the host's sink
must accept the folder too: the browser sink of ddd-clouddrive up to 0.14.2 refuses
a segment with a leading dot and falls back to `<web root>/<domain>` (every file of a site in one folder, the page
subfolders lost). Nothing in an answer, a tool description or the skill names `web/` literally; the answers name the
real folders.

**Storage facts (`describeStorage`).** Beside ddd-agents ≥ 0.45.0 (port `AgentStorageFactsProvider`, tag
`ai.agent_storage_facts_provider`) `Agents\Storage\BrowserStorageFactsProviderService` states one place: the web root
`<web root>/<domain>/` (what lands there, `FETCH_ONLY_WHAT_IS_NEEDED_NOTE`), with `drivePathPrefix` and
`lifetimeFromDrivePath` set to the web root, so its lifetime, scan and visibility are those the drive's provider states
for that folder (ddd-clouddrive: a system folder such as `.agent` with its `expiryDays`, a normal folder kept until
deleted). It registers only while the port exists (namespace gated by `AgentBrowserModule::STORAGE_FACTS_PROVIDER_CLASS`;
before, neither a service nor loaded) and states nothing without a file sink (`hasFileSink()`). The package names no
lifetime anywhere: the skill `Agent.Web.Downloads` points at `describeStorage` (only when offered) and every answer
carries `buildStoredUnderLine()` in its platform note.

**Exact paths in every answer.** The slug of a page folder is made from the whole address path
(`BrowserFileSinksService::buildPageSlug()`: `/de-de/funktionen` → `pages/de-de-funktionen`), so a path the model builds
from the address misses. The answers name it: a page answer `Folder:` per page, `Manifest:` once the page is DONE or
REPEATED, `Text:` when its page.md is stored; the
state of a job (`getWebDownload`, also while it runs) and a site answer list the saved pages (DONE or REPEATED, their
manifest is written) with folder and manifest, at most `BrowserDownloadAnswersService::LISTED_SAVED_PAGES`, a finished
site first its `site.json`; the end report (`BrowserDownloadReportsService::buildSavedPagesText()`) names the manifests
or `site.json`. The folder is the one the drive answered for the page's stored files
(`BrowserDownloadAnswersService::findPageFolderPath()`, roles `BrowserDownloadFile::PAGE_FOLDER_ROLES`), else the page
row's `folderPath`; the file names are `BrowserDownloadWorkService::MANIFEST_FILE_NAME`, `PAGE_MARKDOWN_FILE_NAME`,
`SITE_LIST_FILE_NAME`. The manifest has a file row of its own (role `BrowserDownloadFile::ROLE_MANIFEST`; page.md is
`ROLE_TEXT`) that keeps the path the drive answered (a drive that renames a taken name), and the answers name that
path (`findManifestPath()`); a page done before 0.9.2 has no such row and falls back to `buildManifestPathOfFolder()`
(the folder + `manifest.json`). The manifest row counts like page.md: one more file per done page in `fileCount` /
`filesDone` ("files X of Y" of the state line, the background job's progress, the admin screens) and in
`bytesStored`; while the drive scans it, in the count of `SCAN_PENDING_SENTENCE`; refused by the drive, in
`failedCount` and the progress answer's "Not saved:". No quota reads these counters. A page answer names the manifest
on its `Manifest:` line, not among the page's files. A manifest the drive refused (row failed or quarantined, none
stored) is listed under that page's "Not saved:" and named nowhere else: no `Manifest:` line, `findManifestPath()`
answers null, the saved-page lines say "manifest not saved", `getManifestPaths()` and the fact `manifestPaths` leave it
out (so that list can be shorter than `pageFolderPaths`), the end report names no manifest of that page.

**Saved pages, loaded once.** `BrowserDownloadAnswersService::findListedSavedPages()` answers a
`BrowserDownloadSavedPages` (elements `BrowserDownloadSavedPage`: `url`, `folderPath`, `manifestPath`, `markdownPath`;
`hasMorePages`, `getFolderPaths()`, `getManifestPaths()`) from two queries: the pages in DONE / REPEATED, at most
`LISTED_SAVED_PAGES` + 1 (`BrowserDownloadPagesService::findPagesOfDownloadInStates()`), and only their page-folder
files (`BrowserDownloadFilesService::findFilesOfPagesWithRoles()`). The tool computes it once per answer and passes
it to the text (`buildProgressAnswer()` / `buildSiteAnswer()` / `buildSavedPageLines()` take it as their last argument)
and to the structured facts.

**Facts in the result, guidance in the platform note.** The four download tools answer `Dtos\WebDownloadMcpResponseDto`:
the markdown answer plus the facts `download`, `state`, `folderPath`, `pageFolderPaths`, `manifestPaths`
(from `findListedSavedPages()`, at most `LISTED_SAVED_PAGES`). The model reads the markdown by default; the facts
appear in the structured shape (`outputFormat: structured`) and in the serialized result ddd-agents hands to
`AgentToolResultFactsService`.

All four tools carry `#[MCPToolReturnsUntrustedContent]`, and ddd-agents' injection screening reads the result of every
such tool, whatever its `MCPToolEffect` (they are `WORKSPACE`): a result that reads as an instruction to an AI is
removed. So the answers state facts only (`RUNNING_SENTENCE`, `SCAN_PENDING_SENTENCE` with the count,
`BrowserDownloadReportsService::RESUME_SENTENCE` "Resumable: …", `SAVED_FILES_HEADING`), and the platform's guidance
goes into the platform note (`buildGuidanceLines()`, ddd-agents' `MCPToolResponsePlatformNoteProvider`), which reaches
the model beside the result and stays out of `ToolCall::$result`:

| Guidance | When |
|---|---|
| `PATHS_SENTENCE` (where the paths are, how the shell reaches them) | every job |
| `buildStoredUnderLine()`: `Stored under <folder>: lives …` from ddd-agents' `AgentStorageFactsService::describeStoredUnder()` (the lifetime the drive states for that folder, live) | every job with a folder, beside ddd-agents ≥ 0.45.0; no line beside an older ddd-agents or when no storage place covers the folder |
| `EXACT_PATHS_SENTENCE`, `FOREIGN_NOTE` (use the paths as named; the pictures belong to the site) | page and site jobs |
| `FILES_FOREIGN_NOTE` (never run or open the files) | file jobs |
| `RUNNING_GUIDANCE` (no polling; getWebDownload for progress, stop) | a running job without a background job of this call |
| `DETACHED_GUIDANCE`: ddd-agents' detached-job sentence (`AgentBackgroundJob::buildDetachedAnswerText()`) with the download's id `dl-N` instead of the job's number, then `STOP_GUIDANCE` | a job that went on as a background job in this call |
| `RESUME_GUIDANCE` (getWebDownload, action resume) | a stopped or stalled job |
| ddd-agents' refusal text (`BrowserDownloadBackgroundJobsService::findRefusalTextOfReason()`, e.g. "Wait for one to end, or stop one with …") | a job whose background job was refused |
| `SCAN_PENDING_GUIDANCE` (tell the operator) | files in the malware scan |

The end report (`BrowserDownloadReportsService::buildReportText()`) is a background-job outcome without a platform
note: facts only, no tool call in it; the skill `Agent.Web.Downloads` says how to resume and read the state.

**Texts of ddd-agents stay out of the result.** ddd-agents exempts its own detached answer from the screening only for
calls it detached itself (`ToolCall::holdsOnlyPlatformText()`), not for a package that detaches its job and answers
with a result, so its texts that say what to do go into the platform note:

- A job that goes on as a background job: the answers take the `AgentBackgroundJob` (`buildPagesAnswer()`,
  `buildSiteAnswer()`, `buildFilesAnswer()`, `buildProgressAnswer()`) and the result states `BACKGROUND_JOB_SENTENCE`
  ("It runs on in the background as download dl-N (limit S s); …", `buildRunningLine()`);
  `buildGuidanceLines($browserDownload, $agentBackgroundJob)` carries ddd-agents' sentence with the download's id
  (`BrowserDownloadAnswersService::DETACHED_GUIDANCE`: "… do not wait for it and do not check on it … Never report it as
  finished") and `STOP_GUIDANCE`. No answer, note or stop reason of the package names the number of a background job
  (`#18`): the model would quote it instead of `dl-N` (`BrowserDownloadAnswersService::findDownloadKeyOfJob()`; the stop
  reason names the job by its label). The end notification and the activity lines of ddd-agents still show the job as
  `#12 «label»` (ddd-agents' format); the label holds `dl-N`. A string passed there (the sentence itself, as callers did before 0.9.2) is never quoted: it
  counts as a job without id (`RUNNING_SENTENCE`).
- A refused background job: the reason stored on the download is `REFUSAL_REASON_PREFIX`, ddd-agents' refusal reason
  in brackets and its refusal text (`not moved to the background: [SYNCHRONOUS_DRIVE] Not detached: …`;
  `buildRefusalReason()`, `BrowserDownloadBackgroundJobsService::findRefusalCodeOfReason()`,
  `BrowserDownloadBackgroundJobsService::REFUSAL_CODE_PATTERN`; the admin screens show it whole). The
  result's `Reason:` and the end report's marked reason state the fact of that reason
  (`BrowserDownloadBackgroundJobsService::REFUSAL_FACTS`, `buildFactualReason()`), one per
  `AgentBackgroundJobAdmission::REFUSAL_REASONS`: `SYNCHRONOUS_DRIVE` "background jobs are not available in this
  conversation (it runs without a background worker, e.g. a console chat)", `DELEGATION_CHILD`, `NO_STORED_CONVERSATION`,
  `SCHEDULE_RUN`, `OWNER_TURN_JOBS`, `TOO_MANY_JOBS`, `PROVIDER_MISSING`; a reason stored before 0.10.3 (no bracket) or
  one ddd-agents adds later states `REFUSED_REASON` ("ddd-agents refused the background job"). The refusal text goes
  into the platform note (`findRefusalTextOfReason()`, without the bracket). Other reasons are facts already and stay
  as they are.

## The file sink contract

`Services\BrowserFileSink` (tag `browser.file_sink`, one implementation per host, the first wins):

| Method | Contract |
|---|---|
| `storeFile(BrowserFileToStore, BrowserFileSinkContext): BrowserStoredFile` | stores or refuses (never throws for a refused file); no type refusal: the type from the bytes is recorded, delivery is always as an attachment, never run |
| `findStoredFiles(BrowserFilesToStore, BrowserFileSinkContext): BrowserStoredFiles` | the files the context's drive already holds under the SHA-256 of the given files, below their target folder; never throws (nothing found = empty) |
| `findFileStates(BrowserStoredFiles, BrowserFileSinkContext): BrowserStoredFiles` | the current state of files stored before, by `path`: `stored` once the scan released a file, `scanPending`, `quarantined`, `failed` with `refusalReason`; never throws (an unknown file is left out) |

`BrowserStoredFile::$reference` (optional): the file's drive reference (`drive/812`). The work service keeps it in
`BrowserDownloadFileOrigins::$driveReference` (the JSON column `origins`, no schema change) and every answer names it
before the path (`BrowserDownloadAnswersService::buildStoredFileReferenceText()`); `browserFindLogo` needs it for its
gallery. A sink without it keeps working (paths only).

`BrowserStoredFile` states: `STATE_STORED`, `STATE_DUPLICATE`, `STATE_SCAN_PENDING`, `STATE_LOCKED`,
`STATE_QUARANTINED`, `STATE_FAILED`, `STATE_REFUSED`. A file is fetched by the renderer's stream route into
a local file (`Entities\Files\BrowserFetchedFile`, `BrowserFetchStreamWriter`: constant memory, continued at
`offset + bytesWritten` after a slice end, an idle cut or a lost connection) and handed to the sink from there.

## Worker, transport and retries

- `MessageHandlers\BrowserDownloadMessage` (`browserDownloadId`, `failedSliceCount`) → `BrowserDownloadHandler`
  (`fromTransport: BrowserDownloadHandler::TRANSPORT` = `agent_browser_downloads`). One message is one time slice of
  `workerSliceSeconds`; then the job queues itself again until it is done. The handler reads the job without rights
  and hands a running job to `BrowserDownloadsService::runWorkerSlice()`, which resolves its operator (the job's
  `accountId`, read without rights) and runs the slice as that account with row rights off for the job's own rows;
  the file sink writes into the drive in the operator's own USER call context (a
  drive service checks the operator's rights, ddd-clouddrive 0.10), never as SYSTEM. A job whose operator no longer
  resolves ends FAILED at once (`NO_OPERATOR_REASON`, `abortJob()`, its background job ends FAILED, no drive write).
  The seams `findOperatorAccount()` and `actAsOperator()` are protected methods of the service. The handler raises its
  memory limit to 512M.
- A slice that throws is queued again by `runWorkerSlice()` (`handleFailedSlice()`, a `DelayStamp`) after
  `BrowserDownloadsService::SLICE_RETRY_DELAYS_SECONDS` = 60 s, 5 min, 15 min; the fourth failure in a row ends the job
  FAILED with its reason. `runWorkerSlice()` catches every slice failure and never rethrows it: the job's retries are
  its own. Route the message to its own transport with `max_retries: 0`, so Messenger adds no second retry chain
  (an error outside the slice, e.g. the job row not readable, goes to the failure transport once).
- A worker that is killed mid-slice leaves the job RUNNING; after `stallTimeoutSeconds` the check of its background
  job marks it STALLED (the conversation is notified) and `resume` continues it.
- No free renderer session or a busy one (`BrowserSessionAnswer::isBusy()`: HTTP 429 — the class is full, with several
  pods on every pod — or the reason `BUSY`), on the navigation or the capture: the page stays PENDING, the slice waits
  `busyRetrySeconds` and queues itself again (`BrowserDownloadWorkService::capturePage()` answers false). The same for
  a renderer that is not reached and for a 502 / 504 of a renderer with several pods
  (`BrowserSessionAnswer::isForwardingFailure()`): the job's reason starts with `waiting for the renderer, it is not
  reachable:`; without progress for `stallTimeoutSeconds` the job becomes STALLED.

## Configuration

`config/app/AI/Browser/downloads.php` (`AI.Browser.downloads.*`; a host file replaces the whole file, keep every key):
`workerSliceSeconds` 240, `inlineStoreBytesPerSecond` 2000000 (inside the detach window a fetched file is stored only
when it fits the rest of it), `stallTimeoutSeconds` 1800 (read by the background job's check), `packetFileIds` 200 (the
renderer answers at most 8 MB per `files` packet and names the rest), `fileTimeoutSeconds` 60 (a stream without a
byte stops and continues at its offset), `busyRetrySeconds` 30, `maxAnswerCharacters` 6000, `rootFolder` `web` (the
web root, see "Where the files land"), `acceptClickDownloads` false (sent when a session opens; the renderer stores
the downloads a click starts), `maxDownloadBytes` 52428800 (one click download and one streamed file, `maxBytes` of
`POST /browser/fetch`; the renderer caps them at `RENDER_DOWNLOAD_MAX_BYTES` / `RENDER_FETCH_MAX_BYTES`, 50 MiB each:
a higher value needs both raised).
`config/app/AI/Browser/files.php`: `maxFileBytes` 26214400 is sent as `maxFileBytes` with `analyse assets|capture`,
`saveAssets` and `logo` (`BrowserRendererService::prepareSessionRequest()`). The window of a tool call
is ddd-agents' `AI.backgroundJobs.detachWindowSeconds` (30; the former `inlineBudgetSeconds` 40 is gone), the limit of
a run section `AI.backgroundJobs.maxRunSeconds` (3600).

## Admin routes and screens

`BrowserSessionsControllerTrait` (same mount and hook `throwForbiddenUnlessBrowserAccessAllowed()` as the sessions):

| Route | Answer |
|---|---|
| `GET /downloads?state&conversationId&accountId&limit&offset` | jobs, newest first (`listBrowserDownloads`) |
| `GET /downloads/{browserDownloadId}` | one job with its pages (`getBrowserDownload`; a site lists the rest in `site.json`) |
| `GET /downloads/{browserDownloadId}/files?browserDownloadPageId&state&limit&offset` | the job's files (`listBrowserDownloadFiles`) |
| `POST /downloads/{browserDownloadId}/stop` | 409 when the job is not running; its background job CANCELLED, the conversation notified without waking |
| `POST /downloads/{browserDownloadId}/resume` | 409 when it is neither stopped nor stalled, or when ddd-agents refuses its new background job (the job stays STOPPED with the refusal as its reason) |

npm `./screen`: `BrowserDownloadsScreen`, `BrowserDownloadDetailScreen` (`BROWSER_DOWNLOAD_FILES_PAGE_SIZE`),
`useBrowserDownloadActions`, the pure helpers `browserDownloadProgressOf`, `browserDownloadTitleOf`,
`browserDownloadKindLabelOf`, `isBrowserDownloadStoppable`, `isBrowserDownloadResumable`,
`isNotableBrowserDownloadFile`, the status maps `BROWSER_DOWNLOAD_STATE`, `BROWSER_DOWNLOAD_PAGE_STATE`,
`BROWSER_DOWNLOAD_FILE_STATE` (label and tone per state), the filter lists `BROWSER_DOWNLOAD_STATE_FILTERS` /
`BROWSER_DOWNLOAD_FILE_STATE_FILTERS` with their types `BrowserDownloadStateFilter` / `BrowserDownloadFileStateFilter`,
and `browserBytesLabelOf()` (a size written like the server's file lines: `512 B`, `1.5 MB`, `1 GB`).
`useBrowserDownloadActions()` answers `BrowserDownloadActions` (`askStop` opens the stop dialog, `resume` continues at
once, `dialog` is rendered once by the screen); the hooks come from `createBrowserApi` (`adminUiBrowserDownloads` …). The screens'
texts are server messages of the package (`i18n/server-messages.json`, exported with `ddd-server-messages`); a host
mounts the two routes and adds them to its navigation and route classification (all reads except stop / resume).

## Host checklist

1. ddd-agents 0.46 or later (Composer `conflict` on older versions): the background jobs this module builds on and the
   call outcomes its web tools report.
2. Renderer image of the package version (contract 0.7.0, `features` `pageCapture` and `fileFetch` in `/healthz`)
   deployed **before** the PHP release: an older renderer leaves the tools unoffered (`pageCapture` missing).
3. A `BrowserFileSink` that implements `findStoredFiles()` and `findFileStates()` (the ddd-clouddrive sink does from
   ddd-clouddrive 0.8.0).
4. The tables `BrowserDownloads`, `BrowserDownloadPages`, `BrowserDownloadFiles` (schema diff): `app:agent:check-installation`
   requires them while `Agent.Web.Downloads` is bound (`BrowserFeatureTableConditionProviderService`). Upgrading from
   0.7.x: the diff drops `BrowserDownloads.reportedAt`; apply that drop only after the release is rolled out (the older
   code still maps the column). A copied `downloads.php` drops the key `inlineBudgetSeconds` (no longer read).
5. Messenger: a transport `agent_browser_downloads` with `max_retries: 0`, `BrowserDownloadMessage` routed to it, a
   consumer in the worker list.
6. Bind `Agent.Web.Downloads` → `AgentWebDownloadsMCPPackage`, `AgentWebPageSnapshotMCPPackage`,
   `AgentWebAssetsMCPPackage`, `AgentWebLogoMCPPackage` and list it in the web search skill's `subSkillNames`. The
   three session save packages need the renderer image of this release (features `pageSnapshot`, `assetList`,
   `logoCandidates`); deploy it first. Click downloads: `AI.Browser.downloads.acceptClickDownloads` true.
7. The daily `app:agent-browser:purge-sessions` (deletes ended jobs, marks RUNNING jobs without a worker chain STALLED).
8. ddd-agents' background jobs: the transport `ai_background_jobs` with its worker and the reaper cron
   (`app:agent:reap`): without them no stall is marked and no deadline ends a run section.
9. Optionally the two admin routes and screens.

## Traps

- Messenger retries on the downloads transport (`max_retries` above 0) put a second retry chain on top of the
  slice's own 60 s / 5 min / 15 min (`runWorkerSlice()`); keep `max_retries: 0` and the transport separate from other
  messages.
- No consumer on `agent_browser_downloads`: every job that does not finish within the window stays RUNNING and turns
  STALLED after 30 minutes (through the check of its background job); nothing is lost, `resume` once a consumer runs.
  A page or site job by address does nothing at all in its call then: the call only waits the window for the worker.
- A cold downloads worker (scaled to zero, started on demand) spends the detach window starting: a `saveWebPage` that a
  running worker ends in a few seconds then always answers as a background job with a notification later. Keep at
  least one consumer of `agent_browser_downloads` running.
- A download in a sub-agent or on a synchronous drive (console, eval) that does not end within 30 s is STOPPED: ddd-agents
  refuses the detach there. Resume it from the root conversation.
- A sink without `findStoredFiles()` / `findFileStates()` no longer satisfies the interface (fatal at container build).
- A download is not a read: to answer from a page once, the skill tells the model to read it (`getWebPageAsMarkdown`).

## Troubleshooting

| Symptom | Check |
|---|---|
| `saveWebPage` / `saveWebSite` not offered | the file sink, the renderer's `features` (`pageCapture`), `useBrowser`, the skill binding |
| `saveWebPage` / `saveWebSite` holds the turn for minutes (up to the window plus one page capture, ~220 s) | the call works on the job itself where it is not run in the worker (`BrowserDownloadBackgroundJobsService::mayRunJobOfCallInWorker()` false): a save of the browser session's page (`saveWebPage` without url), a refused call (sub-agent, synchronous drive, evaluation, too many jobs); a package before 0.10.7 did so for every call. By address in a root conversation the call returns after the window (`AI.backgroundJobs.detachWindowSeconds`) |
| a page save by address always answers "still running in the background", even for a small page | the downloads worker starts cold or is busy: the first run (`runJobInWorkerWithinWindow()`) did not end within the window; keep a consumer of `agent_browser_downloads` running |
| a job stays RUNNING, answers name only the job id | the `agent_browser_downloads` consumer; worker log "Download job N: one slice"; its background job (`app:db:read 'SELECT id, state, checkCount, lastCheckedAt FROM AgentBackgroundJobs WHERE kind = ''browser.download'' AND reference = ''<id>'''`) and the `ai_background_jobs` worker |
| a job is STALLED | the worker was killed or did not run for `stallTimeoutSeconds`: `getWebDownload` `resume` or the admin resume |
| `saveWebFile` STOPPED "not moved to the background: background jobs are not available in this conversation" | ddd-agents refused the detach with `SYNCHRONOUS_DRIVE`: the turn runs without a run claim of a worker (a synchronous console chat such as `app:ai-agent:chat`). Run the conversation through the agent's workers, or resume it there; the stored reason names the code in brackets |
| `resume` of a job whose files all failed or are stored | ends at once DONE (`BrowserDownloadsService::finishJobWithoutOpenWork()`, `BrowserDownloadsService::hasOpenWork()`: no PENDING / CAPTURED page, no PENDING / TRANSFERRING file), its failures named; no background job is started for it (also the admin resume). Before 0.10.3 it ran on as "running · files 1 of 1, 1 failed" |
| a site answers 403 to `saveWebFile` of a file its page linked | hotlink protection: the address must be one the session's page showed or linked (a ref, its own host, a session result showing it in full) to be sent with the page as Referer ([Referer of a saved file](#referer-of-a-saved-file)); a renderer before 0.10.3 sends the page's full address to every host |
| a job is STOPPED with `not moved to the background: …` | ddd-agents refused the detach (a sub-agent, a synchronous drive, too many jobs): resume it from the root conversation |
| a job is STOPPED after the time limit of its background job | the run section reached `AI.backgroundJobs.maxRunSeconds`: `resume` continues with a new background job |
| a RUNNING job without a worker chain never moves | the daily purge marks it STALLED after `stallTimeoutSeconds` (`markStalledJobsWithoutWorker()`); then `resume` |
| `resume` refused: the page of a browser session | the job was saved from the session (`via` session), which has ended or shows another page (`findResumeRefusal()`): save the page again with `saveWebPage` |
| a job ended FAILED | four failed slices in a row: `reason` of the job, the worker log ("failed run N") |
| a job ended FAILED with `NO_OPERATOR_REASON` | the account that started it (`accountId`) no longer exists; the job stops at once, what was stored stays; start it again as an existing account |
| a slice's drive write is refused | the slice writes as the job's operator (USER context, the drive checks that account's rights since ddd-clouddrive 0.10): the operator lacks rights on the target folder or space |
| a file failed `TOO_LARGE (the file is larger than the cap per download)` | over `AI.Browser.downloads.maxDownloadBytes`: raise it together with the renderer's `RENDER_FETCH_MAX_BYTES` ([Size cap and fetch failures](#size-cap-and-fetch-failures)) |
| a click download over the cap wrote tens of MB into the renderer's downloads directory before `TOO_LARGE`, the renderer log has no `click download` line | a renderer image before 0.10.5 (the size watch looked every 200 ms, nothing refused at the headers): deploy the renderer of the release ([Size cap and fetch failures](#size-cap-and-fetch-failures)) |
| a file failed `TLS_INVALID: tls <code> …` | the site's certificate does not verify (`CERT_HAS_EXPIRED`, `DEPTH_ZERO_SELF_SIGNED_CERT`, `UNABLE_TO_VERIFY_LEAF_SIGNATURE` for an incomplete chain, `ERR_TLS_CERT_ALTNAME_INVALID`); the renderer refuses it like a browser, there is no switch; tell the owner the site's certificate is broken |
| a file failed `FETCH_FAILED: <phase> <code> …` | the cause names where the fetch broke: `dns` (the host does not resolve from the renderer), `connect` with `ENETUNREACH` / `EHOSTUNREACH` (the pod has no route to that address; every checked address was tried, IPv4 first), `tls` (a handshake that broke; a certificate that does not verify is `TLS_INVALID`), `http` `ECONNRESET` (the server cut the connection after the request, also under the renderer's own name); the renderer's log line `fetch` has the same cause |
| files `locked` | larger than the drive scanner's limit: raise the scanner limit, the drive's maintenance rescans |
| files stay `scanPending` | the drive's malware scan did not decide yet (scanner reachable?) |
| 409 on stop / resume | the job is not running (stop) or neither stopped nor stalled (resume) |
| `app:agent:check-installation` names the download tables | apply the schema diff of the three tables |
| every store fails with `AI.Browser.downloads.rootFolder … is no valid folder` | the setting: a string, relative, at most two segments, no `..`, no slashes at the ends, no segment ending in a dot (`web.`) |
| with `rootFolder` `.agent/web` every file of a site lands flat in `.agent/web/<domain>` | the host's sink refuses a leading-dot segment and falls back (ddd-clouddrive ≤ 0.14.2): a sink version that accepts the folder |
| a tool answer is replaced by the security removal | an instruction-like line in the result: guidance belongs in `buildGuidanceLines()`, the answer states facts |
| `browserClick` `download: true` answers "navigated to …file.pdf" and no download | a renderer before 0.10.2: Chrome showed the PDF in its viewer (headed); 0.10.2 takes it (`downloadWait.state` `fileResponse`) — deploy the renderer image of the release |
| `browserClick` `download: true` answers "No download started yet: the page shows a waiting page" | the waiting page's script did not start the download within `RENDER_CLICK_DOWNLOAD_WAIT_MS` (or the act deadline): `saveWebFile` with the address the answer names, or raise the wait |
| `saveWebFile` asks the operator for an address a click answer named | ddd-agent-browser before 0.10.2 read stored results as JSON (`https:\/\/…`, `\n` after the address): update; with 0.10.2 `BrowserAgentSessionsService::readShownTextsOfToolResult()` reads them as shown |
