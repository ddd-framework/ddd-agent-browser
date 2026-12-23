# mgamadeus/ddd-agent-browser

Browser sessions and website analysis for [mgamadeus/ddd](https://github.com/ddd-framework/ddd): an agent drives a real
browser (navigate, accessibility snapshot with refs, click, type, select, keys, scroll, screenshots, tabs), reads a
page's design (design tokens, computed styles with their CSS rules, assets), sees single pages as screenshots
(page tools on the renderer's stateless route) and reads pages as text for the agent's web research (over HTTP first,
in the browser when the text is thin). Formerly `mgamadeus/ddd-browser` (renamed in 0.2.0; migration in
CHANGELOG.md). Page audits (SEO, performance, tech) and
site crawls follow in later releases.

One repository, two artefacts released by one tag `vX.Y.Z`:

| Artefact | Source |
|---|---|
| Composer `mgamadeus/ddd-agent-browser` | `src/`, `config/`, `tests/` |
| npm `@mgamadeus/ddd-agent-browser` | `web/`: API client and admin screens (sessions, session log, renderer check) |
| Image `ghcr.io/ddd-framework/ddd-agent-browser-renderer:X.Y.Z` (private) | `renderer/`: real Chrome stable driven by Patchright, Xvfb |

The renderer is a separate service: it has internet, but no data and no secrets except its caller tokens. The
application never renders or executes foreign content itself.

## Install

1. `composer require mgamadeus/ddd-agent-browser` (with `mgamadeus/ddd-agents` 1.0 for the agent tools — this major needs mgamadeus/ddd 4.0, ddd-argus 2.0 and
   ddd-agents 1.0; versions before 0.46.0 are a Composer `conflict`).
2. Run the renderer (one deployment in role `stateless`, one in role `session` — or one in role `all`) and configure
   `config/app/AI/Browser/renderer.php` (`AI.Browser.renderer`; or the env variables it names):
   `AI_BROWSER_RENDERER_URL`, `AI_BROWSER_RENDERER_SESSION_URL`, `AI_BROWSER_RENDERER_TOKEN` (the
   token of this application's caller class), `AI_BROWSER_RENDERER_EXTRA_HEADERS` (a JSON object of headers for a
   gateway in front of the renderer, e.g. `{"X-Gateway-Token": "…"}`; sent with every call — sessions, page
   screenshots, file fetch, health probe — the package's own headers win; config key `extraHeaders`,
   `BrowserRendererService::getExtraHeaders()`). A host that keeps other env names overrides the `*Env` keys in its own
   copy of the file. The renderer's own security settings (Chrome sandbox, tokens as files, renderer caps, the optional
   egress proxy `egress-proxy/` with its image `ghcr.io/ddd-framework/ddd-agent-browser-egress-proxy`) are in
   `renderer/README.md` › "Security fences"; what a gVisor cluster has to confirm first is in `docs/b0-spike-runbook.md`.
3. `php bin/console app:agent-browser:check-renderer` in the deploy: exit 1 when a deployment is unreachable, not ready,
   speaks an incompatible contract, or the sessions deployment serves no session routes.
4. Tables (through the schema diff): `BrowserSessions`, `BrowserSessionEvents`.
5. Switch sessions on: `AI.Browser.sessions.enabled` (`config/app/AI/Browser/sessions.php`). Who may browse is the
   right `useBrowser` (item 8); `BrowserAccessService::isInteractiveBrowsingAllowed()` only needs an account (a host
   that wants admins only overrides it in a same-path subclass; up to 0.9.x it allowed admin accounts only).
   Further keys: `maxTypedTextCharacters` (200), `maxAnswerCharacters` (6000; a snapshot page is shortened to the
   renderer's `snapshotMaxChars`), `allowFileUploads` (false: `browserClick` `upload` fills a page's file chooser with
   files of the operator's drive, sent when a session opens), `maxUploadBytes` (10 MiB), `retentionDays` (90).
6. A file sink for exported assets and design token files: a service implementing
   `DDD\Domain\AI\Services\Browser\BrowserFileSink` (autoconfigured, tag `browser.file_sink`). It is the host's upload
   intake: type from the bytes, executable content refused, malware scan; the file lands in the workspace as
   untrusted with its origin. A foreign SVG reaches the sink only as Core's clean copy (`SvgSanitizer`, ddd ≥ 3.64;
   `BrowserFileSinksService::sanitizeUntrustedSvg()`: no scripts, handlers, foreign references or entities; one it
   refuses is not stored, with the reason); the PNG forms are painted by the renderer's browser, never by the server. Without it `browserExportAssets` refuses and design tokens are not saved as a file.
   Target convention: everything taken from one site goes to the folder `<web root>/<domain>` (`BrowserFileToStore::$targetFolder`;
   the web root is the setting `AI.Browser.downloads.rootFolder`, default `web`, e.g. `.agent/web` for a hidden system
   folder — the sink must then accept a folder segment with a leading dot)
   under the renderer's file names (`design-tokens.json`, `logo.svg`, `logo-on-dark.svg`, `logo.png`, `logo-original.<ext>`, `logo.<ext>`,
   `stylesheet-NN-<name>.css`, `screenshot-viewport.png`, `screenshot-page.jpg`, `font-<name>`), side by side: the token
   file names the logo files.
7. With ddd-agents: bind the skills by class in the host's `config/app/AI/skillPackages.php`, named by the constants
   of `DDD\Domain\AI\Entities\Browser\BrowserAISkill` (the literals work as well):
   ```php
   BrowserAISkill::AGENT_WEB_BROWSER => [AgentWebBrowserMCPPackage::class],
   BrowserAISkill::AGENT_WEB_BROWSER_DESIGN => [BrowserDesignMCPPackage::class], // a sub-skill of Agent.Web.Browser
   BrowserAISkill::AGENT_WEB_PAGES => [BrowserPagesMCPPackage::class],
   BrowserAISkill::AGENT_WEB_DOWNLOADS => [AgentWebDownloadsMCPPackage::class, AgentWebPageSnapshotMCPPackage::class,
       AgentWebAssetsMCPPackage::class, AgentWebLogoMCPPackage::class, AgentWebPicturesMCPPackage::class],
   ```
   The session save packages (snapshot, assets, logo, pictures) are offered only when the renderer names their feature in
   `/healthz` and a file sink is installed; binding them early is harmless.
   The session and design skills require the right `useBrowser`. `Agent.Web.Pages` (`BrowserAISkill::AGENT_WEB_PAGES`) is a
   sub-skill: add it to the `subSkillNames` of the host's web search skill, and drop ddd-agents' `Web.PageView` from
   it; see "Tool names").
8. Rights (`BrowserAccountRights`): the session and design packages require `useBrowser`, the page screenshot
   `useWeb`, each as `#[MCPRequiresAccountRights]` on the package and `requiredAccountRights` on its skill. ddd-agents
   0.3's default mapping (`AI.accountRights`) gives `useBrowser` to the superadmins and `useWeb` to every account that
   may talk to the agent; a host with its own rights model answers both names. Sessions need nothing beyond the right
   (a host that relied on the former admin-only rule restricts `useBrowser` to admins). Row rights of the browser's
   tables (sessions, their log, the download jobs, pages and files): an account reads only its own rows; who reads
   every row is `BrowserAccessService::isAccountReaderOfAllBrowserRows()`, beside ddd-agents its
   `AgentAccountRightsService::isAccountReaderOfAllAgentRows()` (named by `BrowserAccessService::AGENT_ACCOUNT_RIGHTS_SERVICE_CLASS`;
   a host's override of that predicate covers the browser rows too), without ddd-agents
   `Account::isAdminWithAccessToAllResources()`.
9. With sessions on: the tables `BrowserSessions` and `BrowserSessionEvents` and a daily cron for
   `app:agent-browser:purge-sessions` (`AI.Browser.sessions.retentionDays`, default 90). With sessions off, ddd-agents'
   (≥ 0.5.0) `app:agent:check-installation` does not require the two tables.
10. Optional, with ddd-agents ≥ 0.3.1: the page reader of the web research (see "Page text"), switched on by
    `AI.Browser.pageText.enabled`.
11. Optional: the admin screen (see "Admin").

## Admin

`DDD\Presentation\Api\Admin\Browser\BrowserSessionsControllerTrait` serves the operators' view of the browser, on
`BrowserSessionsAdminService`. The application mounts it with one controller of its own (path prefix, tag, access) and
restricts the path (`access_control`); the trait has no role check of its own:

```php
#[Route('/maintenance/browser')]
#[Tag(group: 'Maintenance', name: 'BrowserSessions', description: 'The agents\' browser sessions and the renderer')]
class AdminBrowserSessionsController extends AdminController
{
    use BrowserSessionsControllerTrait;

    // optional: an account predicate on top of access_control
    protected function throwForbiddenUnlessBrowserAccessAllowed(): void { /* throw new ForbiddenException(…) */ }
}
```

| Route | |
|---|---|
| `GET /sessions?status&conversationId&accountId&limit&offset` | sessions, newest first (default 50, at most 200), `hasMore`, `areSessionsEnabled`, `isConfigured` |
| `GET /sessions/{browserSessionId}` | one session (404: unknown or not readable under the row rights) |
| `GET /sessions/{browserSessionId}/events?limit` | its log, oldest first (default 500, at most 2000) |
| `POST /sessions/{browserSessionId}/close` (body `reason`, optional) | closes an open session: the renderer closes the context, the row ends `CLOSED`, the log entry `CLOSED` (tool `admin`) names the reason and what the renderer answered; 409 when no longer open |
| `GET /renderer` | the check of `app:agent-browser:check-renderer` per deployment, `isHealthy`, contract versions, `areSessionsEnabled` |

Every action first calls `throwForbiddenUnlessBrowserAccessAllowed()` (empty by default). Reads use the row rights of
`DBBrowserSession` (a reader of every browser row reads every session, any other account its own; see Rights). The screens are the npm package `@mgamadeus/ddd-agent-browser`
(same version, `web/README.md`): `createBrowserApi({ baseApi, apiPrefix: '/api/admin/maintenance/browser' })`,
`BrowserSessionsScreen` and `BrowserSessionDetailScreen` from `./screen`.

## Page text

`BrowserWebPageTextSourceService` is the `WebPageTextSource` of ddd-agents ≥ 0.3.1 (registered by its tag; the class
loads only when the port exists). While `AI.Browser.pageText.enabled` is true (`config/app/AI/Browser/pageText.php`,
default false), the agent's `getWebPageAsMarkdown` reads every page through it instead of the url-to-markdown endpoint;
ddd-agents keeps its own refusals first (search result pages, unresolvable or private hosts) and falls back to the
endpoint when the source throws.

| `render` | Behaviour |
|---|---|
| `auto` (default) | HTTP first; a page with fewer than `thinPageMinCharacters` (600) text characters, a bot challenge or no page at all is read again in the browser; the longer text wins |
| `always` | the browser first; HTTP when the renderer cannot run (no session endpoint, busy, a renderer fault) |
| `never` | HTTP only |

- **HTTP:** `GuardedHttpFetchService` (public addresses only, every redirect hop guarded, `httpMaxBytes`,
  `httpTimeoutSeconds`, the types of `httpContentTypes`: HTML / XHTML / plain text and `application/pdf`), the HTML
  parsed by `SafeXml::loadHtml()` and turned into markdown by `BrowserHtmlMarkdownService` (main region, headings,
  lists, links made absolute, tables, code; no scripts, navigation, footers, forms or pictures).
- **PDF:** read as text by ddd-agents' `AgentDocumentTextExtractionService` (kind from the bytes, poppler `pdftotext`
  as an `IsolatedProcess`, OCR for a scan; its settings `AI.documents`), a `## Page N` heading per page; up to
  `httpMaxDocumentBytes` (25 MiB; a longer PDF answers `TOO_LARGE`, a cut PDF cannot be read), never read again in the
  browser (`BrowserHttpPageRead::$isDocument`). Needs poppler-utils in the image that runs the agent; without
  ddd-agents' extraction the type is left out of the fetch.
- **Browser:** the session deployment of the renderer, no contract change: `navigate` without a session key opens a
  session, `snapshot` in mode `text` reads the main region (`browserCharactersPerPage`, 60,000, shortened to the
  renderer's `snapshotMaxChars`; at most `browserMaxPages` pages), `close` ends it. A deadline with less than
  `minimumBrowserSeconds` (20) left keeps the HTTP read. No session row is written and no consent is asked: the read sends nothing but the URL the
  web research was given.
- Each page names its reader in `WebPageMarkdown::$fetchedVia` (`http` or `browser`). Successful reads are cached
  for `cacheTtlSeconds` (3600; `noCache` reads again). The rights of the tool stay with ddd-agents
  (`getWebPageAsMarkdown`, `useWeb`).

## Agent tools

| Package (skill) | Tools |
|---|---|
| `agent.web.pages` (`Agent.Web.Pages`) | `getWebPageAsScreenshot` |
| `agent.web.browser` (`Agent.Web.Browser`) | `browserNavigate`, `browserSnapshot`, `browserClick`, `browserType`, `browserSelectOption`, `browserPressKey`, `browserScroll`, `browserScreenshot`, `browserTabs`, `browserClose` |
| `agent.web.browserDesign` (`Agent.Web.BrowserDesign`) | `browserExtractDesign`, `browserInspect` |
| `agent.web.browserDesign.assets` (`Agent.Web.BrowserDesign`, only beside a file sink) | `browserExportAssets` |
| `agent.web.downloads` (`Agent.Web.Downloads`, only beside a file sink and `pageCapture`) | `saveWebPage`, `saveWebSite`, `saveWebFile` (`url`, `urls`, a link's `ref`), `getWebDownload` (without `download`: the newest job) |
| `agent.web.downloads.snapshot` (`Agent.Web.Downloads`; feature `pageSnapshot`, a file sink) | `browserSavePageSnapshot` (`folder`, `maxMegabytes`) |
| `agent.web.downloads.assets` (`Agent.Web.Downloads`; feature `assetList`, a file sink) | `browserListAssets` (`kinds`, `match` regex over path, file name, alt and region, `regions`, `urls` relative\|full\|none, `cursor`, `limit`), `browserSaveAssets` (`ids` or `ref`, `form` source\|svg\|png, `folder`) |
| `agent.web.downloads.pictures` (`Agent.Web.Downloads`; feature `pictureContext`, a file sink) | `browserListPictures` (`kinds` image\|background\|svg, `match` regex over path, alt, region and the picture's text, `regions`, `ref`, `minSize` 48, `details` mail and phone, `picture` none\|sheet\|crop\|page with `ids`, `urls` name\|relative\|full\|none, `cursor`, `limit` 30 ≤ 60): one line per place (`a5`, `a5#2`) with `via` and `?`; `browserSaveAssets` takes these ids and `names` |
| `agent.web.downloads.logo` (`Agent.Web.Downloads` or `Agent.Web.BrowserDesign`; feature `logoCandidates`, a file sink) | `browserFindLogo` (`candidate` 1–5, `saveIfClear`, `ref`) |

`browserClick` takes `download: true` (and `folder`): a file the click downloads (feature `clickDownloads`, host
setting `AI.Browser.downloads.acceptClickDownloads`) is saved into the drive as a job; the answer names it, or the
renderer's refusal and its reason (`CLICK_DOWNLOADS_OFF`, `TOO_LARGE`, `BLOCKED`, …). The renderer waits for a download that starts
late (a waiting page, `RENDER_CLICK_DOWNLOAD_WAIT_MS`) and saves a PDF the click opened in the browser's viewer; when
nothing came, the answer says "No download started yet: the page shows a waiting page; the download may start later."
and names the file's address as page text when the page names one ("… save it with saveWebFile"). Every save answer starts with
`Download dl-<n>: done.` (or the job's state) and names each file with its drive reference (`drive/<id>`, when the
sink sets `BrowserStoredFile::$reference`; the path otherwise) and, for a picture, its pixel size. Snapshots name
links of the page's own site to files (pdf, zip, office, media) as full addresses
(`BrowserAgentAnswersService::expandFileLinks()`). `browserFindLogo` without `candidate` stores only the contact sheet
(`logo-candidates.png`) and shows it to the operator as ddd-agents' `ImageGallery` widget (one tile, numbered
candidates; only with a drive reference); its answer never claims a saved logo. With `saveIfClear: true` (bulk tasks) a clear best candidate (the renderer's decision `clear`, or the site's header logo as SVG with confidence of at least 0.5) is saved by the same call instead, without a contact sheet. A number the operator chooses after the session closed (idle time) is saved with `saveWebFile` and the candidate's address from the list, without a new navigation and ranking. `saveWebPage` (part `logo`) and
`browserExportAssets` pass the renderer's `UNSURE` skip on with the candidates and a platform note to use
`browserFindLogo`.

Every tool returns untrusted content (page strings inside untrusted marks) and is a READ for the platform
(`browserExportAssets` writes the workspace).

**Page tools** (`Agent.Web.Pages`): `getWebPageAsScreenshot` renders one public page on the stateless route and shows one
part of it (4,000 px as two pictures; the answer names the page height and the other parts; `device` desktop|mobile;
`noCache`). It needs no session, no consent and no staff account, and works with sessions switched off; it is
available while a stateless endpoint is configured (or while an application's subclass of the call says so, see
"Customising the renderer call"). A page that blocks scrolling is rendered again in an 8,000 px
window. Captures are cached in memory for ten minutes per URL and viewport.

While the picture budget of the conversation holds less than two parts, a part opened before the model wrote about the
previous one is rendered with a short reminder to describe the earlier part
(`AI.Browser.screenshots.requireDescriptionBeforeNextPart`, `config/app/AI/Browser/screenshots.php`, default `false`).
Set it to `true` to refuse that part instead ("Nothing was rendered: describe part N … first").

**Tool names** are global: `getWebPageAsScreenshot` has the name of ddd-agents' tool (package `agent.webPageScreenshot`,
skill `Web.PageView`) it replaces, which ddd-agents removes in 0.3.0. Until then both packages exist side by side; a
host binds only one of them (two loaded packages with one tool name answer "AMBIGUOUS"). There is no Composer
`conflict` for it: with ddd-agents 0.1.x the module is used together with it.

Session rules:

- **A URL the model writes** runs only when its host is a known host of the agent space (below), it stands in an
  operator message, is the bare start page of a host an operator message or a tool result names (`example.com` or
  `www.example.com`; `www.` is the same host), appeared in full in a tool result (`www.` or not), or is an address of a host an operator message names
  that the session's page linked or loaded (a result showed it as the page's own path, `→ /files/price.pdf`, while
  the session is on that host: `BrowserOriginRulesService::isUrlOfNamedHostSeenOnSessionPage()`); following a link by
  ref always runs (also `saveWebFile` with `ref`). Only the operator's question falls away; the address guard checks
  every hop. Anything else
  asks the operator through the ddd-agents owner consent; without an operator it is refused.
  The tool results read are those of the conversation and of its delegation children (up to
  `BrowserAgentSessionsService::MAX_DELEGATION_LEVELS_READ` levels, at most
  `BrowserAgentSessionsService::MAX_DELEGATION_CHILDREN_READ` children); the answer of a sub-agent tool (`delegate`,
  `check_delegations`, `message_sub_agent`: `BrowserAgentSessionsService::SUB_AGENT_ANSWER_TOOL_NAMES`) is a model's
  text, kept in `BrowserOriginTexts::$subAgentAnswerTexts`: a full address in it counts
  (`BrowserOriginTexts::getResultTextsWithSubAgentAnswers()`), a host it merely names does not.
- **Known hosts of an agent space** (host hook): an application names the hosts the space owns (its website, its
  listing pages) by overriding `BrowserOriginRulesService::findKnownHostsOfAgentSpace(AgentSpace $agentSpace): array`
  in its same-path subclass of the service; it returns hosts or addresses (`example.com`, `https://www.example.com/`),
  normalized by `BrowserOriginRulesService::normalizeKnownHosts()`. Every address of such a host on the default port
  runs without the question (`BrowserOriginRulesService::isUrlOfKnownHost()`, `BrowserOriginTexts::$knownHosts`).
  Default: none. **Security:** the origin rule is what keeps a model from sending what it read (a document, a customer
  record) to a site inside an address's path or query; on a known host that guard is off for every path. Return only
  hosts the space itself controls, never a host many parties publish on (a marketplace, a social network, a review or
  map platform): it would open every page of that platform, and any data put into the address, without the question.
  A bare start page named by a tool result carries no path or query, so it adds only the host a result named.
- **A typed text** runs only when it stands in an operator message (at most `AI.Browser.sessions.maxTypedTextCharacters`,
  lowered to the renderer's `limits.maxTypedChars` once an opening answer named it); anything else asks.
- **Submissions:** the renderer aborts every request that would send data (a non-GET navigation, typed text to
  another site) and answers `CONSENT_REQUIRED` with target, fields and values. After the operator's yes the tool
  repeats the same action once with the renderer's release token.
- **No credentials:** password and payment fields are refused in the renderer; no logins, no profile.
- **Uploads** only with `AI.Browser.sessions.allowFileUploads` (default off): `browserClick` `upload` takes files of
  the operator's drive by reference (`drive/812`) or path, read by the drive store under the call's rights (ddd-agents'
  `AgentDriveFileContentReader`, at most `maxUploadBytes`); the operator confirms the files and the page's host unless
  operator messages name every file and that host (`BrowserAgentSessionsService::uploadDriveFilesIntoSession()`,
  `BrowserOriginRulesService::isHostNamedByOperator()`); the bytes go to the renderer in parts (`upload`) and fill only
  the file chooser that click opens. Once chosen, the page's scripts can read a file and send it on without a form,
  so that yes is the control; a form's submission asks again (the file names count as typed text, best effort). Off, or a session opened before the switch, the answer says so and nothing is
  clicked; the click names the chooser's outcome (`BrowserSessionAnswer::$fileChooserOutcomes`,
  `BrowserFileChooserOutcomes` of `BrowserFileChooserOutcome`); the handed files and the consent are a
  `BrowserSessionUploads`.
- **SSRF:** a navigation target that is not a public http(s) host is refused before the call; the renderer checks
  every request and redirect hop again.
- Sessions and their log (navigations with redirects, typed texts, consent questions and releases, refusals, stored
  files) are kept in `BrowserSessions` / `BrowserSessionEvents` for the admin.

## Web downloads

`agent.web.downloads` (`Agent.Web.Downloads`: `saveWebPage`, `saveWebSite`, `saveWebFile`, `getWebDownload`) and the
session save packages (`browserSavePageSnapshot`, `browserSaveAssets`, `browserFindLogo`, a `browserClick` download)
store pages, sites and files into the host's file sink as download jobs (kinds `PAGE`, `SITE`, `FILES`, and
`SNAPSHOT` / `ASSETS` for files the session's renderer holds already: stored under their names, never replaced by an
older copy, no PHP manifest) (`BrowserDownload` with its pages and files; tables
`BrowserDownloads`, `BrowserDownloadPages`, `BrowserDownloadFiles`). Details: skill
`ddd-module-agent-browser-specialist`, `references/web-downloads.md`.

- A tool call works on its job for the detach window of ddd-agents' background jobs
  (`AI.backgroundJobs.detachWindowSeconds`, 30 s). Done within it: the answer carries the result. A page or site job
  by address that ddd-agents would move to the background runs in the worker from the start: the call queues the
  first worker run (marked with the end of its window, so the run starts no background job of its own) and only waits,
  so a page capture (up to 190 s) never holds the call beyond the window; at the window's end the call starts the
  background job. A file job, a save of the browser session's page and a call ddd-agents refuses (a sub-agent, a
  synchronous drive, an evaluation) work on the job in the call for the window, as before.
- Work left: the job becomes a background job of the conversation (`AgentBackgroundJob`, kind `browser.download`,
  reference = the id of the download), the answer says so, and the worker goes on in slices
  (`BrowserDownloadMessage` on the transport `agent_browser_downloads`, `max_retries: 0`). ddd-agents notifies the
  conversation once when the job ends: DONE as SUCCEEDED, FAILED, STALLED (no progress for
  `AI.Browser.downloads.stallTimeoutSeconds`, read by the background job's check) as FAILED, which wakes the
  conversation. After `AI.backgroundJobs.maxRunSeconds` the background job ends TIMED_OUT and the download is STOPPED
  (resumable).
- Where ddd-agents refuses the background job (a sub-agent, a synchronous drive, no stored conversation, too many
  jobs) the download stays STOPPED and the answer says it can be resumed.
- Stops: `getWebDownload` with `action: stop` (no notification), the admin's stop (notified without waking), and a
  stop, run cancel or deletion of the conversation (ddd-agents calls the provider's `cancel()`, which stops the
  download). A resume (`getWebDownload` `action: resume`, the admin's `/resume`) starts a new background job of the
  same download.

- A resume of a job saved from the browser session (`saveWebPage` without an address) is refused once that session has
  ended or shows another page; the answer says to save the page again. A job saved by address stays resumable.
- The daily `app:agent-browser:purge-sessions` marks a RUNNING job whose worker chain is gone (no slice, no running
  background job) STALLED once it is past `stallTimeoutSeconds`.
- Where it lands: `<web root>/<domain>` per site (`BrowserFileSinksService::buildWebFolder()`); the web root is
  `AI.Browser.downloads.rootFolder` (default `web`; a relative path of at most two segments of letters, digits, `.`,
  `-`, `_`, no `..`, no leading slash, a leading dot allowed, no trailing dot: `.agent/web` puts the downloads into a hidden system
  folder of the drive). It holds for the design tools' files too. An invalid value fails with the setting's name and
  the reason (`InternalErrorException`) wherever a site folder is built: the download tool call before a job exists,
  a design tool's store, a running page job's worker run (retried, then FAILED); so does a value that is no string
  (only a missing or empty setting is `web`). The host's sink must accept the folder: ddd-clouddrive's sink up to 0.14.2
  refuses a segment with a leading dot and falls back to `<web root>/<domain>` without the page subfolders.

Host: ddd-agents ≥ 0.46.0, the transport `agent_browser_downloads` with a consumer (kept running: a page or site save by
address waits its detach window for that worker, so a worker started cold turns every such save into a background
job), ddd-agents' transport
`ai_background_jobs` with its worker and the reaper cron (`app:agent:reap`) for the checks, the three tables. Upgrading
from 0.7.x: the schema diff drops the former column `BrowserDownloads.reportedAt` — apply that drop only after the
release is rolled out (the older code still maps it); a copied `config/app/AI/Browser/downloads.php` drops the key
`inlineBudgetSeconds` (the window is ddd-agents' `AI.backgroundJobs.detachWindowSeconds`).

## Customising the renderer call

The page tools' screenshot call is `DDD\Domain\AI\Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot`.
`BrowserRendererService` builds it with `newInstance()`, so an application's same-path subclass
(`App\Domain\AI\Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot extends` the package's class) replaces it
for every page tool — e.g. to take the screenshots from another screenshot service. No configuration switch: the
subclass is the override. Override only the hooks that differ:

| Hook | Default | Concern |
|---|---|---|
| `isRenderingAvailable(): bool` (public) | an endpoint can be built from the configured stateless deployment | whether the page tools are offered and render (`BrowserRendererService::isPageRenderingAvailable()`, `createPageScreenshotCall()`, `BrowserAgentPagesService::isPageRenderingAvailable()`); answer from the application's own configuration |
| `buildLoadEndpoint(?string $baseUrl): ?string` | `POST:` + base URL (`AI.Browser.renderer.endpoint`) + `/webPageRenderer/screenshot` | method-prefixed endpoint; a relative path (`POST:/service/v1.0/screenshot`) goes through the application's Argus routing, an absolute URL is called directly; null = not available |
| `isExternalCall(): bool` | true | true = external call (no application auth or tracking headers); false = internal call with the application's own Argus auth |
| `buildRequestHeaders(): array` | JSON + `X-Render-Token` + the gateway headers (`$this->extraHeaders`, `AI.Browser.renderer.extraHeaders`; the package's own headers win) | headers, e.g. the auth of the other service; an override that still calls the renderer behind a gateway keeps `+ $this->extraHeaders` (or calls the parent) |
| `buildRequestBody(): array` | `buildRendererBody()` (the camelCase body of the stateless route) | request body from `$url`, `$viewportWidth`, `$viewportHeight`, `$isMobile`, `$fullPage`, `$domTimeoutSeconds`, `$minWaitSeconds` |
| `findContentOfAnswer(mixed $callResponseData, ?ArgusApiOperation $apiOperation): ?string` | HTTP 200, `data.reason` OK, non-empty `data.content` | the base64 PNG of an answer; null = no image. `$callResponseData` is null when the call got no answer (`$apiOperation->rejectionReason` says why) |
| `findFailureReasonOfAnswer()` (static) | `data.reason` / `reason`, 429 → BUSY, else TIMEOUT / FETCH_FAILED | the reason of an answer without an image |
| `findFailureReasonOfTransportError()` (static) | TIMEOUT when the message says so, else FETCH_FAILED | the reason of a call that threw before any answer |
| `mapRendererResponse()` | content from `findContentOfAnswer()` + the renderer's page facts, else the reason | the whole mapping, only when the hooks above do not fit |

The static reason hooks are called on the loader's class (`static::` / `$loader::`), so a subclass's override is
reached. `handleLoadResponse()` keeps the package rule: content or a failure reason (FETCH_FAILED when none is named),
a failure is never cached.

**`#[ArgusLoad]` is not inherited** (PHP attributes are not). A subclass need not repeat it: `prepareCall()` gives a
subclass without its own attribute the package's cache (memory, ten minutes per URL and viewport — every part of a
page reuses one capture), the endpoint comes from `buildLoadEndpoint()`, the timeout from
`AI.Browser.renderer.screenshotTimeoutSeconds`. A subclass that declares `#[ArgusLoad]` keeps its own cache level and
lifetime.

Example: another screenshot service on the application's Argus routing with a snake_case API that answers
`{status: "success", content: "<base64>"}` (the suite's contract test runs such a class through the page tools; its
`buildRequestHeaders()` drops the renderer's token and gateway headers on purpose, the other service needs neither):

```php
namespace App\Domain\AI\Repo\Argus\Browser\Pages;

use DDD\Domain\AI\Entities\Browser\Pages\BrowserPageScreenshot;
use DDD\Domain\AI\Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot as PackageArgusBrowserPageScreenshot;
use DDD\Domain\Base\Repo\Argus\Utils\ArgusApiOperation;
use DDD\Infrastructure\Libs\Config;

class ArgusBrowserPageScreenshot extends PackageArgusBrowserPageScreenshot
{
    public function isRenderingAvailable(): bool
    {
        return $this->buildLoadEndpoint(null) !== null;
    }

    protected function buildLoadEndpoint(?string $baseUrl): ?string
    {
        $endpointPath = Config::get('Screenshots.endpointPath');   // the application's own configuration
        return is_string($endpointPath) && $endpointPath !== '' ? 'POST:' . $endpointPath : null;
    }

    protected function isExternalCall(): bool { return false; }

    protected function buildRequestHeaders(): array { return []; }

    protected function buildRequestBody(): array
    {
        return ['url' => (string)$this->url, 'responseType' => 'base64', 'viewport_width' => $this->viewportWidth,
            'viewport_height' => $this->viewportHeight, 'width' => $this->viewportWidth, 'height' => $this->viewportHeight,
            'density' => 1, 'type' => 'png', 'javascript_enabled' => true, 'redirect_enabled' => true,
            'dom_timeout' => $this->domTimeoutSeconds, 'min_wait' => $this->minWaitSeconds, 'is_mobile' => $this->isMobile,
            'force_full_page' => $this->fullPage, 'emulate_full_page' => true, 'wait_until' => 'networkidle0',
            'omit_background' => false];
    }

    protected function findContentOfAnswer(mixed $callResponseData, ?ArgusApiOperation $apiOperation): ?string
    {
        return ($callResponseData->status ?? null) === 'success' && is_string($callResponseData->content ?? null)
            ? $callResponseData->content : null;
    }

    public static function findFailureReasonOfAnswer(mixed $callResponseData, ?ArgusApiOperation $apiOperation = null): string
    {
        return ($callResponseData->error ?? null) === 'bot_challenge'
            ? BrowserPageScreenshot::REASON_BOT_CHALLENGE
            : parent::findFailureReasonOfAnswer($callResponseData, $apiOperation);
    }
}
```

What a subclass may return and leave empty:

- **Failure reasons** on `$failureReason`: map onto the package's vocabulary only — the `REASON_*` constants of
  `BrowserPageScreenshot` / `BrowserRendererContract`: `TIMEOUT`, `FETCH_FAILED`, `BLOCKED`, `BOT_CHALLENGE`,
  `UNRESOLVABLE`, `TOO_MANY_REDIRECTS`, `BUSY`, `UNSUPPORTED_TYPE`, `CAPABILITY_OFF` (each has its tool sentence). A
  subclass adds no reasons. Without content and without a reason the capture is `FETCH_FAILED`. A failure is never
  cached.
- **Optional page facts** a subclass may leave null: `finalUrl`, `title`, `pageHttpStatusCode`, `consentPlatform`,
  `consentAction`. The page height is always read from the image.
- **Stays with the package** whatever the subclass does: the refusal of a URL that is not public (before the call),
  the PNG check (an image that is not a PNG by its magic bytes is `UNSUPPORTED_TYPE` before Core's
  `RasterImageDecoder` sees it), the cut into parts, the tall-window retry, the picture budget and
  describe-before-next-part (switched by `AI.Browser.screenshots.requireDescriptionBeforeNextPart`), the tool and its skill, the memory cache per URL and viewport (`uniqueKey()`).

**Health.** With an application's call class, `BrowserRendererService::checkDeployments()` (and so
`app:agent-browser:check-renderer` and the admin `GET /renderer`) lists one more row, `pageScreenshots`: the call's
endpoint and the note "application call class …, not probed" — no request is sent, and it is no fault (a fault only
when the class says it is not available). Without a renderer the check passes on that row; configured renderer
deployments are still probed (sessions use them). A host that wants a real probe overrides
`BrowserRendererService::checkPageScreenshotCall()` in its same-path subclass of the service.

## Renderer contract

- **Stateless route:** `POST /webPageRenderer/screenshot` under `X-Render-Token` (roles `stateless` and `all`), camelCase
  body `{url, device, viewportWidth, viewportHeight, fullPage, maxPageHeight?, format, quality?, density, waitUntil,
  minWaitSeconds, domTimeoutSeconds, javascriptEnabled, redirectEnabled, maxRedirectHops?, omitBackground,
  cookieBanners?, waitForSelector?}` → `{status: 200, data: {reason, content (base64), format, finalUrl, title,
  statusCode, width, height, truncated, engine, consent}}`. PHP: `ArgusBrowserPageScreenshot`; a reason other than `OK`
  (BLOCKED, UNRESOLVABLE, TIMEOUT, FETCH_FAILED, BOT_CHALLENGE, …) and 429 (`BUSY`) become the tool's failure sentence.
  PHP waits `AI.Browser.renderer.screenshotTimeoutSeconds` (40). Optional fields (sent only when set, a renderer
  before them ignores them): `readWindowValue`, `readWindowValueTimeoutMs`, `readWindowValueMaxBytes` (feature
  `windowValue`: answer `windowValue {name, reason, json, bytes, waitedMs}` and `viewport {innerWidth, innerHeight,
  clientWidth, devicePixelRatio}`; reasons `WINDOW_VALUE_NOT_SET`, `WINDOW_VALUE_TOO_LARGE`,
  `WINDOW_VALUE_NOT_SERIALIZABLE`, `WINDOW_VALUE_TIMEOUT`) and `ownPageToken` (feature `ownPageHosts`; refusal
  `OWN_PAGE_REFUSED`). Exact JSON: renderer/README.md › "Screenshot"; the PHP side: "Own pages on non-public hosts"
  below.

### Own pages on non-public hosts (window value and image of one load)

A host's backend renders its OWN page — a draft preview, also on an internal name — reads a measurement the page writes
into a window property and gets the full-page image of the same load:

```php
$browserOwnPageRenderRequest = new BrowserOwnPageRenderRequest();
$browserOwnPageRenderRequest->url = 'https://preview.example.internal/drafts/42';
$browserOwnPageRenderRequest->viewportWidth = 1440;          // window.innerWidth of the page (desktop, density 1)
$browserOwnPageRenderRequest->readWindowValue = 'pageMetrics';   // a property NAME, never code
$pageScreenshot = $browserRendererService->renderOwnPage($browserOwnPageRenderRequest);
$pageMetrics = $pageScreenshot->getWindowValue();            // third-party data: validate before use
// $pageScreenshot->content (base64 PNG), ->windowValueReason, ->viewportInnerWidth, ->devicePixelRatio, ->failureReason
```

- `BrowserRendererService::renderOwnPage(BrowserOwnPageRenderRequest)` → `BrowserPageScreenshot` with
  `windowValueJson`, `windowValueReason`, `viewportInnerWidth`, `devicePixelRatio`, `getWindowValue()` (decoded, depth
  `BrowserPageScreenshot::WINDOW_VALUE_MAX_DEPTH`). Never cached. The page reason stays `OK` with the image when the value
  is missing: `windowValueReason` names why. Failure reasons before any call: `INVALID_OPTION` (no http(s) URL, a name
  that fails `BrowserRendererContract::isValidWindowValueName()`, a viewport outside 320–1920 px; `BrowserOwnPageRenderRequest::findInvalidOptionMessage()`), `CAPABILITY_OFF`,
  `BLOCKED` (a non-public host not on the list), `FEATURE_UNAVAILABLE` (`BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE`:
  the stateless renderer does not name `windowValue` or `ownPageHosts`, `BrowserRendererService::getStatelessFeatures()` /
  `hasStatelessFeature()`, probed like the session features).
- **Non-public hosts, backend path only:** the setting `AI.Browser.renderer.backendAllowedPrivateHosts`
  (`config/app/AI/Browser/renderer.php`, default `[]`; exact host names or IP literals with an optional port:
  `host` is reached on 80 and 443, `host:port` / `[ipv6]:port` on that port alone, the URL's port must match; IP
  literals compare in their canonical form; a wildcard, a scheme, a path or an invalid port is left out;
  `BrowserRendererService::getBackendAllowedPrivateHosts()`, `isBackendAllowedPrivateHost()`,
  `BrowserRendererService::BACKEND_ALLOWED_PRIVATE_HOST_DEFAULT_PORTS`). Only
  `renderOwnPage()` honours it: it signs an own-page token (`JWTPayload` purpose
  `BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE`, claim `url`, `BrowserRendererContract::OWN_PAGE_TOKEN_SECONDS`;
  the protected `createOwnPageToken()`) and sends it as `ownPageToken`. Sessions, the page tools, downloads and every
  URL of a conversation, a tool argument or a model keep refusing the host (`isPublicHttpUrl()` is unchanged). Never
  pass such a URL to `renderOwnPage()`.
- **The renderer side** (renderer/README.md › "Screenshot" › Own pages): the deployment lists the same hosts (and
  ports) in `RENDER_OWN_PAGE_HOSTS` and holds the purpose's derived key in `RENDER_OWN_PAGE_TOKEN_KEY_FILE` (64 hex characters:
  HMAC-SHA256 of `ddd-jwt-purpose:agentbrowser.own-page` keyed with the backend's `APP_SECURITY_JWT_SIGNING_KEY`; it
  verifies this purpose only and cannot sign anything else of the backend). The renderer pins the host's addresses at
  the start of the render, refuses loopback and link-local ones, keeps the main document on the host and checks every
  connection's address.
- **Network rule:** the stateless renderer pods must reach the host's address and port (a NetworkPolicy egress rule to
  that address, e.g. the preview service's ClusterIP or pod range and port; the default policy lets out only public
  ranges on 80 / 443). The renderer opens own pages only with `RENDER_ROLE=stateless` behind the egress proxy (else it
  does not start): every other host and port, WebSockets included, goes through the proxy, and only the granted host on
  its ports is reached directly (renderer/README.md › "Screenshot" › Own pages).
- **Deploy order:** the renderer image first (it names `windowValue` / `ownPageHosts` in `/healthz`), then the PHP
  release; until the renderer names the features `renderOwnPage()` answers `FEATURE_UNAVAILABLE`.
- Members: `BrowserPageScreenshot::$windowValueJson`, `BrowserPageScreenshot::$windowValueReason`,
  `BrowserPageScreenshot::$viewportInnerWidth`, `BrowserPageScreenshot::$devicePixelRatio`,
  `BrowserPageScreenshot::getWindowValue()`; the call's optional fields `ArgusBrowserPageScreenshot::$maxPageHeight`,
  `ArgusBrowserPageScreenshot::$readWindowValue`, `ArgusBrowserPageScreenshot::$readWindowValueTimeoutMilliseconds`,
  `ArgusBrowserPageScreenshot::$readWindowValueMaxBytes`, the token through `ArgusBrowserPageScreenshot::setOwnPageToken()`
  / `ArgusBrowserPageScreenshot::hasOwnPageToken()` (set only by `renderOwnPage()`); contract
  `BrowserRendererContract::FEATURE_WINDOW_VALUE`, `BrowserRendererContract::FEATURE_OWN_PAGE_HOSTS`,
  `BrowserRendererContract::WINDOW_VALUE_NAME_PATTERN`, `BrowserRendererContract::WINDOW_VALUE_NAME_MAX_LENGTH`,
  `BrowserRendererContract::RESERVED_WINDOW_VALUE_NAMES`, `BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SET`,
  `BrowserRendererContract::REASON_WINDOW_VALUE_TOO_LARGE`, `BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SERIALIZABLE`,
  `BrowserRendererContract::REASON_WINDOW_VALUE_TIMEOUT`, `BrowserRendererContract::REASON_OWN_PAGE_REFUSED`; service
  `BrowserRendererService::hasStatelessFeature()`, `BrowserRendererService::isBackendAllowedPrivateHost()`, the settings'
  names `BrowserRendererService::SETTING_BACKEND_ALLOWED_PRIVATE_HOSTS`, `BrowserRendererService::SETTING_OWN_PAGE_TIMEOUT_SECONDS`
  and `BrowserRendererService::DEFAULT_OWN_PAGE_TIMEOUT_SECONDS`.
- `AI.Browser.renderer.ownPageTimeoutSeconds` (90): how long PHP waits for one render. A page up to
  `maxPageHeight` (null = 20,000 px; a 10,000 px page is one capture at 1x) is captured whole.

Contract version = the package version; `BrowserRendererContract::CONTRACT_VERSION` (PHP) and
`renderer/package.json` "version" (the release workflow writes the tag's version into it before the image build). The
PHP side needs at least `BrowserRendererContract::MINIMUM_CONTRACT_VERSION`, of a major from the minimum's up to its own
(a renderer of an older major keeps working while the release still speaks its protocol; a newer major is refused). Within a major the
contract only grows: the renderer is deployed first, then the PHP release that reads a new field.

- **Health:** `GET /healthz` (no auth): 200 `{status: "ok", contractVersion, chromeVersion, role}` or 503
  `{status: "starting", contractVersion, role}`. `contractVersion` is the full release tag (e.g. `0.2.0`). A session
  role adds `pod {incarnation}` (16 hex, new at every process start), `caps {<class>: n}`, `draining` and
  `peerService` (null on a single pod), with peers also `peers {seen, reachable, checkedAt, drainingPeers,
  unreachablePeers}` (the two lists since 0.9.5). With peers it answers 200 once Chrome runs and the first peer round
  has ended (whatever it found); a lost peer never changes it, and it stays 200 while the pod drains. PHP reads
  `podIncarnation`, `isDraining`, `peersSeen`, `peersReachable` into `BrowserRendererHealth` and the two lists into
  `BrowserRendererHealth::$drainingPeers` and `BrowserRendererHealth::$unreachablePeers` as names
  (`ArgusBrowserRendererHealth::readPeerNames()`: `<incarnation> (<address>, ended)`, `<incarnation> (<address>,
  <code>)`); null when missing, and a missing list means no draining peer. `seen` counts the addresses the
  pod's last round asked, `reachable` those that answered validly (draining ones included), `drainingPeers` the peers
  that answered `draining` or `closing` or stopped answering after they had (a pod that ended after its drain:
  `ended`), `unreachablePeers` every other address that did not answer (`incarnation` when known, the error `code`).
- **Deploy check** (`app:agent-browser:check-renderer`, `BrowserRendererService::checkDeployment()`): every cause is a
  problem of its own, and the closing lines (`BrowserCheckRenderer::buildFailureLines()`) list each one with its
  deployment — the contract line only for a contract that does not fit (`BrowserRendererDeploymentCheck::hasContractMismatch()`),
  with the answering pod's version and the range this package needs:

  | Cause | Problem |
  |---|---|
  | nothing answered | `no answer (<reason>)` |
  | not ready | `not ready (HTTP <code>, status <status>)` |
  | contract | `contract <version> of the answering pod does not serve this package (package <x> needs <min> or newer within the major)` |
  | role | `role <role> answers no session routes (needs RENDER_ROLE=session or all)` |
  | peers | `the answering pod reaches r of s live peers; unreachable: <incarnation> (<address>, <code>), … (NetworkPolicy or token on the peer port, or a pod is starting); draining (not counted): …` — r and s leave the draining peers out (`BrowserRendererHealth::countLivePeersReachable()`, `BrowserRendererHealth::countLivePeersSeen()`, `BrowserRendererHealth::missesPeers()`, `BrowserRendererHealth::countUnreachablePeers()`); a renderer before 0.9.5 sends no lists: `reaches r of s peers (…)` with `seen - reachable` unreachable |

  Draining peers are no problem: the row is OK with the note `reaches r of s live peers; draining (not counted): …`
  (`BrowserRendererHealth::hasDrainingPeers()`, `BrowserRendererDeploymentCheck::$note`, appended by
  `BrowserRendererDeploymentCheck::addNote()`). Through the service a random
  pod answers, so the command names the answering pod; a pod that drains (a rollout: likely the previous release) is
  asked again, up to `BrowserRendererService::MAX_HEALTH_PROBES_FOR_A_SERVING_POD` (3) times
  (`probeHealthPreferringAServingPod()`), and the first answer of a serving pod counts. When only draining pods answer,
  the row notes it, and a contract problem from them adds `the pod drains: likely the previous release, run again
  after the rollout`. The command compares the contract version by semver compatibility, not by string: a major from the minimum's up to the package's own, core version at least
  `MINIMUM_CONTRACT_VERSION`, a pre-release suffix allowed. The release workflow checks that `CONTRACT_VERSION` is the
  core of the release tag.
- **Role:** env `RENDER_ROLE=stateless|session|all` (default `stateless`). Session routes exist only in `session` and
  `all`; outside its role the renderer answers 404 (the check command says so).
- **Caller classes:** the renderer's env `RENDER_TOKENS_<CLASS>` defines a class (e.g. `SHOP_PROD` → caller class
  `shop-prod`) with its own limits; a full class answers 429 with `Retry-After` (the tools say "busy, retry in n s",
  never retry blindly). PHP sends `X-Render-Token` (the host's token of its caller class) and, on every call, the
  gateway headers of `AI.Browser.renderer.extraHeaders` / `AI_BROWSER_RENDERER_EXTRA_HEADERS` (the renderer itself
  does not read them; a gateway in front of it does).
- **Session routes:** `POST` JSON under `X-Render-Token`, at
  `/browser/session/{open,navigate,snapshot,act,screenshot,tabs,analyse,log,close}`.
  - Envelope: every page outcome is HTTP 200 `{status: 200, data: {reason, …}}`; a renderer fault is
    `{status, error}` with that HTTP status.
  - Every body carries `sessionKey` and an optional `tab` (`t1`, default the active tab). The key has the form
    `<incarnation>.<secret>` (`^[0-9a-f]{16}\.[0-9a-f]{32}$`, 49 characters): the incarnation names the pod that holds
    the session, the 128-bit secret makes it unguessable. PHP keeps it as opaque text (up to 128 characters) and never
    parses it. `navigate` without `sessionKey` opens a session and returns its key. A key of another caller class, a
    closed or an expired session answers `reason: SESSION_GONE` with `cause` (idle, maxAge, closed, transferLimit,
    shutdown, unknown, `podGone`). `podGone`: the pod that held the session is gone (a deleted or crashed pod, an
    incarnation no pod knows); navigate again. A key of up to 64 characters that does not fit the form is
    `SESSION_GONE` with `unknown` (not 400); no string or a longer one is 400.
  - Several session pods behind one service (`RENDER_PEER_SERVICE`, renderer/README.md › "Several session pods"): any
    pod answers and forwards a request to the pod that holds the session, a create goes to a pod with room. Two more
    faults of the session routes: 502 (the holding pod closed the connection before answering, or refused the peer
    token) and 504 (the holding pod did not answer within 240 s; the session counts as alive). A full class on every pod
    answers 429 `all sessions of this caller are open on every pod; close one or retry later` with `Retry-After: 60`;
    PHP treats it as busy (`BrowserSessionAnswer::isBusy()`: HTTP 429 or `BUSY`), and 502 / 504 like a transport
    failure (`BrowserSessionAnswer::isForwardingFailure()`: a download page stays PENDING and the job waits).
  - Refs: `e12`, or with a frame prefix `f3e12` (`BrowserRendererContract::REF_PATTERN`, checked before the call).
  - `navigate` `{url, tab?, newTab?, cookieBanners?}` → `{sessionKey, tab, finalUrl, statusCode, title, redirects[],
    consent: {cmp, action}, challengeVendor?, snapshot: {mode: "outline", text, …}}`
  - `snapshot` `{mode: outline|interactive|text, ref?, find?, cursor?, maxChars? (6000)}` → `{text, nextCursor|null,
    items}`; a ref of an older snapshot → `STALE_REF`.
  - `act` `{action: click|type|select|press|scroll, ref, text?, submit?, values?, key?, direction?, releaseToken?, expectDownload?}` →
    `{url, title, navigated, changed (≤ 1,500 characters), newTabs[], dialogs[], released[], releaseUsed (when a
    releaseToken was sent), submissions[], overlay?, frameUrls?, downloadWait?}`. `overlay {kind: iframe|layer, tag, id}` (click, renderer
    0.10.1 and newer): the click made a layer appear that covers the viewport (an ad interstitial, a modal); an older
    renderer sends none and PHP falls back to the URL (a fragment-only change such as `#google_vignette`).
    `expectDownload` (click, renderer 0.10.2 and newer; `browserClick` with `download: true` sends it
    (`BrowserSessionRequest::$expectDownload`)): the renderer waits for a download that starts late (a waiting page)
    and takes a file the click's navigation answered (a PDF the browser shows) as the download; the answer carries
    `downloadWait {state: download|fileResponse|none, waitedMs, waitingPage, fileUrl, pendingUrl?, failedUrl?,
    failure?}` (`BrowserSessionAnswer::$clickDownloadWait`, `BrowserClickDownloadWait`; renderer 0.10.3 and newer: the
    wait goes on while a navigation of the click has not answered, `pendingUrl` names one that still had not,
    `failedUrl` / `failure` one whose request failed) and `frameUrls[]` (frames the action
    loaded, `BrowserSessionAnswer::$frameUrls`; `buildActText()` names them as page text). An older renderer ignores
    the field and sends neither.
  - `CONSENT_REQUIRED`: `submissions[{kind, method, target (origin + path), url, resourceType, frame, fields[{name,
    value, typed}], typed[], releaseToken, expiresAt}]`. `kind: submission` is releasable: PHP asks the operator and,
    after the yes, repeats the same act with `releaseToken`, which lets exactly one matching request through, once
    (method + origin + path + hash of the field names and typed values; 15 minutes, this session only). `kind:
    dropped` (a script request carrying typed text to another site, `releaseToken: null`) is gone for good: the tool
    says so and asks nobody.
  - Reasons: `OK`, `SESSION_GONE`, `STALE_REF`, `BLOCKED`, `UNRESOLVABLE`, `TOO_MANY_REDIRECTS`, `TIMEOUT`,
    `FETCH_FAILED`, `BOT_CHALLENGE` (`challengeVendor`), `CONSENT_REQUIRED`, `FIELD_REFUSED`, `NOT_A_FIELD`,
    `INVALID_OPTION`, `RELEASE_INVALID`, `ACTION_FAILED`, `ACTION_TIMEOUT`, `TAB_LIMIT`, `NO_SUCH_TAB`, `LIMIT_REACHED`,
    `OUT_OF_RANGE`, `NO_PAGE`, `UNSUPPORTED_FRAME`, `BUSY`; each becomes a tool sentence with the next move
    (`BrowserAgentAnswersService::buildRefusalText()`).
  - Deadlines in the renderer: navigate 45 s, analyse 60 s, others 30–40 s; idle close and maximum age of a session
    are `RENDER_SESSION_IDLE_SECONDS` (300) and `RENDER_SESSION_MAX_SECONDS` (1800), the answer's `limits` carry the
    values in force. PHP waits up to
    `AI.Browser.renderer.sessionActionTimeoutSeconds` (65); the tools' execution ceilings are above that (80 s, 140 s for
    a tool that may call twice).
  - `screenshot` `{target: viewport|element|fullPage, ref?, fromY?, height?, format?, quality?}` → `{content (base64),
    format, width, height, truncated}`. PHP cuts the parts (4,000 px as two pictures) and decodes the image through
    Core's `RasterImageDecoder` (PNG/JPEG only).
  - `tabs` `{action: list|open|select|close, tab?, url?}` → `{tabs[{tab, url, title, active}]}`
  - `analyse` `{name: design|inspect|assets, ref?, properties?, kinds?}`:
    - `design` → `{tokens, summary (markdown ≤ 5,000)}`. `tokens` is passed through unchanged and stored as
      `web/<domain>/design-tokens.json`: `palette {primary, accent, text, textMuted, surface, background, border,
      link}`, `paletteDetails`, `chart[]`, `contrast[]`, `typography.h1|h2|h3|body|button {family, stack, category,
      fallback, …}`, `fonts[]`, `scales.radius|shadow|spacing [{value, count}]`, `components`, `logo {file: "logo.png",
      svgFile, onDarkFile, …}`, `customProperties {total, top[]}`, `source {url, title, fetchedAt, viewport}`.
    - `inspect` → `{element, styles, box, rules[], summary}` (main frame only).
    - `assets` (`kinds`: stylesheets, logo, screenshots, fonts) → `{files[{kind, name, mimeType, sourceUrl, size,
      content (base64)}], skipped[], note}`. Names: `logo.svg` (sanitized), `logo-on-dark.svg`, `logo.png`, `logo-original.<ext>`
      (the very file `logo.png` was rendered from, in its served format, only when it is a larger still picture of
      the same aspect ratio, at most 2 MB), `logo.<ext>` (the declared logo when no logo element is on the page),
      `stylesheet-NN-<name>.css`, `screenshot-viewport.png`, `screenshot-page.jpg`, `font-<name>`. The host's file
      sink stores them under these names next to `design-tokens.json`; the type is read from the bytes (the
      `mimeType` is a hint), an SVG is only ever a stored file.
  - There is no `/browser/fetch` route: asset bytes come only through `analyse assets`.
  - `log` `{since?}` → `{events[{seq, time, type, …}], nextSeq}`
  - `close` → `{reason: "CLOSED"}`

- **Web tooling routes (renderer first; the PHP tools follow).** The renderer image of the next release adds these
  session routes and fields; each is gated by a `features` entry of `/healthz`, so PHP offers a tool only when the
  answering renderer names it. Exact request and answer JSON: renderer/README.md › "Capture store", "Page snapshot",
  "Assets", "Logo", "Click downloads".

  | Feature | Route / field | Request | Answer (without bytes; bytes via `files`) |
  |---|---|---|---|
  | `pageSnapshot` | `POST /browser/session/pageSnapshot` | `{sessionKey, tab?, maxBytes?}` | `{captureId, page, files[{fileId, path, role, mimeType, size, sha256, sourceUrl, status, held}], skipped[{path, role, sourceUrl, mimeType, size, status, reason: cap\|notBuffered}], heldBytes, capBytes}`; `path` is the file's path in the snapshot folder (`index.html`, `screenshot.png`, `css/…`, `img/…`, `svg/svg-001.svg`, `manifest.json`) |
  | `assetList` | `POST /browser/session/assets` | `{sessionKey, tab?, kinds?[], cursor?, limit?}` | `{assets[{id, kind, region, url, mime, size, status, width, height, naturalWidth, naturalHeight, alt, selector, pseudo, ref, buffered, uses, largestUrl?}], total, nextCursor, counts}` |
  | `assetList` | `POST /browser/session/saveAssets` | `{sessionKey, tab?, ids?[] \| ref?, form: source\|svg\|png, maxFileBytes?}` | `{captureId, files[{fileId, assetId, ref, form, name, mimeType, sourceUrl, selector, size, sha256, width, height, held}], skipped[{assetId, ref, form, reason, message}]}` |
  | `assetList` | `snapshot` mode `text` | — | a picture's line carries its id: `![alt] [asset=a3]` |
  | `pictureContext` | `POST /browser/session/pictures` | `{sessionKey, tab?, kinds?[] (image, background, svg), minSize? (0–2000, default 48), ref?}` | `{pictures[{id (a5, a5#2), kind, region, url, mime, size, status, width, height, naturalWidth, naturalHeight, alt, ref, buffered, uses, largestUrl?, box, context{section, heading, caption, text, price, was, before, after, legend, hidden, link, linkLabel, mail, phone}, via, weak, attributes, layers, layerIds?, offScreen}], noPictureCards[{box, context}], total, notRead{belowMinSize, collapsed, iframes, notListed, pageGrew?{fromHeight, toHeight}, coveredBy?{kind, tag, id}}, pageHeight, readMs}` (deadline `RENDER_DEADLINE_PICTURES_MS`, read budget `RENDER_PICTURES_BUDGET_MS`) |
  | `pictureContext` | `POST /browser/session/markPictures` | `{sessionKey, tab?, ids[] (1–60), picture: sheet\|crop\|page}` | `{picture{mode, content (JPEG base64), format, width, height, …}, marked[], notMarked[{id, why: offScreen\|noRoom\|covered}], unknown[], skipped?, markMs}`; `NOT_LISTED` without a `pictures` list of the tab's page |
  | `pictureContext` | `screenshot` | `marks?[]` (picture ids or refs, not with `target: element`) | a 640 px JPEG with a frame and label on each; `marked[]`, `unmarked[]` |
  | `pictureContext` | `saveAssets` | `ids[]` may name places (`a5#2`) | the live address of the place is checked against the listed file; on a mismatch the listed file is fetched (buffer or guarded fetch, largest srcset first), else skipped `MOVED` |
  | `logoCandidates` | `POST /browser/session/logo` | `{sessionKey, tab?, ref?, candidate? (1–5), maxFileBytes?}` | `{candidates[{candidate, key, source, type, url, selector, pseudo, width, height, alt, score, confidence, declaredAs, reasons[]}], decision: clear\|unsure\|none, margin, chosen, captureId, files[…], skipped[]}`: without `candidate` `logo-candidates.png`, with it the candidate's logo files |
  | `clickDownloads` | `open` / `navigate` without key | `acceptClickDownloads` (false), `maxDownloadBytes?` | `act` and `navigate` answer `downloads[{tab, state: stored\|refused, captureId?, fileId?, name?, size?, sha256?, url, suggestedFilename, reason?, message?}]` |
  | `requestCaps` | `analyse` `assets` / `capture`, `logo`, `saveAssets` | `maxFileBytes?` | capped by the renderer's `RENDER_ASSET_MAX_FILE_BYTES`; `/healthz` and the session's `limits` name `assetMaxFileBytes`, `captureStoreBytes`, `maxTypedChars`, `downloadMaxBytes`, `downloadSessionBytes` |

  What the PHP side sends (`BrowserRendererService::prepareSessionRequest()`, on every session call):
  `maxFileBytes` = `AI.Browser.files.maxFileBytes` on `analyse assets` / `capture`, `logo` and `saveAssets`;
  `acceptClickDownloads` = `AI.Browser.downloads.acceptClickDownloads` and, when on, `maxDownloadBytes` =
  `AI.Browser.downloads.maxDownloadBytes` on the call that opens a session (`open`, or `navigate` without
  `sessionKey`); `maxBytes` of `pageSnapshot` only to ask for less (`maxMegabytes` of the tool). It keeps
  `limits.maxTypedChars` of an opening answer and of `/healthz` (`BrowserSessionLimits`, ten minutes per deployment) for
  its typed-text check. Constants beside `FEATURE_PAGE_CAPTURE`: the routes `SESSION_ACTION_PAGE_SNAPSHOT`,
  `SESSION_ACTION_ASSETS`, `SESSION_ACTION_SAVE_ASSETS`, `SESSION_ACTION_LOGO` and the features
  `FEATURE_PAGE_SNAPSHOT`, `FEATURE_ASSET_LIST`, `FEATURE_CLICK_DOWNLOADS`, `FEATURE_LOGO_CANDIDATES`,
  `FEATURE_REQUEST_CAPS`. A renderer of the same major without a feature still serves the PHP release (the tool is not
  offered), so `MINIMUM_CONTRACT_VERSION` stays. `BrowserSessionAnswer` reads the new answers into `sessionLimits`
  (`BrowserSessionLimits`, also `BrowserRendererHealth::$limits`), `clickDownloads` (`BrowserClickDownloads` of
  `BrowserClickDownload`), `pageAssets` (`BrowserPageAssets` of `BrowserPageAsset`), `logoCandidates`
  (`BrowserLogoCandidates` of `BrowserLogoCandidate`, also on a skipped `UNSURE` logo:
  `BrowserCaptureSkippedFile::$logoCandidates`), `logoDecision`, `chosenLogoCandidate`; snapshot and save files land in
  `capture` (`BrowserCaptureFile::$path`, `$assetId`, `$form`, `$isPreview`).
  `analyse assets` (`kinds: logo`) and the `logo` part of a capture skip `{kind: "logo", reason: "UNSURE",
  candidates[]}` when no candidate is clearly ahead: a skip reason PHP passes on.

## Console

| Command | |
|---|---|
| `app:agent-browser:check-renderer [--format=json]` | the deploy check of both deployments (exit 1 on a problem); below the table a line per deployment whose renderer names its pod (`BrowserCheckRenderer::buildPodLine()`: the answering pod, `(draining)`, `reaches x of y peers`, `(n draining)`; through the service a random pod answers, a second run may show another); on failure one line per problem with its own cause, the contract line only for a contract that does not fit (README › "Renderer contract" › Deploy check); draining peers are a note, no failure; the JSON rows carry `podIncarnation`, `draining`, `peersSeen`, `peersReachable`, `drainingPeers`, `unreachablePeers` (null without them), `contractMismatch` |
| `app:agent-browser:purge-sessions [--dryRun]` | deletes sessions and their log after the retention time (500 per run) and the rows of ended download jobs (their files stay); a download with a running background job is marked STALLED by that job's check, one without a worker chain here (not with `--dryRun`) |

The former names `app:browser:check-renderer` and `app:browser:purge-sessions` stay as aliases.

## Tests

`vendor/bin/phpunit` runs the default suite `unit` (no database). The database suite `integration`
(`tests/Integration`) is a run of its own on the throwaway databases and test support of ddd-agents, on both engines:

```bash
docker compose -f vendor/mgamadeus/ddd-agents/tests/Integration/docker-compose.yml up -d --wait
DDD_AGENTS_TEST_DRIVER=pdo_mysql vendor/bin/phpunit --testsuite integration
DDD_AGENTS_TEST_DRIVER=pdo_pgsql vendor/bin/phpunit --testsuite integration
```

## License

MIT. The renderer image bundles Google Chrome (proprietary) and third-party components with their own licences; see
`renderer/`.
