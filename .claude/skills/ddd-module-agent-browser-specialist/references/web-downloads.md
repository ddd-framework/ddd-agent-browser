# Web downloads (pages, sites, files into the own drive)

Short names are relative to `DDD\Domain\AI\{Entities,Services,Repo}\Browser\…` as in SKILL.md.

## Contents

- [Tools and skill](#tools-and-skill)
- [Job model](#job-model)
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
| `saveWebSite` | a whole site as a job: from the start page every page of the same host (www. is the same host) reached by links, breadth first, each address once; a page whose text equals a saved one is not followed. `maxPages` (≥ 1), `maxDepth` (≥ 0), `pathPrefix` (normalised to a leading `/`), `folder` (a folder of the own drive the operator named; replaces `web/<domain>`) |
| `saveWebFile` | files by address (`url` / `urls`), any size: streamed, continued at its offset after an interruption; type read from the bytes, nothing is run |
| `getWebDownload` | the state of a job of this conversation (`download`: `dl-…`); `action` `stop` (what is stored stays) or `resume` (a stopped or stalled job) |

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
- No robots or policy gate and no product limit (pages, files, bytes, days): what the drive limits (quota, its largest
  file, its scan) stands as the reason at the file; the job goes on.

## Job model

| Entity (table) | Holds |
|---|---|
| `Entities\Downloads\BrowserDownload` (`BrowserDownloads`) | one job: `kind` PAGE / SITE / FILES, `state` RUNNING / DONE / STOPPED / STALLED / FAILED, conversation, agent space, account, workspace key, start URL, `via` url / session, `folderPath`, `parameters` (`BrowserDownloadParameters`), counters (`pageCount`, `pagesDone`, `fileCount`, `filesDone`, `failedCount`, `bytesStored`), `reason`, `lastProgressAt`, `finishedAt`, `reportedAt` |
| `BrowserDownloadPage` (`BrowserDownloadPages`) | one page: PENDING → CAPTURED → DONE, FAILED, REPEATED (text equal to a saved page) |
| `BrowserDownloadFile` (`BrowserDownloadFiles`) | one file: PENDING, TRANSFERRING, then the sink's state `stored`, `duplicate`, `scanPending`, `locked`, `quarantined`, `failed` |

- Services: `Services\Downloads\BrowserDownloadsService` (`createJob()`, `runJob()`, `runWorkerSlice()`, `queueJob()`,
  `handleFailedSlice()`, `abortJob()`, `stopJob()`, `resumeJob()`, `finishJob()`, `markStalledJobs()`, `purgeJobsEndedBefore()`,
  `reportEndToConversation()`), `BrowserDownloadWorkService` (capture, fetch, store), `BrowserDownloadPagesService`,
  `BrowserDownloadFilesService`, `BrowserDownloadsAdminService`; answers `Services\Agents\BrowserDownloadAnswersService`,
  the end report `BrowserDownloadReportsService`.
- A tool call runs its job inline for `inlineBudgetSeconds` (40 s): done within it, the answer carries the result;
  otherwise it names the job id and the progress, and the worker goes on. The conversation is told at the end
  (`reportEndToConversation()`); the model is told not to poll.
- A 404, a 500 or a quarantined file is a failed page or file with its reason; the job keeps going.
- Duplicates: before a fetch the sink is asked for files with the same SHA-256 below the target folder
  (`findStoredFiles()`); a hit is recorded as `duplicate` without fetching again.
- `scanPending` / `locked`: the answer says that the malware scan still runs (files stay locked until it is clean), or
  lists files that are stored but too large for the scanner (`BrowserDownloadAnswersService::LOCKED_HEADING`); nobody
  reads them until a scan with a higher limit releases them.
- A worker slice answers a `BrowserDownloadSliceResult` (what the slice did, and whether the next run must wait because
  the renderer had no free session). `BrowserDownloadFile` keeps `BrowserDownloadFileOrigins`: the pages that use the
  file and the further URLs the same bytes came from.
- The end report reaches the conversation as the signal `BrowserConversationSignalSource::BROWSER_DOWNLOAD_ENDED`
  (written by `BrowserDownloadReportsService` from the job's rows, never by a client; a running turn takes it at its next
  model call).
- What the renderer's `capture` answers is read into `BrowserCapture` (capture id for the `files` action):
  `BrowserCapturePage` (page facts, all third-party text) with `BrowserCaptureHeading` / `BrowserCaptureHeadings`, `BrowserCaptureLink` / `BrowserCaptureLinks`
  (target without fragment, text, same host or not) and `BrowserCaptureMetaTag` / `BrowserCaptureMetaTags` (Open Graph tags);
  `BrowserCaptureFile` / `BrowserCaptureFiles` (files without bytes; `isHeld` = the renderer holds the bytes, otherwise the stream route
  fetches `sourceUrl`); `BrowserCaptureSkippedFile` / `BrowserCaptureSkippedFiles` (left out with a reason such as `CAPTURE_STORE_FULL`,
  `NOT_BUFFERED`, `FETCH_FAILED`). The `files` action answers `BrowserCapturePacketFiles` (one packet, at most 8 MB) of
  `BrowserCapturePacketFile`.
- Stalled: `app:agent-browser:purge-sessions` marks a RUNNING job without progress for `stallTimeoutSeconds` as
  STALLED (`resume` continues where it stood) and deletes the rows of jobs that ended before
  `AI.Browser.sessions.retentionDays` (their files stay in the drive).

## Where the files land

| Path in the own drive | Content |
|---|---|
| `web/<domain>/pages/<slug>/` | `manifest.json` (page facts, every file with role, type from the bytes, size, source URL, alt text), `page.md`, `page.html`, `source.html`, `screenshot-page-NN.jpg` in 2,000 px parts |
| `web/<domain>/assets/` | pictures and other files, once per site (`<name>-<sha8>.<ext>`) |
| `web/<domain>/` | the logo files (`logo.svg`, `logo-on-dark.svg`, `logo.png`, `logo-original.<ext>`), `site.json` for a site |
| `web/<domain>/files/` | `saveWebFile` without `folder` |
| `<folder>/` | `saveWebSite` / `saveWebFile` with `folder`: the folder takes the place of `web/<domain>` |

The names are the sink contract's target convention (docblock of `Services\BrowserFileSink`): store them side by
side under these names, the manifests refer to the files by name.

## The file sink contract

`Services\BrowserFileSink` (tag `browser.file_sink`, one implementation per host, the first wins):

| Method | Contract |
|---|---|
| `storeFile(BrowserFileToStore, BrowserFileSinkContext): BrowserStoredFile` | stores or refuses (never throws for a refused file); no type refusal: the type from the bytes is recorded, delivery is always as an attachment, never run |
| `findStoredFiles(BrowserFilesToStore, BrowserFileSinkContext): BrowserStoredFiles` | the files the context's drive already holds under the SHA-256 of the given files, below their target folder; never throws (nothing found = empty) |
| `findFileStates(BrowserStoredFiles, BrowserFileSinkContext): BrowserStoredFiles` | the current state of files stored before, by `path`: `stored` once the scan released a file, `scanPending`, `quarantined`, `failed` with `refusalReason`; never throws (an unknown file is left out) |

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
  resolves ends FAILED at once (`NO_OPERATOR_REASON`, `abortJob()`, reported to the conversation, no drive write).
  The seams `findOperatorAccount()` and `actAsOperator()` are protected methods of the service. The handler raises its
  memory limit to 512M.
- A slice that throws is queued again by `runWorkerSlice()` (`handleFailedSlice()`, a `DelayStamp`) after
  `BrowserDownloadsService::SLICE_RETRY_DELAYS_SECONDS` = 60 s, 5 min, 15 min; the fourth failure in a row ends the job
  FAILED with its reason. `runWorkerSlice()` catches every slice failure and never rethrows it: the job's retries are
  its own. Route the message to its own transport with `max_retries: 0`, so Messenger adds no second retry chain
  (an error outside the slice, e.g. the job row not readable, goes to the failure transport once).
- A worker that is killed mid-slice leaves the job RUNNING; after `stallTimeoutSeconds` the purge cron marks it
  STALLED and `resume` continues it.
- No free renderer session (`BUSY`): the slice waits `busyRetrySeconds` and queues itself again.

## Configuration

`config/app/AI/Browser/downloads.php` (`AI.Browser.downloads.*`; a host file replaces the whole file, keep every key):
`inlineBudgetSeconds` 40, `workerSliceSeconds` 240, `inlineStoreBytesPerSecond` 2000000 (inside the inline budget a
fetched file is stored only when it fits the rest of it), `stallTimeoutSeconds` 1800, `packetFileIds` 200 (the
renderer answers at most 8 MB per `files` packet and names the rest), `fileTimeoutSeconds` 60 (a stream without a
byte stops and continues at its offset), `busyRetrySeconds` 30, `maxAnswerCharacters` 6000.

## Admin routes and screens

`BrowserSessionsControllerTrait` (same mount and hook `throwForbiddenUnlessBrowserAccessAllowed()` as the sessions):

| Route | Answer |
|---|---|
| `GET /downloads?state&conversationId&accountId&limit&offset` | jobs, newest first (`listBrowserDownloads`) |
| `GET /downloads/{browserDownloadId}` | one job with its pages (`getBrowserDownload`; a site lists the rest in `site.json`) |
| `GET /downloads/{browserDownloadId}/files?browserDownloadPageId&state&limit&offset` | the job's files (`listBrowserDownloadFiles`) |
| `POST /downloads/{browserDownloadId}/stop` | 409 when the job is not running |
| `POST /downloads/{browserDownloadId}/resume` | 409 when it is neither stopped nor stalled |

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

1. Renderer image of the package version (contract 0.7.0, `features` `pageCapture` and `fileFetch` in `/healthz`)
   deployed **before** the PHP release: an older renderer leaves the tools unoffered (`pageCapture` missing).
2. A `BrowserFileSink` that implements `findStoredFiles()` and `findFileStates()` (the ddd-clouddrive sink does from
   ddd-clouddrive 0.8.0).
3. The tables `BrowserDownloads`, `BrowserDownloadPages`, `BrowserDownloadFiles` (schema diff): `app:agent:check-installation`
   requires them while `Agent.Web.Downloads` is bound (`BrowserFeatureTableConditionProviderService`).
4. Messenger: a transport `agent_browser_downloads` with `max_retries: 0`, `BrowserDownloadMessage` routed to it, a
   consumer in the worker list.
5. Bind `Agent.Web.Downloads` → `AgentWebDownloadsMCPPackage` and list it in the web search skill's `subSkillNames`.
6. The daily `app:agent-browser:purge-sessions` (marks stalled jobs, deletes ended ones).
7. Optionally the two admin routes and screens.

## Traps

- Messenger retries on the downloads transport (`max_retries` above 0) put a second retry chain on top of the
  slice's own 60 s / 5 min / 15 min (`runWorkerSlice()`); keep `max_retries: 0` and the transport separate from other
  messages.
- No consumer on `agent_browser_downloads`: every job that does not finish inline stays RUNNING and turns STALLED after
  30 minutes; nothing is lost, `resume` once a consumer runs.
- A sink without `findStoredFiles()` / `findFileStates()` no longer satisfies the interface (fatal at container build).
- A download is not a read: to answer from a page once, the skill tells the model to read it (`getWebPageAsMarkdown`).

## Troubleshooting

| Symptom | Check |
|---|---|
| `saveWebPage` / `saveWebSite` not offered | the file sink, the renderer's `features` (`pageCapture`), `useBrowser`, the skill binding |
| a job stays RUNNING, answers name only the job id | the `agent_browser_downloads` consumer; worker log "Download job N: one slice" |
| a job is STALLED | the worker was killed or did not run for `stallTimeoutSeconds`: `getWebDownload` `resume` or the admin resume |
| a job ended FAILED | four failed slices in a row: `reason` of the job, the worker log ("failed run N") |
| a job ended FAILED with `NO_OPERATOR_REASON` | the account that started it (`accountId`) no longer exists; the job stops at once, what was stored stays; start it again as an existing account |
| a slice's drive write is refused | the slice writes as the job's operator (USER context, the drive checks that account's rights since ddd-clouddrive 0.10): the operator lacks rights on the target folder or space |
| files `locked` | larger than the drive scanner's limit: raise the scanner limit, the drive's maintenance rescans |
| files stay `scanPending` | the drive's malware scan did not decide yet (scanner reachable?) |
| 409 on stop / resume | the job is not running (stop) or neither stopped nor stalled (resume) |
| `app:agent:check-installation` names the download tables | apply the schema diff of the three tables |
