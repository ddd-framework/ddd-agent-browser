---
name: ddd-module-agent-browser-specialist
description: "Builds mgamadeus/ddd-agent-browser: sessions (navigate, refs, act, tabs, uploads), design reading (browserExtractDesign, browserInspect, browserExportAssets), page screenshots, the page reader (WebPageTextSource, PDF), web downloads into the drive (saveWebPage, saveWebSite, saveWebFile, getWebDownload, browserSavePageSnapshot, browserListAssets, browserSaveAssets, browserListPictures, browserFindLogo, click downloads). Covers renderer contract, image version, limits (RENDER_* env), check-renderer, admin screens, origin rules, owner consent, rights useBrowser/useWeb, BrowserFileSink, config AI.Browser.*. Use when installing the module, saving a page, site, file, logo or pictures with names, a download job STALLED or FAILED, saveWebPage holds the turn, a file fails TLS_INVALID, files stay locked, download lifetimes, renderer image mismatch, a limit changes, a session tool refuses (SESSION_GONE, STALE_REF, BUSY, CONSENT_REQUIRED, UPLOADS_OFF), a host writes the sink, or no web outcome in the conversation view."
metadata:
  author: mgamadeus
  version: "1.0.2"
  framework: mgamadeus/ddd
---

# ddd-agent-browser

PHP lives in the AI domain: `DDD\Domain\AI\{Entities,Services,Repo}\Browser\…` (short names below are relative to
it). Classes and tables keep the `Browser` prefix.

## Pieces

| Piece | Class / file |
|---|---|
| Module | `DDD\Modules\AgentBrowser\AgentBrowserModule` (agent part — `Entities\Browser\Agents`, `Services\Browser\Agents`, `Presentation\Mcp\Client\Browser` — only beside ddd-agents) |
| Contract | `Entities\Renderer\BrowserRendererContract` + README › "Renderer contract" |
| Renderer calls | `Services\BrowserRendererService` → `Repo\Argus\Sessions\ArgusBrowserSessionAnswer`, `Repo\Argus\Renderer\ArgusBrowserRendererHealth`, `Repo\Argus\Pages\ArgusBrowserPageScreenshot` (stateless route) |
| Session request / answer | `Entities\Sessions\BrowserSessionRequest`, `BrowserSessionAnswer` (+ `Answers\*`) |
| Sessions and log | `BrowserSession`, `BrowserSessionEvent` (tables `BrowserSessions`, `BrowserSessionEvents`; required by ddd-agents' installation check only while `AI.Browser.sessions.enabled`: `Services\Installation\BrowserFeatureTableConditionProviderService`), `Services\BrowserSessionsService` |
| Rules | `Services\BrowserOriginRulesService` (URL / text origin), `Services\BrowserAccessService` (account gate, limits; the right `useBrowser` decides who browses) |
| Files | `Services\BrowserFileSink` (host port, tag `browser.file_sink`), `Services\BrowserFileSinksService` |
| Storage facts | beside ddd-agents ≥ 0.45.0 (port `AgentStorageFactsProvider`; namespace gated by `AgentBrowserModule::STORAGE_FACTS_PROVIDER_CLASS`, neither a service nor loaded before): `Services\Agents\Storage\BrowserStorageFactsProviderService` states the web root `<web root>/<domain>/` for `describeStorage`, its lifetime taken from the drive's place of that folder (`lifetimeFromDrivePath`), nothing without a file sink; every download answer's platform note carries `BrowserDownloadAnswersService::buildStoredUnderLine()` (folder + lifetime): [references/web-downloads.md](references/web-downloads.md) › Where the files land |
| Page screenshot call | `Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot`, built by `BrowserRendererService::createPageScreenshotLoader()` with `newInstance()` (an application's same-path subclass replaces it); hooks `isRenderingAvailable()`, `buildLoadEndpoint()`, `isExternalCall()`, `buildRequestHeaders()`, `buildRequestBody()`, `findContentOfAnswer()`, `findFailureReasonOfAnswer()` / `findFailureReasonOfTransportError()` (static, called on the loader's class), `mapRendererResponse()` (README › "Customising the renderer call"); `#[ArgusLoad]` is not inherited — `prepareCall()` gives a subclass without it the package cache; availability `BrowserRendererService::isPageRenderingAvailable()`; health row `pageScreenshots` (`checkPageScreenshotCall()`, not probed) |
| Agent side | `Services\Agents\BrowserAgentSessionsService` (consent, submission release, log), `BrowserAgentAnswersService` (texts, refusals, screenshot parts), `BrowserAgentPagesService` (page tools: capture, parts, tall-window retry, host refusal) with `Entities\Browser\Pages\BrowserPageScreenshot` and `Entities\Browser\Agents\BrowserPageScreenshotPart` |
| Tools | `Presentation\Mcp\Client\Browser\AgentWebBrowserMCPPackage` (`agent.web.browser`), `BrowserDesignMCPPackage` (`agent.web.browserDesign`: `browserExtractDesign`, `browserInspect`), `BrowserDesignAssetsMCPPackage` (`agent.web.browserDesign.assets`: `browserExportAssets`, only with a file sink; bound to `Agent.Web.BrowserDesign` beside the design package), `AgentWebDownloadsMCPPackage` (`agent.web.downloads`: [references/web-downloads.md](references/web-downloads.md)), the session save packages on the shared base `AgentWebSavesMCPPackage`: `AgentWebPageSnapshotMCPPackage` (`agent.web.downloads.snapshot`: `browserSavePageSnapshot`), `AgentWebAssetsMCPPackage` (`agent.web.downloads.assets`: `browserListAssets`, `browserSaveAssets`), `AgentWebLogoMCPPackage` (`agent.web.downloads.logo`: `browserFindLogo`), `AgentWebPicturesMCPPackage` (`agent.web.downloads.pictures`: `browserListPictures`, feature `pictureContext`), each offered only with its renderer feature and a file sink, `BrowserPagesMCPPackage` (`agent.web.pages`, tool `getWebPageAsScreenshot` — same global name as ddd-agents' `agent.webPageScreenshot`: a host binds one) |
| Skills | `config/app/AI/Skills/Agent/Web/Browser.md` (names the sub-skill `BrowserDesign.md`), `Pages.md` (sub-skill a host adds to its web search skill), `Downloads.md` (`Agent.Web.Downloads`, sub-skill of `Agent.Web.Search` and `Agent.Web.Browser`) |
| Downloads | `Entities\Downloads\BrowserDownload`, `BrowserDownloadPage`, `BrowserDownloadFile` (tables `BrowserDownloads`, `BrowserDownloadPages`, `BrowserDownloadFiles`), `Services\Downloads\BrowserDownloadsService` and siblings, `MessageHandlers\BrowserDownloadMessage` → `BrowserDownloadHandler` (transport `agent_browser_downloads`), config `AI.Browser.downloads.*`; beside ddd-agents each run section is a background job (kind `browser.download`, `Services\Agents\BackgroundJobs\BrowserDownloadBackgroundJobsService`, provider `BrowserDownloadBackgroundJobProviderService`): [references/web-downloads.md](references/web-downloads.md) |
| Conversation view | beside ddd-agents 0.46.0 (the floor since 0.11.0): outcomes of the web tools (`Services\Agents\Downloads\BrowserDownloadOutcomesService`, `web.pageSaved`, `web.siteSaved`, `web.filesSaved`, `web.assetsSaved`, `web.snapshotSaved`, `web.logoSaved` / `web.logoCandidatesListed`, `web.clickDownloadSaved`, `web.assetsExported`, `web.assetsListed`, `web.picturesListed`, `web.downloadChecked`; addresses as host and path), phases `capture` / `download`, stored files once into the conversation's file list (`BrowserDownloadConversationFilesService`, `BrowserDownloadsService::recordFilesOfCall()`, `BrowserDownloadsService::buildOutcomeOfDownload()`): [references/web-downloads.md](references/web-downloads.md) › "The conversation view" |
| Web tooling | page snapshot, single assets, logo candidates, click downloads, uploads into a form, the renderer's limits (tab limit), PDF over HTTP: [references/web-tooling.md](references/web-tooling.md) |
| Page reader | `Services\PageText\BrowserWebPageTextSourceService` (ddd-agents ≥ 0.3.1 `WebPageTextSource`; `AI.Browser.pageText`, default off; HTTP via `GuardedHttpFetchService` + `BrowserHtmlMarkdownService`, browser via session `navigate` / `snapshot` text / `close`; `render` auto / always / never) |
| Admin | `Presentation\Api\Admin\Browser\BrowserSessionsControllerTrait` (hook `throwForbiddenUnlessBrowserAccessAllowed()`, DTOs in `…\Dtos\`) on `Services\BrowserSessionsAdminService`, the download routes (`/downloads`, `/downloads/{id}`, `…/files`, `…/stop`, `…/resume`; 409 in a wrong state) on `Services\Downloads\BrowserDownloadsAdminService`; renderer check `BrowserRendererService::checkDeployments()` → `Entities\Renderer\BrowserRendererDeploymentChecks` |
| npm (`web/`) | `@mgamadeus/ddd-agent-browser` (same version): `createBrowserApi`, `./screen` `BrowserSessionsScreen`, `BrowserSessionDetailScreen` (conversation links through `AdminUiProvider.linkComponent` or the `linkComponent` prop), `BrowserRendererCard`, `BrowserConversationLink`, `useCloseBrowserSession`, `BrowserDownloadsScreen`, `BrowserDownloadDetailScreen`, `useBrowserDownloadActions`; texts in `i18n/server-messages.json`; peers ddd-admin-ui ≥ 0.7.0 |
| Console | `app:agent-browser:check-renderer`, `app:agent-browser:purge-sessions` (also deletes the rows of ended download jobs; aliases `app:browser:*`) |
| Renderer image | `ghcr.io/ddd-framework/ddd-agent-browser-renderer:<version>` (`renderer/`, contract `BrowserRendererContract::CONTRACT_VERSION` = the package version); `/healthz` names `features` (`pageCapture`: the `capture` analysis and the `files` action; `fileFetch`: the streamed `POST /browser/fetch` with an `offset` and a cap on the whole file (`maxBytes` = `AI.Browser.downloads.maxDownloadBytes`, `TOO_LARGE`; a failure's `cause`: [references/web-downloads.md](references/web-downloads.md) › Size cap and fetch failures); the web tooling features, each gating its PHP tool ([references/web-tooling.md](references/web-tooling.md)): `pageSnapshot` (page as a folder), `assetList` (`assets`, `saveAssets`, `[asset=a3]` in text snapshots), `clickDownloads` (`acceptClickDownloads` of `open`, `downloads[]` of `act`), `logoCandidates` (`logo`: top 5 with confidence, contact sheet, `candidate`; the logo export stores only a clearly leading candidate, else skips `UNSURE`), `requestCaps` (`maxFileBytes` / `maxBytes` / `maxDownloadBytes` per request, `limits` incl. `maxTypedChars`), `fileUploads`, `configurableLimits`: README › "Renderer contract" › "Web tooling routes", renderer/README.md); the entrypoint clears a stale Xvfb lock and ends with 0 on a signal before node runs (node holds an early signal in `lib/early-signals.mjs` until the server takes it over; a pod still starting ends at once with 0), Chrome runs without the back-forward cache; the session role runs on one pod or on several behind one Service (`RENDER_PEER_SERVICE` = the headless Service; session key `<incarnation>.<secret>`, any pod forwards to the holder; `renderer/README.md` › "Several session pods", manifests `renderer/deploy/k8s/sessions/`); `/healthz` of a session pod adds `pod.incarnation`, `draining`, `peers {seen, reachable, drainingPeers, unreachablePeers}` → `BrowserRendererHealth::$podIncarnation`, `$isDraining`, `$peersSeen`, `$peersReachable`, `$drainingPeers`, `$unreachablePeers` (null from a renderer before 0.9.5: no peer counts as draining), `missesPeers()` / `countUnreachablePeers()` (a problem of the check command), `hasDrainingPeers()` (a note, never red); a pod in its shutdown phase still answers `/peer/state` with `closing` |
| Config / env | `config/app/AI/Browser/` (`AI.Browser.*`); env `AI_BROWSER_RENDERER_URL`, `…_SESSION_URL`, `…_TOKEN`, `…_EXTRA_HEADERS` (JSON object: gateway headers on every renderer call, `BrowserRendererService::getExtraHeaders()`, merged by `addExtraHeaders()` (own headers win in any case); a subclass overriding `buildRequestHeaders()` keeps `+ $this->extraHeaders`) |

## Rules

1. The contract lives in one place (README + `BrowserRendererContract`). The renderer side (`renderer/`) is owned
   separately: change PHP to match, never edit `renderer/` from the PHP side. Renderer first, PHP second.
2. A navigation target that is not a public http(s) host is answered `BLOCKED` before any call.
3. A model-written URL runs only from an operator message, a named host's bare start page, or a result that showed it
   in full; a typed text only from an operator message. Otherwise `OwnerConsentsService::requireOwnerConsentForStep()`
   asks (refused without an operator).
4. `CONSENT_REQUIRED` from `act`: reserve consent bound to method + target + field values (never the token); not
   reserved → `OwnerConsentMissingException` naming target and values; reserved → repeat once with `releaseToken`,
   then `markConsentUsed()`.
5. Every page string in an answer is wrapped (`ToolResultUntrustedSegments`); answers stay ≤ `maxAnswerCharacters`.
6. The screenshot call only calls and maps; host refusal, PNG check, parts, tall-window retry, picture budget, tool
   and skill stay in `BrowserAgentPagesService` for every subclass. One mechanism: the same-path subclass, no config
   switch, no port.
7. Screenshots: only PNG/JPEG via `RasterImageDecoder`, cut by `PhotoUtils::sliceImageVertically()` into 2,000 px
   pictures (a part is 4,000 px).
8. Asset bytes: type via `BrowserFileSinksService::detectContentType()` (never the claimed type), name via
   `sanitizeFileName()`, stored only through the host's sink; a foreign SVG only as Core's `SvgSanitizer` copy
   (`BrowserFileSinksService::sanitizeUntrustedSvg()`, in `storeFile()` for every path: asset `svg` / `source`,
   snapshot `svg/`, logo). A name a site offers is shown escaped (`UnsafeNameCharacters`) inside the untrusted marks.
   Uploads: the operator's yes is bound to the files and the page's host (the page's scripts can read a chosen file
   at once); no question only when operator messages name every file and that host
   (`BrowserOriginRulesService::isHostNamedByOperator()`).
9. A download job's slice runs as the job's operator (`BrowserDownloadsService::runWorkerSlice()`, never as SYSTEM; an
   operator gone ends the job FAILED with `NO_OPERATOR_REASON`) and retries itself (60 s, 5 min, 15 min, then FAILED);
   it never rethrows, so its transport runs with `max_retries: 0`. A tool is offered only for what the renderer names in `features`:
   deploy the renderer image of the release before the PHP.
10. A download's lifecycle towards the conversation is ddd-agents': each run section in the worker is a background job
    (`browser.download`, reference = the download's id) with one end notification; the job's state changes only by
    conditional UPDATEs (`BrowserDownloadsService::changeJobState()`), so a slice never writes over a stop. Refused
    (sub-agent, synchronous drive) means STOPPED and resumable, never a worker run without a background job. The one
    exception: a page or site job by address that ddd-agents would admit runs in the worker from the start while its
    call waits the detach window (`BrowserDownloadMessage::$toolCallWindowEndsAt`); that run leaves the background job
    to the call, which starts it when the window ends (`BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS`).

## Refusals the model reads

| Reason | Next move |
|---|---|
| `SESSION_GONE` | navigate again (browserNavigate retries once with a fresh session itself); cause `podGone`: the pod that held it is gone |
| `STALE_REF` | new snapshot (interactive) |
| `FIELD_REFUSED` | password / payment field: stop, say so |
| `BLOCKED`, `BOT_CHALLENGE` | no retry, one attempt per site |
| HTTP 429 | `BUSY`: wait `Retry-After` (`BrowserSessionAnswer::isBusy()`: 429 or `BUSY`; with several pods: the class is full on every pod) |
| HTTP 502 / 504 | several pods: the pod that holds the session broke the connection (502) or did not answer in 240 s (504); `BrowserSessionAnswer::isForwardingFailure()`, a download waits like on a transport failure |
| HTTP 404 | the renderer has no session role: operator |
| `CONSENT_REQUIRED` with only `kind: dropped` | gone for good, no release: say so, ask nobody |
| any other reason | `BrowserAgentAnswersService::buildRefusalText()` has one sentence per reason |

Refs: `e12` or `f3e12` (`BrowserRendererContract::REF_PATTERN`). Files of a site go to `<web root>/<domain>` (web root `AI.Browser.downloads.rootFolder`, default `web`; `.agent/web` for a hidden system folder: [references/web-downloads.md](references/web-downloads.md) › Where the files land) under the
renderer's names (design-tokens.json next to logo.svg / logo.png; `logo-original.<ext>` = the very file `logo.png` was rendered from, in its served format, only when it is a larger still picture of the same aspect ratio, never a generic icon or animated GIF: renderer/README.md › `assets`). PHP waits 65 s per action; tool ceilings 80 / 140 s.

## Host checklist

Endpoints + token env (`AI.Browser.renderer`), `app:agent-browser:check-renderer` in the deploy, for several session pods the renderer's host duties (`renderer/README.md` › "Several session pods": headless Service, the required peer token plus a NetworkPolicy on 8081, the same caller tokens on every pod, a `preStop` sleep of 5 s, grace period ≥ drain + 30 s + preStop: 635), the two tables, `AI.Browser.sessions.enabled`,
the account rule (`BrowserAccessService::isInteractiveBrowsingAllowed()`: any account since 0.10.0, admins only before; a same-path override restricts it), file uploads (`AI.Browser.sessions.allowFileUploads`, `maxUploadBytes`; `browserClick` `upload`, a drive store with `AgentDriveFileContentReader`), PDF over HTTP (`AI.Browser.pageText.httpContentTypes`, poppler-utils in the image), the renderer's limits from its environment (`renderer/README.md` › Environment › Limits), the rights
(`BrowserAccountRights::USE_BROWSER` on the session and design packages and skills, `USE_WEB` on the page tool; mapped
by the host or ddd-agents' `AI.accountRights`), a `BrowserFileSink`,
skill binding by class (names as constants `Entities\Browser\BrowserAISkill::AGENT_WEB_BROWSER`, `AGENT_WEB_BROWSER_DESIGN`, `AGENT_WEB_PAGES`) `Agent.Web.Browser` → `AgentWebBrowserMCPPackage`, `Agent.Web.BrowserDesign` → `BrowserDesignMCPPackage`,
`Agent.Web.Pages` → `BrowserPagesMCPPackage` (listed in the web search skill's `subSkillNames` instead of `Web.PageView`),
cron `app:agent-browser:purge-sessions`, for downloads the three tables, the transport `agent_browser_downloads` (`max_retries: 0`) with a consumer, a sink with `findStoredFiles()` / `findFileStates()`, ddd-agents 1.0 (with ddd 4.0 and ddd-argus 2.0; before 0.46 a Composer `conflict`) with its transport `ai_background_jobs`, its worker and the reaper cron `app:agent:reap`, the schema diff's drop of `BrowserDownloads.reportedAt` only after the rollout, and the binding `Agent.Web.Downloads` → `AgentWebDownloadsMCPPackage`, `AgentWebPageSnapshotMCPPackage`, `AgentWebAssetsMCPPackage`, `AgentWebLogoMCPPackage`, the settings `AI.Browser.downloads.acceptClickDownloads` (false) / `maxDownloadBytes` (50 MiB) and `AI.Browser.files.maxFileBytes` (sent to the renderer), a sink that sets `BrowserStoredFile::$reference` (`drive/<id>`) for references in answers and the logo gallery ([references/web-downloads.md](references/web-downloads.md) › Host checklist), optionally the admin screen (README › "Admin": a controller using the trait, `access_control` on its path, the npm screens), optionally `AI.Browser.pageText.enabled` (README › "Page text"). Migration from ddd-browser 0.1.x: CHANGELOG 0.2.0.


## Symptom → where

| Symptom | Where |
|---|---|
| download tools not offered, a job stays RUNNING / STALLED / FAILED, `saveWebPage` / `saveWebSite` holds the turn for minutes, a file `TLS_INVALID` (certificate), files `locked` or `scanPending`, 409 on stop / resume | [references/web-downloads.md](references/web-downloads.md) › Troubleshooting |
| every forwarded request `SESSION_GONE (podGone)`, log `peer unreachable`, check row `the answering pod reaches x of y peers` | the peer token (`RENDER_PEER_TOKEN`, required in peer mode, the same on every pod) or the NetworkPolicy on the peer port 8081 between the session pods (right after a pod starts the check row can show until the next round); `RENDER_PEER_SERVICE` must name the headless Service (`renderer/README.md` › "Several session pods") |
| a session pod ended right after its start keeps taking sessions until the grace period ends; a transport error while scaling down | the renderer image predates the start-signal fix (the trap in `docker-entrypoint.sh`, `lib/early-signals.mjs`; image = package version); the Deployment lacks the `preStop` sleep (`renderer/README.md` › "Several session pods" › Host duties) |
| check red right after a rollout, `reaches x of y peers` | the row names each cause on its own line (`BrowserCheckRenderer::buildFailureLines()`; the contract line only for a contract that does not fit): `unreachable: <peer>` lists the peers that are not draining — draining ones are left out of both numbers (`reaches r of s live peers`) and named `draining (not counted)`, a note when nothing else fails; a renderer before 0.9.5 sends no lists, so a draining old pod still counts (README › "Renderer contract" › Deploy check). An answering pod that drains is asked again up to 3 times (`BrowserRendererService::probeHealthPreferringAServingPod()`); only draining answers → note, its contract is likely the previous release |
| `contract … does not serve this package`, a feature missing in `/healthz` | renderer image = package version; renderer first, PHP second (README › "Renderer contract") |
| `browserSavePageSnapshot`, `browserListAssets` / `browserSaveAssets`, `browserListPictures` or `browserFindLogo` not offered | the renderer's `/healthz` lacks `pageSnapshot` / `assetList` / `logoCandidates` / `pictureContext` (image older than the release), no file sink, or the package is not bound to `Agent.Web.Downloads` |
| `browserListPictures`, a place id (`a5#2`) or screenshot `marks` refused "renderer too old"; a `picture` answers `NOT_LISTED`; a save skips `MOVED`; a line ends in `?`; a hover or file name never counts as sure (no `alt confirms`); no picture although `picture` was asked | [references/web-tooling.md](references/web-tooling.md) › Pictures with their text: the renderer image lacks `pictureContext`; list the tab's page first (a navigation drops the list); the page swapped the picture and its listed file could not be fetched (list again); `?` = the pairing may be wrong (check with `picture: sheet`); a model without image input gets no picture; `alt confirms` needs the alt to name the same person (one-word names and alts with `and` never match) |
| ddd-agents' evaluation harness never runs the picture drift check of a case | [references/web-tooling.md](references/web-tooling.md) › Drift check of evaluation cases: needs a ddd-agents with `AgentEvalHarnessPackagesProvider` and a renderer with `pictureContext` |
| `browserListAssets` refuses `match` ("is no valid regex", "failed on this page"), a filtered list says "read the first n of m assets", a logo is not in the list | [references/web-tooling.md](references/web-tooling.md) › asset list: a broken regex with `\|` or `\\` is refused, a backtracking pattern ends in 400, the scan stops after 5 renderer pages or 30 s (narrow `kinds`); `match` reads path, file name, alt and region, never host, query, element id or class |
| answers name paths but no `drive/<id>`, `browserFindLogo` shows no gallery | the sink sets no `BrowserStoredFile::$reference` |
| a click download answers `CLICK_DOWNLOADS_OFF` | `AI.Browser.downloads.acceptClickDownloads` is false (default); sent when the session opens, so a new session is needed after the change |
| a click download answers `SIZE_UNWATCHABLE`, `/healthz` names `unavailableFeatures.clickDownloads` | the renderer has no writable downloads directory (`RENDER_DOWNLOADS_DIR`, else the temp directory): it refuses click downloads rather than write without a size cap (renderer/README.md › Click downloads) |
| `browserExportAssets` missing | `BrowserDesignAssetsMCPPackage` bound to `Agent.Web.BrowserDesign`, a file sink present |
| a host bound `agent.web.browserDesignAssets` by id and the tool vanished | renamed to `agent.web.browserDesign.assets` (`renames.json`); bind by class |
