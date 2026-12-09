# Knowledge check 0.10.3

Version: 0.10.3
Since: v0.10.2

## Changelog entries

- fix: `saveWebFile` sends the browser session's page as Referer for an address that page showed or linked (a `ref`, the page's own host, or a session result that showed it in full): a site with hotlink protection answered 403. Decision: PHP passes the page's address without fragment; the renderer sends it as Chrome does under its default policy `strict-origin-when-cross-origin` (full address on the same origin, only the origin to another host, none from https to http; `renderer/lib/referer.mjs`), so a check that lets a real visitor through lets the fetch through and no more of the address leaves than Chrome would let leave. Never cookies. The same rule for the renderer's own fetches: the click-navigated file (the Referer Chrome sent, else the page the click was on), logo pictures, assets, a popup's guarded repeat of its first request; every redirect hop computes the Referer again for its own address (a same-origin file that redirects to another host sends that host only the origin). `BrowserAgentSessionsService::findRefererPageUrlOfShownUrl()`, `BrowserDownloadParameters::$refererPageUrl` / `$refererSourceUrls`. — reference `web-downloads.md` › Referer of a saved file, `renderer/README.md` › Referer of fetched files — references/web-downloads.md › Referer of a saved file; renderer/README.md › Referer of fetched files
- fix: a click with `download: true` that ended on Google's ad vignette (`#google_vignette`) adds that the page can be opened again without the fragment (`browserNavigate` to the address, as page text; `BrowserAgentAnswersService::GOOGLE_VIGNETTE_TEXT`). Nothing clicks into an ad frame. — references/web-tooling.md › Click downloads (ad vignette, `GOOGLE_VIGNETTE_TEXT`, `GOOGLE_VIGNETTE_FRAGMENT`)
- fix: no refused or cancelled download is silent. Findings: the renderer's listener sees downloads to another host (direct link, redirect, new window) and reports one the size watch cancelled as `TOO_LARGE` with its address (new integration fixture: a 100 MiB `application/octet-stream` with `Content-Length` on another host, all three paths). A click stayed silent when the file's server answered after the 15 s wait: the click's answer had no download, and the download that began later came with the next action, whose answer PHP dropped unless it was a click. Now the renderer waits on while a main-frame navigation of the click has not answered (up to the `act` deadline less 10 s), the click does not wait for its navigation to commit (a slow file server turned it into `ACTION_TIMEOUT`), and `downloadWait` names `pendingUrl` (not answered) or `failedUrl` with `failure` (`BrowserClickDownloadWait`, `BrowserAgentAnswersService::PENDING_CLICK_NAVIGATION_TEXT`, `FAILED_CLICK_NAVIGATION_TEXT`); `browserNavigate`, `browserPressKey`, `browserType`, `browserSelectOption` and `browserScroll` name every download of their answer (`AgentWebBrowserMCPPackage::appendDownloadsNotSaved()`, `buildRefusedDownloadLine()`, `buildHeldDownloadLine()`). — reference `web-tooling.md` › Click downloads — references/web-tooling.md › Click downloads (`pendingUrl` / `failedUrl`, downloads named by every tool); renderer/README.md › A click that should download
- fix: a download whose background job ddd-agents refused states the refusal reason as a fact. A synchronous console chat (`app:ai-agent:chat`) has no worker run claim, ddd-agents refuses the detach with `SYNCHRONOUS_DRIVE`, and the answer said "the conversation refused another background job". The stored reason now carries the code (`not moved to the background: [SYNCHRONOUS_DRIVE] …`), the result says "background jobs are not available in this conversation" — one fact per refusal reason (`BrowserDownloadBackgroundJobsService::REFUSAL_FACTS`, `findRefusalCodeOfReason()`); a reason stored before keeps the general fact `REFUSED_REASON`. — reference `web-downloads.md` › Background jobs of ddd-agents — references/web-downloads.md › Background jobs of ddd-agents (refusal row, `REFUSAL_FACTS`)
- fix: `getWebDownload` `resume` (and the admin resume) of a job with nothing left — its only file failed, or every file is stored or failed — ends it DONE at once with its failures named, instead of a background job answering "running · files 1 of 1, 1 failed" (`BrowserDownloadsService::hasOpenWork()`, `finishJobWithoutOpenWork()`); after a started background job the answer reads the stored row (a worker may have ended it meanwhile). — references/web-downloads.md (tools table `getWebDownload`, Troubleshooting row `resume` without work)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentWebBrowserMCPPackage::HELD_DOWNLOAD_NOT_SAVED_TEXT` | src/Presentation/Mcp/Client/Browser/AgentWebBrowserMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebBrowserMCPPackage::appendDownloadsNotSaved()` | src/Presentation/Mcp/Client/Browser/AgentWebBrowserMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebBrowserMCPPackage::buildHeldDownloadLine()` | src/Presentation/Mcp/Client/Browser/AgentWebBrowserMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebBrowserMCPPackage::buildRefusedDownloadLine()` | src/Presentation/Mcp/Client/Browser/AgentWebBrowserMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::FAILED_CLICK_NAVIGATION_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::GOOGLE_VIGNETTE_FRAGMENT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::GOOGLE_VIGNETTE_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::PENDING_CLICK_NAVIGATION_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::removeFragment()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentSessionsService::BROWSER_SESSION_TOOL_NAME_PREFIX` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserAgentSessionsService::findRefererPageUrlOfShownUrl()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserClickDownloadWait::$failedUrl` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserClickDownloadWait.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserClickDownloadWait::$failure` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserClickDownloadWait.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserClickDownloadWait::$pendingUrl` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserClickDownloadWait.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadBackgroundJobsService::REFUSAL_CODE_PATTERN` | src/Domain/AI/Services/Browser/Agents/BackgroundJobs/BrowserDownloadBackgroundJobsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadBackgroundJobsService::REFUSAL_FACTS` | src/Domain/AI/Services/Browser/Agents/BackgroundJobs/BrowserDownloadBackgroundJobsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadBackgroundJobsService::findRefusalCodeOfReason()` | src/Domain/AI/Services/Browser/Agents/BackgroundJobs/BrowserDownloadBackgroundJobsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadParameters::$refererPageUrl` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadParameters.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadParameters::$refererSourceUrls` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadParameters.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadParameters::findRefererPageUrlOfSourceUrl()` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadParameters.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadsService::finishJobWithoutOpenWork()` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadsService::hasOpenWork()` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserOriginRulesService::isUrlShownInOneOfTexts()` | src/Domain/AI/Services/Browser/BrowserOriginRulesService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `638b596`, `49de3d5`, `9ab0823`, `82a6fbc` since v0.10.2 reviewed adversarially against the code and
  the standards (`ddd-standards`, `ddd-untrusted-input-specialist`); one renderer fix of this pass (below).
  `ddd-knowledge-check release --since v0.10.2`: 23 new symbols, 23 named, 0 left out, 0 not named. phpunit 246 tests;
  renderer `npm test` 126 of 126; image rebuilt with `--no-cache`, integration suite 29 of 29. Persistence
  untouched (only a new field in the JSON parameters of a download): no MariaDB / PostgreSQL run needed.
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — references
  `web-downloads.md` (Referer of a saved file, background-job refusal facts, resume without work, troubleshooting row)
  and `web-tooling.md` (click downloads: `pendingUrl` / `failedUrl`, the ad vignette, downloads named by every tool).
  The `description` already names click downloads, `saveWebFile`, `getWebDownload`, stuck download jobs and the
  renderer image: no change needed.
- References and READMEs updated: README (renderer contract `downloadWait`), renderer/README.md (Referer of fetched
  files incl. the per-hop rule of this pass, the longer click-download wait), CHANGELOG.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the old fact "the
  conversation refused another background job" is gone from code and docs (only the 0.10.x CHANGELOG history keeps
  it); `REFUSED_REASON` now reads as the general fallback. No other package links the changed sections.
- Review results:
  - Referer: cross-host gets the origin only, https→http none, no user info, no fragment, never cookies; only for an
    address the session showed or linked (a ref, the page's own host, a session result showing it in full). CR/LF
    cannot reach the header: the renderer builds the value from `new URL()` (the WHATWG parser drops tab, CR and LF);
    PHP only passes an `http(s)` string in JSON.
  - `pendingUrl` / `failedUrl` / refused-download addresses: `http(s)` only, cut to 2,048 characters, wrapped with
    `ToolResultUntrustedSegments::wrapSingleLine()`; `failure` only `[A-Za-z0-9_:.\- ]{1,120}`.
  - The longer wait stops at the `act` deadline less 10 s (`clickDownloadWaitMs()` with no configured cap);
    `noWaitAfter` only skips the commit wait of the click, the navigation still runs under the address guard and the
    settle step; nothing is left in a harmful state.
  - Refusal codes: `REFUSAL_FACTS` covers all seven `AgentBackgroundJobAdmission::REFUSAL_REASONS` of the installed
    ddd-agents 0.16.0 (the floor); a test walks the list; an unknown or missing code falls back to `REFUSED_REASON`.
  - Resume without work: agent path (`getWebDownload resume`) and admin path (`BrowserDownloadsService` resume) both
    call `finishJobWithoutOpenWork()` before any background job; a page's open files keep the page CAPTURED, so
    `hasOpenWork()` sees site jobs too; a lost race (job no longer RUNNING) falls through to the old path.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "saveWebFile of a PDF the page links answers HTTP 403 although the browser opens it" →
     `ddd-module-agent-browser-specialist` (saveWebFile, downloads) → references/web-downloads.md › Referer of a saved
     file (`findRefererPageUrlOfShownUrl()`, renderer image of the release).
  2. "In a console chat a saveWebSite download stops with 'not moved to the background' and resume says running 1 of
     1, 1 failed" → `ddd-module-agent-browser-specialist` (download job stuck / STALLED) → references/web-downloads.md
     › Background jobs of ddd-agents (`REFUSAL_FACTS`, `finishJobWithoutOpenWork()`).
  3. "browserClick with download: true on a slow download server answers ACTION_TIMEOUT or nothing, and the file shows
     up with the next action" → `ddd-module-agent-browser-specialist` (click downloads) → references/web-tooling.md ›
     Click downloads (`pendingUrl`, `PENDING_CLICK_NAVIGATION_TEXT`).

## Findings of this pass

1. Fixed (`fix(renderer):` commit `2db5d00`): `guardedFetch` / `guardedStream` sent the Referer computed for the first
   address on every redirect hop. A same-origin file (full page address as Referer) that redirected to a CDN sent the
   CDN the full page address, and an https→http redirect hop still carried it — more than Chrome lets leave. Each hop
   now recomputes it (`headersForHop()` in `renderer/lib/fetch.mjs`); test in `renderer/test/capture.test.mjs`;
   renderer/README.md, web-downloads.md and the CHANGELOG entry name the rule.
