# Knowledge check 0.10.0

Version: 0.10.0
Since: v0.9.5

## Changelog entries

- fix: a foreign SVG reaches the file sink only as Core's clean copy (`SvgSanitizer`; asset saves in the forms `svg` and `source`, the snapshot's `svg/`, logo files, a page's SVG files); an SVG the sanitiser refuses (entities, no SVG root, over 5 MB) is not stored and the answer names why (`BrowserFileSinksService::sanitizeUntrustedSvg()`). The stored file's hash is the clean copy's. Requires `mgamadeus/ddd` ^3.64.0 (was ^3.40.0). — SKILL.md rule 8; references/web-tooling.md › Fixed rules; README › Install item 6.
- fix: an upload without the operator's question needs operator messages that name every file AND the page's host (`BrowserOriginRulesService::isHostNamedByOperator()`); a file named for one site is asked for any other. The consent card and the click's answer no longer say the files leave only with the form: the page's scripts can read a chosen file at once. Upload names drop every character of Core's `UnsafeNameCharacters` rule (tags, U+2028, U+061C too). — SKILL.md rule 8; references/web-tooling.md › Uploads into a web form; README › Session rules (Uploads); agent skill `Browser.md` › Files into a page.
- fix: a refused click download names the site's file name and address inside the untrusted marks, characters that reverse or hide text written visibly (`UnsafeNameCharacters::escapeUnsafeNameCharacters()`). — references/web-tooling.md › Click downloads; SKILL.md rule 8.
- fix(renderer): a window a page opens sends its first request only once its tab is guarded (the context route refuses a navigation of an unknown page; the adopted tab loads it under the CDP guard, every hop checked); click downloads by button and `download` link, `saveWebFile` and the asset and logo fetches already checked every hop. — renderer/README.md › Click downloads; references/web-tooling.md › Click downloads.
- fix(renderer): the click download size cap fails closed: the library's path or the renderer's downloads directory (`RENDER_DOWNLOADS_DIR`), else `SIZE_UNWATCHABLE` (`BrowserClickDownload::REASON_SIZE_UNWATCHABLE`) and `unavailableFeatures.clickDownloads` in `/healthz`. — renderer/README.md › Click downloads, Environment, Common contract (Features); references/web-tooling.md › Click downloads; SKILL.md › Symptom.
- fix(renderer): `act click` with `uploadIds` fills the file chooser again and `navigate` no longer fails with HTTP 500 (`request is not defined`). — renderer/README.md › File uploads (behaviour as documented).
- **Behaviour change** (feat!): `BrowserAccessService::isInteractiveBrowsingAllowed()` no longer requires an admin account; the right `useBrowser` (`BrowserAccountRights::USE_BROWSER`) decides who browses. A host that relied on the admin-only rule restricts `useBrowser` to admins (`AI.accountRights` or its own rights model), or overrides the method in a same-path subclass. — README › Install (right `useBrowser`, line 37 f.); SKILL.md › Host checklist (account rule).
- feat(renderer): every limit from the environment (`renderer/lib/settings.mjs`; `/healthz` `limits` and the session's `limits` name the values in force; feature `configurableLimits`). New defaults: `RENDER_SESSION_MAX_TABS` 6 (was 3), `RENDER_SESSION_MAX_NAVIGATIONS` 200 (was 60), `RENDER_SESSION_MAX_TRANSFER_BYTES` 500,000,000 (was 200 MB), `RENDER_SNAPSHOT_MAX_CHARS` 60,000 (was 20,000). Today's value as the default: `RENDER_SNAPSHOT_DEFAULT_CHARS` 6000, `RENDER_SESSION_MAX_REDIRECT_HOPS` 5, `RENDER_SESSION_MAX_QUEUED_ACTIONS` 3, `RENDER_SESSION_MAX_EVENTS` 1000, `RENDER_SESSION_NAVIGATION_GAP_MS` 1000, `RENDER_SESSION_RELEASE_TTL_SECONDS` 900, `RENDER_SESSION_DIALOGS` `dismiss` (or `accept`), `RENDER_SESSION_PERMISSIONS` none (from geolocation, notifications, clipboard-read, clipboard-write), `RENDER_SESSION_VIEWPORT_MAX_WIDTH` 1920 / `_HEIGHT` 2000, `RENDER_SCREENSHOT_MAX_BYTES` 15,000,000, `RENDER_SCREENSHOT_MAX_HEIGHT` 20,000 (also the stateless `maxPageHeight`), `RENDER_SCREENSHOT_FORMATS` `png,jpeg`, `RENDER_PAGE_MAX_TRANSFER_BYTES` 20,000,000, `RENDER_PAGE_VIEWPORT_MAX_WIDTH` 1920 / `_HEIGHT` 8000, `RENDER_PAGE_MAX_DENSITY` 3, `RENDER_SELECT_MAX_VALUES` 20, `RENDER_INSPECT_MAX_PROPERTIES` 40, `RENDER_FILES_MAX_IDS` 5000, `RENDER_FILES_PACKET_BYTES` 8,000,000, `RENDER_SAVE_ASSETS_MAX_IDS` 20, `RENDER_ASSET_EXPORT_MAX_STYLESHEETS` 30, `RENDER_ASSET_EXPORT_MAX_FONT_FILES` 12, `RENDER_ASSET_EXPORT_MAX_BYTES` 60,000,000, `RENDER_LOGO_MAX_ORIGINAL_BYTES` 2,000,000, `RENDER_LOGO_MAX_DECLARED_BYTES` 2,000,000, `RENDER_DOWNLOAD_WAIT_MS` 30,000, `RENDER_ELEMENT_ACTION_TIMEOUT_MS` 10,000, `RENDER_CONSENT_BUDGET_MS` 4000, `RENDER_NETWORK_IDLE_MS` 500, `RENDER_DEADLINE_<ACTION>_MS` (navigate 45,000, analyse 60,000, tabs 45,000, screenshot 40,000, files 60,000, act 45,000, page snapshot 180,000, assets 60,000, save assets 60,000, logo 60,000, upload 30,000), `RENDER_DEADLINE_CAPTURE_MS` 180,000, `RENDER_FALLBACK_EXTRA_MS` 30,000, `RENDER_FETCH_TIMEOUT_MS` 20,000, `RENDER_FETCH_MAX_REDIRECTS` 5. Fixed (no setting): the address guard on every hop, http(s) only, no typing into password, PIN, TAN, IBAN or card fields or payment frames, cookie banners declined, foreign bytes never executed, decoder limits, service workers blocked (their requests would pass neither guard layer), the 64 KB JSON body. — renderer/README.md › "Environment" › "Limits". — renderer/README.md › Environment › Limits; references/web-tooling.md › Limits.
- feat(renderer): file uploads (feature `fileUploads`): `open` takes `allowFileUploads` (default false); `upload` takes a file in base64 parts of at most 45,000 bytes (`RENDER_UPLOAD_MAX_BYTES` 10,485,760 per file, `RENDER_UPLOAD_SESSION_BYTES` 52,428,800 per session); `act click` with `uploadIds` (at most `RENDER_UPLOAD_MAX_FILES_PER_CLICK`, 5) fills the file chooser the click opens; the names count as typed text, so the form's submission needs the release. The click answers `fileChoosers[]` (filled, refused `UPLOADS_OFF` / `NO_FILES` / `CHOOSER_FAILED`, none). — renderer/README.md › "File uploads". — renderer/README.md › File uploads; README › Renderer contract (`upload` row); references/web-tooling.md › Uploads into a web form.
- feat: `browserClick` takes `upload` (files of the own drive, `drive/812` or a path) where the host switched uploads on (`AI.Browser.sessions.allowFileUploads`, default `false`, sent when a session opens; `AI.Browser.sessions.maxUploadBytes`, default `10485760`). The file is read by the drive store under the call's rights (ddd-agents' `AgentDriveFileContentReader`), the operator confirms files and target unless an operator message names every file, the bytes go to the renderer in parts. Off (or a session opened before the switch) the answer says it was refused and why; nothing is clicked. — README › Session rules (Uploads), Install item 5; references/web-tooling.md › Uploads into a web form.
- feat: the page reader reads PDFs over HTTP: `AI.Browser.pageText.httpContentTypes` (default `['text/html', 'application/xhtml+xml', 'text/plain', 'application/pdf']`), the text through ddd-agents' `AgentDocumentTextExtractionService` (poppler as an `IsolatedProcess`, OCR fallback), `httpMaxDocumentBytes` (default `26214400`; a longer PDF answers `TOO_LARGE`); a PDF is never read again in the browser. Also `minimumBrowserSeconds` (default `20`, was a constant); `browserCharactersPerPage` default `60000` (was `20000`). — README › Page text; references/web-tooling.md › PDF over HTTP; SKILL.md › Pieces (Page reader).
- feat: a snapshot page is shortened to the renderer's `snapshotMaxChars` (60,000 from this renderer, 20,000 before): `BrowserRendererService::prepareSessionRequest()`, `findRendererSnapshotMaxCharacters()`. `TAB_LIMIT` names the renderer's limit instead of "3 tabs". — references/web-tooling.md › Limits; README › Renderer contract › Web tooling routes.
- refactor: the dead key `AI.Browser.files.maxAssetsPerExport` is gone (never read); the asset export's counts are the renderer's `RENDER_ASSET_EXPORT_MAX_*`. — README › Install item 5 (key gone); CHANGELOG only.
- feat: `browserSavePageSnapshot` (package `agent.web.downloads.snapshot`, `AgentWebPageSnapshotMCPPackage`, feature `pageSnapshot`): the session's page as one drive folder `<web root>/<domain>/snapshots/<slug>-<timestamp>` (or below `folder`) with the renderer's `index.html`, screenshot, loaded files and `manifest.json`; `maxMegabytes`; the answer names the folder, `index.html` and `manifest.json` with their drive references and every file left out with its reason (`cap`, `notBuffered`). — references/web-tooling.md › Saving what the page shows; README › Web downloads; agent skill `Downloads.md`.
- feat: `browserListAssets` and `browserSaveAssets` (package `agent.web.downloads.assets`, `AgentWebAssetsMCPPackage`, feature `assetList`): the page's assets with ids `a<n>` (paged), saved by `ids` (≤ 20) or `ref` as `source`, `svg` or `png` into `<web root>/<domain>/assets` (or `folder`); refusals named with the renderer's reason. — references/web-tooling.md › Saving what the page shows; README › Web downloads; agent skill `Downloads.md`.
- feat: `browserFindLogo` (package `agent.web.downloads.logo`, `AgentWebLogoMCPPackage`, feature `logoCandidates`): the top 5 candidates with confidence and decision, the contact sheet stored and shown to the operator as ddd-agents' `ImageGallery` (since ddd-agents 0.8.1, inside the current floor 0.16); `candidate: N` saves that candidate's files. A list never claims a saved logo. — references/web-tooling.md › Saving what the page shows (Logo); agent skill `Downloads.md`, `BrowserDesign.md`.
- feat: `browserClick` takes `download: true` and `folder`: a click download the renderer stored goes into the drive (`<web root>/<domain>/files`) as a job; a refused one is named with its reason (`CLICK_DOWNLOADS_OFF`, `TOO_LARGE`, …). — references/web-tooling.md › Click downloads; agent skill `Browser.md`.
- feat: every save answer starts with `Download dl-<n>: done.` (the job's state), also `saveWebPage` and `saveWebFile` (`BrowserDownloadAnswersService::buildFinishedLine()`); file lines name the drive reference (`drive/<id>`) before the path and a picture's pixel size. `BrowserStoredFile::$reference` (optional) is the sink's reference, kept in `BrowserDownloadFileOrigins::$driveReference` (existing JSON column, no schema change). — references/web-tooling.md › Saving what the page shows (jobs of held files); README › Web downloads.
- feat: `getWebDownload` without `download` answers the newest job of the conversation. — README › Web downloads; references/web-downloads.md.
- feat: snapshots name links of the page's own site to files (pdf, zip, office, media) as full addresses; `saveWebFile` takes a link's `ref`; an address of a host the operator named that the session's page linked or loaded counts as known (no operator question; the address guard still checks every hop). — references/web-tooling.md › Saving what the page shows (Links to files); README › Session rules (A URL the model writes).
- feat: `saveWebPage` (part `logo`) and `browserExportAssets` pass the renderer's `UNSURE` logo skip on with the candidates; the platform note points to `browserFindLogo` and says never to repeat the same save. — references/web-tooling.md › Saving what the page shows (Logo, `LOGO_UNSURE_GUIDANCE`).
- feat: the session calls carry the host's settings (`BrowserRendererService::prepareSessionRequest()`): `acceptClickDownloads` / `maxDownloadBytes` when a session opens, `maxFileBytes` = `AI.Browser.files.maxFileBytes` (no longer a dead key) with `analyse assets|capture`, `saveAssets`, `logo`. `browserType` refuses a text over the renderer's `limits.maxTypedChars` (read from the opening answer and `/healthz`). — README › Renderer contract › Web tooling routes (What the PHP side sends); references/web-tooling.md › Limits.
- docs: skill texts `Downloads.md`, `Browser.md`, `BrowserDesign.md`: look with `viewImages` before calling a picture the logo; `viewImages` shows nothing to the operator (`showImages` or a gallery does); a wrong or missing logo → list the candidates, never the same save; the route "see it → list → save that one"; the snapshot for "do anything with this page". No `minReasoningEffort` frontmatter: the skill lint of ddd-agents before 0.40 refuses the unknown key. — agent skills `Downloads.md`, `Browser.md`, `BrowserDesign.md` (the change itself).
- Deploy the renderer image of this release first; the three new packages stay unoffered with an older image. — SKILL.md rule 9 and Symptom row (renderer image = package version); references/web-tooling.md (intro).
- Bind the new packages: `Agent.Web.Downloads` → `AgentWebDownloadsMCPPackage`, `AgentWebPageSnapshotMCPPackage`, `AgentWebAssetsMCPPackage`, `AgentWebLogoMCPPackage` (by class). — README › Install item 7 (skill binding); SKILL.md › Host checklist.
- New settings (config files, no env): `AI.Browser.downloads.acceptClickDownloads` (default `false`), `AI.Browser.downloads.maxDownloadBytes` (default `52428800`); `AI.Browser.files.maxFileBytes` (26214400) is now sent to the renderer. A host's copied `downloads.php` adds the two keys (a host file replaces the whole file). — README › Install item 5; references/web-tooling.md › Click downloads, Limits.
- A sink that sets `BrowserStoredFile::$reference` (`drive/<id>`) gives answers drive references and the logo gallery (the ddd-clouddrive sink needs a patch for it); without it answers name paths. — README › Install item 6; references/web-tooling.md › Saving what the page shows.
- ddd-agents floor unchanged (0.16). — composer.json (no knowledge change).
- feat(renderer): page snapshot (`POST /browser/session/pageSnapshot`, feature `pageSnapshot`). The whole rendered page as the files of one folder: `index.html` (the rendered DOM, references to stored files rewritten to local relative paths, inert: a policy without scripts, scripts as `text/plain`, no event attributes), every body of the tab's network buffer (`css/`, `img/`, `fonts/`, `js/`, `data/`, …; stylesheets rewritten to the local files), inline SVGs as `svg/svg-NNN.svg`, a full-page `screenshot.png` and `manifest.json` (per file path, url, mime, size, status, used by selector / ref / asset id). Within the cap (`RENDER_CAPTURE_STORE_BYTES`, 96 MB, or the request's `maxBytes`) the order is DOM, screenshot, CSS, pictures, fonts, scripts and data; what is left out is listed as `skipped: "cap"` (or `notBuffered`), never cut silently. Bytes only from the buffer or made here; HTML and scripts are stored, never executed. — renderer/README.md › "Page snapshot". — renderer/README.md › Page snapshot; README › Renderer contract › Web tooling routes.
- feat(renderer): asset list and single saves (`assets`, `saveAssets`, feature `assetList`). Images, computed backgrounds (also `::before` / `::after`), inline SVGs, icons, stylesheets, fonts, media, documents and fetch / XHR data, each with an id `a<n>`, region, size, mime and url, paged. A text snapshot names the id of each picture (`![alt] [asset=a3]`). Save by id or ref as `source` (the largest srcset candidate, also of `<source>`, served bytes from the buffer), `svg` (self-contained, styles written in) or `png` (the element as painted). No new address leaves the renderer. — renderer/README.md › "Assets". — renderer/README.md › Assets; README › Renderer contract › Web tooling routes.
- feat(renderer): click downloads (feature `clickDownloads`). `open` takes `acceptClickDownloads` (default false) and `maxDownloadBytes`. On, a download a click (or a navigation) starts is stored in the capture store, cancelled while it arrives when it passes the cap per download (`RENDER_DOWNLOAD_MAX_BYTES`, 50 MiB) or the session's total (`RENDER_DOWNLOAD_SESSION_BYTES`, 150 MB), its final URL checked by the address guard; the click's answer names the stored file (`downloads[{state: "stored", captureId, fileId, name, size, …}]`). Off or refused, the answer says so and why (`state: "refused"`, `reason` such as `CLICK_DOWNLOADS_OFF`, `TOO_LARGE`, `BLOCKED`) instead of the silent cancel before. — renderer/README.md › "Click downloads". — renderer/README.md › Click downloads; references/web-tooling.md › Click downloads.
- feat(renderer): logo ranking rebuilt, with candidates (`POST /browser/session/logo`, feature `logoCandidates`). Candidates from computed styles (a stylesheet `background-image` on the element or its `::before` / `::after` counts as an `<img>`). Places in this order: an img / svg / background in a home link in `nav`, `[role=navigation]` or the top 200 px (no longer "the first `<header>`", which can be a hero); the schema.org `Organization.logo` and `og:logo` as candidates of their own; a footer logo; the apple-touch-icon; the favicon. Whole words only (`logo`, `brand`: "marketing" no longer counts; `marke` dropped); the icon and GIF penalties are never waived. The answer names the top 5 with a confidence and a contact sheet `logo-candidates.png`; `candidate` saves a chosen one, `ref` narrows the search (also for `design`). The `assets` logo export and the `logo` part of a capture store the best candidate only when it is clearly ahead, otherwise they skip `{reason: "UNSURE", candidates[]}`. A page whose first `<header>` is a hero with an animated `icon-ai.gif` while the logo is an empty div painted by a stylesheet background in the nav's home link now yields that div (fixed fixture test). Design tokens add `logoCandidates` and `logoDecision`; `logo` is null when no element is clearly the logo. — renderer/README.md › "Logo". — renderer/README.md › Logo; references/web-tooling.md › Saving what the page shows (Logo).
- feat(renderer): caps from the environment and per request (feature `requestCaps`). `RENDER_ASSET_MAX_FILE_BYTES` (25,000,000, was hard-coded) caps one file of the asset export, the logo and a saved asset; `maxFileBytes` on `analyse assets` / `capture`, `logo` and `saveAssets` asks for less, so a host's `AI.Browser.files.maxFileBytes` can take effect. `RENDER_MAX_TYPED_CHARS` (200, was hard-coded) caps a typed text. `/healthz` and the session's `limits` name the caps in force (`assetMaxFileBytes`, `captureStoreBytes`, `maxTypedChars`, `downloadMaxBytes`, `downloadSessionBytes`, and per session `acceptClickDownloads`, `maxDownloadBytes`). — renderer/README.md › Environment; README › Renderer contract › Web tooling routes (`requestCaps` row).
- The capture store holds several captures together (one cap): kinds `page` (capture, snapshot), `save` (saves, logo) and `download` (released once delivered). A `files` call for a page capture answers `CAPTURE_GONE` after a newer page capture, as before. — README › "Renderer contract" › "Web tooling routes" lists what the PHP side sends. — renderer/README.md › Capture store; README › Renderer contract › Web tooling routes.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentWebAssetsMCPPackage` | src/Presentation/Mcp/Client/Browser/AgentWebAssetsMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `AgentWebBrowserMCPPackage::CLICK_DOWNLOADS_OFF_GUIDANCE` | src/Presentation/Mcp/Client/Browser/AgentWebBrowserMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebLogoMCPPackage` | src/Presentation/Mcp/Client/Browser/AgentWebLogoMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `AgentWebPageSnapshotMCPPackage` | src/Presentation/Mcp/Client/Browser/AgentWebPageSnapshotMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `AgentWebSavesMCPPackage` | src/Presentation/Mcp/Client/Browser/AgentWebSavesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserAccessService::getMaxUploadBytes()` | src/Domain/AI/Services/Browser/BrowserAccessService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::FILE_LINK_EXTENSIONS_PATTERN` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::expandFileLinks()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | README.md |
| `BrowserAgentSessionsService::MAX_UPLOAD_FILES_PER_CLICK` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentSessionsService::buildUploadFileName()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentSessionsService::findLinkTargetOfRef()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentSessionsService::findLinkUrlOfRef()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserAgentSessionsService::findMaxTypedTextCharacters()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentSessionsService::resolveUrlAgainstPage()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentSessionsService::uploadDriveFilesIntoSession()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | README.md |
| `BrowserCapture::$capBytes` | src/Domain/AI/Entities/Browser/Captures/BrowserCapture.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureFile::$assetId` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureFile::$form` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureFile::$isPreview` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureFile::$path` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureFile::$status` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureFile::ROLE_DOM` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureFile::ROLE_MANIFEST` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureSkippedFile::$assetId` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureSkippedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureSkippedFile::$logoCandidates` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureSkippedFile.php | README.md |
| `BrowserCaptureSkippedFile::$message` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureSkippedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureSkippedFile::$path` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureSkippedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureSkippedFile::$size` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureSkippedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserCaptureSkippedFile::isUnsureLogo()` | src/Domain/AI/Entities/Browser/Captures/BrowserCaptureSkippedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserClickDownload` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserClickDownload.php | README.md |
| `BrowserClickDownloads` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserClickDownloads.php | README.md |
| `BrowserClickDownload::REASON_SIZE_UNWATCHABLE` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserClickDownload.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserClickRequestDto::$download` | src/Presentation/Mcp/Client/Browser/Dtos/BrowserClickRequestDto.php | left out: *RequestDto |
| `BrowserClickRequestDto::$folder` | src/Presentation/Mcp/Client/Browser/Dtos/BrowserClickRequestDto.php | left out: *RequestDto |
| `BrowserClickRequestDto::$upload` | src/Presentation/Mcp/Client/Browser/Dtos/BrowserClickRequestDto.php | left out: *RequestDto |
| `BrowserDownload::HELD_FILE_KINDS` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownload.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownload::KIND_ASSETS` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownload.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownload::KIND_SNAPSHOT` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownload.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownload::isOfHeldFiles()` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownload.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::LEFT_OUT_PREFIX` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::LISTED_SNAPSHOT_FILES` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::LOGO_UNSURE_GUIDANCE` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::LOOK_BEFORE_NAMING_GUIDANCE` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::buildFinishedLine()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::buildHeldFilesAnswer()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::buildStoredFileReferenceText()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadAnswersService::findStoredFileReference()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::hasUnsureLogo()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadFile::getDriveReference()` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadFile::isPicture()` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadFileOrigins::$driveReference` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadFileOrigins.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadWorkService::buildSnapshotFolderOfPath()` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadWorkService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadsService::createJobOfHeldFiles()` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadsService::findNewestJobOfConversation()` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserFileChooserOutcome` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserFileChooserOutcome.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserFileChooserOutcomes` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserFileChooserOutcomes.php | README.md |
| `BrowserFileSinksService::SVG_CONTENT_TYPE` | src/Domain/AI/Services/Browser/BrowserFileSinksService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserFileSinksService::sanitizeUntrustedSvg()` | src/Domain/AI/Services/Browser/BrowserFileSinksService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserGuidedMcpResponseDto` | src/Presentation/Mcp/Client/Browser/Dtos/BrowserGuidedMcpResponseDto.php | left out: *ResponseDto |
| `BrowserHttpPageRead` | src/Domain/AI/Entities/Browser/PageText/BrowserHttpPageRead.php | README.md |
| `BrowserLogoCandidate` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserLogoCandidate.php | README.md |
| `BrowserLogoCandidates` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserLogoCandidates.php | README.md |
| `BrowserOriginRulesService::isHostNamedByOperator()` | src/Domain/AI/Services/Browser/BrowserOriginRulesService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserOriginRulesService::isUrlOfNamedHostSeenOnSessionPage()` | src/Domain/AI/Services/Browser/BrowserOriginRulesService.php | README.md |
| `BrowserOriginTexts::$sessionPageUrl` | src/Domain/AI/Entities/Browser/Origins/BrowserOriginTexts.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserPageAsset` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserPageAsset.php | README.md |
| `BrowserPageAssets` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserPageAssets.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::ANALYSIS_ASSETS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::ASSET_ID_PATTERN` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::ASSET_KINDS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::FEATURE_ASSET_LIST` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::FEATURE_CLICK_DOWNLOADS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::FEATURE_CONFIGURABLE_LIMITS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::FEATURE_FILE_UPLOADS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::FEATURE_LOGO_CANDIDATES` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::FEATURE_PAGE_SNAPSHOT` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::FEATURE_REQUEST_CAPS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::LEGACY_SNAPSHOT_MAX_CHARS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::LOGO_DECISION_CLEAR` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::LOGO_DECISION_NONE` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::LOGO_DECISION_UNSURE` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::SAVE_ASSET_FORMS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::SESSION_ACTION_ASSETS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::SESSION_ACTION_LOGO` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::SESSION_ACTION_PAGE_SNAPSHOT` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::SESSION_ACTION_SAVE_ASSETS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::SESSION_ACTION_UPLOAD` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::SKIP_REASON_UNSURE` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::UPLOAD_CHUNK_BYTES` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererHealth::$limits` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererHealth.php | README.md |
| `BrowserRendererService::DEFAULT_MAX_DOWNLOAD_BYTES` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::DEFAULT_MAX_FILE_BYTES` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::RENDERER_LIMIT_MAX_TYPED_CHARS` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::RENDERER_LIMIT_SNAPSHOT_MAX_CHARS` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::acceptsClickDownloads()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::allowsFileUploads()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::findRendererLimit()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::findRendererMaxTypedCharacters()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::findRendererSnapshotMaxCharacters()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::getMaxDownloadBytes()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::getMaxFileBytes()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererService::prepareSessionRequest()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserRendererService::rememberSessionLimits()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$chosenLogoCandidate` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$clickDownloads` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$fileChooserOutcomes` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | README.md |
| `BrowserSessionAnswer::$logoCandidates` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$logoDecision` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$pageAssets` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$reasonMessage` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$sessionLimits` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$uploadComplete` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$uploadId` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionLimits` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserSessionLimits.php | README.md |
| `BrowserSessionRequest::$acceptClickDownloads` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$allowFileUploads` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$candidate` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$content` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$fileName` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$final` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$form` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$ids` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$limit` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$maxBytes` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$maxDownloadBytes` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$maxFileBytes` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$mimeType` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$offset` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$uploadId` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$uploadIds` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::opensSession()` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::storesFilesUnderFileCap()` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionUploads` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionUploads.php | README.md |
| `BrowserStoredFile::$reference` | src/Domain/AI/Entities/Browser/Files/BrowserStoredFile.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserWebPageTextSourceService::DEFAULT_HTTP_MAX_DOCUMENT_BYTES` | src/Domain/AI/Services/Browser/PageText/BrowserWebPageTextSourceService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserWebPageTextSourceService::PDF_CONTENT_TYPE` | src/Domain/AI/Services/Browser/PageText/BrowserWebPageTextSourceService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserWebPageTextSourceService::SUPPORTED_HTTP_CONTENT_TYPES` | src/Domain/AI/Services/Browser/PageText/BrowserWebPageTextSourceService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserWebPageTextSourceService::buildPdfMarkdown()` | src/Domain/AI/Services/Browser/PageText/BrowserWebPageTextSourceService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserWebPageTextSourceService::getHttpContentTypes()` | src/Domain/AI/Services/Browser/PageText/BrowserWebPageTextSourceService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `LogoFindRequestDto` | src/Presentation/Mcp/Client/Browser/Dtos/LogoFindRequestDto.php | left out: *RequestDto |
| `PageAssetsListRequestDto` | src/Presentation/Mcp/Client/Browser/Dtos/PageAssetsListRequestDto.php | left out: *RequestDto |
| `PageAssetsSaveRequestDto` | src/Presentation/Mcp/Client/Browser/Dtos/PageAssetsSaveRequestDto.php | left out: *RequestDto |
| `PageSnapshotSaveRequestDto` | src/Presentation/Mcp/Client/Browser/Dtos/PageSnapshotSaveRequestDto.php | left out: *RequestDto |
| `WebFileSaveRequestDto::$ref` | src/Presentation/Mcp/Client/Browser/Dtos/WebFileSaveRequestDto.php | left out: *RequestDto |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `2ba56ae`, `6629419`, `f00ec02`, `9cbabad` since v0.9.5 reviewed adversarially against the code and
  the standards (`ddd-standards`, `ddd-untrusted-input-specialist`); `ddd-knowledge-check release --since v0.9.5`: 143
  new symbols, 134 named, 9 left out (request / response DTOs), 0 not named; consistency 0 findings (the only failure
  is the version field, set at release). phpunit unit 227 tests; integration 12 tests on MariaDB and PostgreSQL;
  renderer `npm test` 109 of 109.
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — new reference
  `references/web-tooling.md` (saves, logo, click downloads, uploads, limits, PDF over HTTP, the fixed rules, all new
  public PHP symbols), linked from the Pieces table and the Renderer image row; rule 8 extended (SVG sanitiser, offered
  names, upload consent). The `description` (981 of 1,024 characters) already names file uploads, browserFindLogo,
  click downloads, PDF over HTTP, the `RENDER_*` limits and "a limit must change": no change needed.
- References and READMEs updated: README › Install item 6 (SVG sanitiser), › Session rules (Uploads: consent bound to
  files and host, page scripts can read a chosen file); agent skill `Browser.md` (Files into a page); CHANGELOG
  (review fixes, Core floor).
- Stale knowledge removed: SKILL.md Renderer image row said "renderer-first, PHP tools not yet built" for the web
  tooling features (the PHP tools exist now); README, consent card and chooser answer claimed the files "leave the
  browser only with the form" (a page script can read a chosen file at once; the consent before the choice is the
  control).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Save the logo of a website" → `ddd-module-agent-browser-specialist` (description: "download a page, site, file or
     logo", browserFindLogo) → references/web-tooling.md › Saving what the page shows (Logo).
  2. "Download a file behind a button" → `ddd-module-agent-browser-specialist` (click downloads) →
     references/web-tooling.md › Click downloads (`browserClick` `download: true`, `AI.Browser.downloads.acceptClickDownloads`).
  3. "The agent should upload a file into a web form" → `ddd-module-agent-browser-specialist` ("file uploads via
     browserClick upload") → references/web-tooling.md › Uploads into a web form (`AI.Browser.sessions.allowFileUploads`).
  4. "Raise the browser tab limit" → `ddd-module-agent-browser-specialist` ("a limit must change", `RENDER_*` env) →
     references/web-tooling.md › Limits (`RENDER_SESSION_MAX_TABS`, renderer/README.md › Environment › Limits).
  5. "Who may use the browser now that isAdmin is gone?" → `ddd-module-agent-browser-specialist` › Host checklist
     (right `useBrowser`, same-path override of `isInteractiveBrowsingAllowed()`).
  6. "Read the text of a PDF link" → `ddd-module-agent-browser-specialist` (page reader, PDF over HTTP) →
     references/web-tooling.md › PDF over HTTP.

## Findings of this pass

1. Fixed (`fix(untrusted)` commit): saved SVG (asset `svg` / `source`, snapshot `svg/`, logo files, a page's SVG
   files) went to the sink as the renderer delivered it; no PHP path used Core's `SvgSanitizer`. Now every foreign SVG
   is sanitised in `BrowserFileSinksService::storeFile()`; Core floor raised to ^3.64.0 (was ^3.40.0, which has
   neither `SvgSanitizer` nor `UnsafeNameCharacters`). PHP never rasterises an SVG (the `png` form is the renderer
   browser's painting), so `SvgRasterizer` is not needed.
2. Fixed: an operator message naming the file skipped the upload consent on any page, also one the model reached by a
   link from a result; and the consent card said the files go out only with the form, while a page script can read a
   chosen file and send it without a form (the renderer's typed-text match of a request body is best effort and does
   not see raw file bytes). Now the question falls away only when operator messages name every file and the page's
   host; the card and the chooser line say the page can read the files once chosen.
3. Fixed: a refused click download printed the site's `suggestedFilename` and URL raw into the answer (no untrusted
   marks, text-direction characters kept). Now marked and escaped with `UnsafeNameCharacters`. Stored names were
   already safe (`sanitizeFileName()`: ASCII letters, digits, `.`, `-`, `_`, stricter than the Core rule); upload
   names now strip the whole `UnsafeNameCharacters` set (before: no tags, U+2028/2029, U+061C, U+180E, U+2060).
4. Verified: click downloads are off by default; the size cap is checked every 200 ms while the file arrives (cancel
   over the cap), the URL by the address guard, the type in PHP from the bytes; uploads are refused when the switch is
   off (also for a session opened before it, `UPLOADS_OFF`), only drive files read under the call's rights, a 45,000
   byte part is about 60 KB of base64 inside the 64 KB body (test); PDF over HTTP is `GuardedHttpFetchService` with
   `httpMaxDocumentBytes` (a cut PDF answers `TOO_LARGE`) and poppler as an `IsolatedProcess`; service workers stay
   `block` as a fixed rule (renderer/README.md › Environment › Limits, `lib/settings.mjs`); the access change keeps
   `MCPRequiresAccountRights(USE_BROWSER)` on every session package and the DB rights (own rows for non-admins).

## Open points

Closed after this pass (renderer fixes before the release):

- Click download redirects: verified with integration tests against the image. A button (navigation) and a link
  with `download` are refused at the private hop by the tab's CDP guard; a link with `target="_blank"` was NOT: the
  new window's first request passed only the context route (which sees the first URL of a redirect chain) and its
  hop reached the private address. Fixed: the route refuses a navigation of a page it does not know yet, the adopted
  tab loads the URL again under its CDP guard (test `click downloads: a download that redirects into a private
  address is refused on every path`). `saveWebFile` (`/browser/fetch`, `guardedStream`) and the asset and logo fetches
  (`guardedFetch`) check every hop and connect only to the checked public address (unit tests in
  `test/capture.test.mjs`).
- Download size cap: no longer bound to the private field alone. Chrome writes into the renderer's own downloads
  directory (`downloadsPath`, `RENDER_DOWNLOADS_DIR`); without the field the watch finds the file there (proved
  against the image with the field disabled). Fails closed: neither → `SIZE_UNWATCHABLE` before a byte is kept, and
  `/healthz` drops `clickDownloads` with `unavailableFeatures.clickDownloads` (tests in `test/downloads.test.mjs`).
- renderer/README.md › File uploads now says a page script can read a chosen file as soon as it is chosen, so the
  consent covers the target site.
- Found while testing: every `navigate` answered HTTP 500 and `act click` never filled a file chooser (the upload
  step of the click sat in `navigateTab`); fixed, the full integration suite passes against the image.

Still open:

- A file the drive holds already is matched by the raw hash before a held-file job; a sanitised SVG has another hash,
  so it is fetched again and the drive deduplicates it.
- With the directory watch (only when the library hides its path), two downloads of one pod that start together are
  told apart only once each has its own file; until then the larger counts, which can refuse the smaller (never let a
  file through).
