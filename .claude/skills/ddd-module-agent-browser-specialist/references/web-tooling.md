# Web tooling of a session: saves, logo, click downloads, uploads, limits, PDF text

The tools on the renderer's web tooling routes and the switches around them. Wire JSON: README › "Renderer contract"
› "Web tooling routes" and renderer/README.md ("Page snapshot", "Assets", "Logo", "Click downloads", "File uploads",
"Environment" › "Limits"). Deploy the renderer image of the release first: a tool is offered only for a feature
`/healthz` names.

## Fixed rules (no host switch)

The address guard on every hop (navigations, redirects, asset fetches, logo fetches, click downloads, the PHP side's
HTTP reads through `GuardedHttpFetchService`), http(s) only, no typing into password, PIN, TAN, IBAN or card fields
or payment frames, cookie banners declined, foreign bytes stored and never executed, decoder limits, service workers
blocked (`serviceWorkers: 'block'`: their requests would pass neither guard layer), the 64 KB JSON body. A foreign
SVG is stored only as Core's `SvgSanitizer` copy (`BrowserFileSinksService::sanitizeUntrustedSvg()`, type
`BrowserFileSinksService::SVG_CONTENT_TYPE`); the PNG forms are painted by the renderer's browser, never by the
server.

## Saving what the page shows

| Task | Tool (package) | Feature |
|---|---|---|
| the whole page as a folder | `browserSavePageSnapshot` (`AgentWebPageSnapshotMCPPackage`) | `BrowserRendererContract::FEATURE_PAGE_SNAPSHOT`, route `BrowserRendererContract::SESSION_ACTION_PAGE_SNAPSHOT` |
| list and save single assets | `browserListAssets`, `browserSaveAssets` (`AgentWebAssetsMCPPackage`) | `BrowserRendererContract::FEATURE_ASSET_LIST`, routes `BrowserRendererContract::SESSION_ACTION_ASSETS`, `BrowserRendererContract::SESSION_ACTION_SAVE_ASSETS` |
| the logo of a website | `browserFindLogo` (`AgentWebLogoMCPPackage`) | `BrowserRendererContract::FEATURE_LOGO_CANDIDATES`, route `BrowserRendererContract::SESSION_ACTION_LOGO` |
| pictures with the text beside them (names, prices, captions), saved under a record's name | `browserListPictures` (`AgentWebPicturesMCPPackage`), then `browserSaveAssets` with place ids (`a5#2`) and `names` | `BrowserRendererContract::FEATURE_PICTURE_CONTEXT`, routes `BrowserRendererContract::SESSION_ACTION_PICTURES`, `BrowserRendererContract::SESSION_ACTION_MARK_PICTURES`; an older renderer is refused with `AgentWebPicturesMCPPackage::RENDERER_TOO_OLD_TEXT` |
| a file behind a button | `browserClick` with `download: true` | `BrowserRendererContract::FEATURE_CLICK_DOWNLOADS` |

- Assets: ids match `BrowserRendererContract::ASSET_ID_PATTERN` (`a3`), kinds `BrowserRendererContract::ASSET_KINDS`,
  forms `BrowserRendererContract::SAVE_ASSET_FORMS` (`source`, `svg`, `png`). The old export is the analysis
  `BrowserRendererContract::ANALYSIS_ASSETS`. Request fields `BrowserSessionRequest::$ids`, `BrowserSessionRequest::$form`, `BrowserSessionRequest::$limit`; the
  answer `BrowserSessionAnswer::$pageAssets` (`BrowserPageAssets`). A saved file: `BrowserCaptureFile::$assetId`,
  `BrowserCaptureFile::$form`; a refused one `BrowserCaptureSkippedFile::$assetId`, `BrowserCaptureSkippedFile::$message`, `BrowserCaptureSkippedFile::$size`.
- The asset list answer is kept small (it is re-sent with every later model call): the renderer filters by kind
  only; `match` (case-insensitive regex over the decoded address path with its file name, also of `largestUrl`, the alt
  text and the region; host and query are not read; a pattern that does not compile is matched as plain text, and
  refused with the compiler's message only when it also holds `|` or `\`; at most
  `BrowserPageAssetsFilter::MAX_PATTERN_LENGTH` characters) and `regions` (`BrowserRendererContract::ASSET_REGIONS`)
  are `BrowserPageAssetsFilter`, applied in PHP over every renderer page (`AgentWebAssetsMCPPackage::MAX_FILTER_SCAN_PAGES`
  pages of `BrowserRendererContract::MAX_ASSET_PAGE_SIZE`, no further page after
  `AgentWebAssetsMCPPackage::FILTER_SCAN_SECONDS`), paged over the matches with the same `cursor`; default
  `AgentWebAssetsMCPPackage::DEFAULT_FILTERED_LIMIT` lines with a filter, else `AgentWebAssetsMCPPackage::DEFAULT_LIMIT`.
  The pattern is compiled with its own delimiter escaped (no modifier or delimiter of the caller's reaches PHP); a
  pattern that exhausts the backtracking limit on an asset ends the call in a `BadRequestException` ("use a simpler
  pattern"). The header names the filter (`BrowserPageAssets::$filterNote`, e.g. `match "logo" in header`; "read the
  first n of m assets: narrow `kinds`" when the scan stopped early) and keeps the page's totals per kind.
- `urls` (`AgentWebAssetsMCPPackage::URL_MODES`): `AgentWebAssetsMCPPackage::URL_MODE_RELATIVE` (default) shows an
  address on the page's own origin (`AgentWebAssetsMCPPackage::findOriginOfUrl()`: scheme, host, port) as its path, a
  foreign one with its origin, and cuts queries over `AgentWebAssetsMCPPackage::MAX_SHOWN_QUERY_CHARACTERS` and paths
  over `AgentWebAssetsMCPPackage::MAX_SHOWN_PATH_CHARACTERS` (the file name stays;
  `AgentWebAssetsMCPPackage::buildShownAddress()`); `AgentWebAssetsMCPPackage::URL_MODE_FULL` unchanged;
  `AgentWebAssetsMCPPackage::URL_MODE_NONE` ids only. A data URI shows only its type, never its payload. An asset that
  is not buffered keeps its whole address in every mode (it is saved by address with `saveWebFile`). The relative
  form relies on the renderer's WHATWG-normalised addresses (`new URL().href`). A line: id, kind, region, natural size
  (else the shown one), short type (`AgentWebAssetsMCPPackage::buildShortType()` over
  `AgentWebAssetsMCPPackage::SHORT_TYPES`, none for an inline SVG), alt text on one line (at most
  `AgentWebAssetsMCPPackage::MAX_ALT_CHARACTERS`), `not buffered`, address; no bytes, no ref. All lines sit in ONE
  untrusted passage, addresses included; the header names the session's page address outside it, as the other
  session tools do. The renderer's payload has no element id, class or title: `match` cannot read them.
- Snapshot: `BrowserSessionRequest::$maxBytes` asks for less than the capture store; the answer carries
  `BrowserCapture::$capBytes`, per file `BrowserCaptureFile::$path`, `BrowserCaptureFile::$status`, the roles
  `BrowserCaptureFile::ROLE_DOM` (`index.html`) and `BrowserCaptureFile::ROLE_MANIFEST`; left out
  `BrowserCaptureSkippedFile::$path` with reason `cap` / `notBuffered`. Folder paths of the snapshot's files:
  `BrowserDownloadWorkService::buildSnapshotFolderOfPath()`. The answer names at most
  `BrowserDownloadAnswersService::LISTED_SNAPSHOT_FILES` files one by one (all in `manifest.json`), a left-out one
  with `BrowserDownloadAnswersService::LEFT_OUT_PREFIX`.
- Logo: without `candidate` the top 5 (`BrowserSessionAnswer::$logoCandidates`, decision
  `BrowserSessionAnswer::$logoDecision`: `BrowserRendererContract::LOGO_DECISION_CLEAR`,
  `BrowserRendererContract::LOGO_DECISION_UNSURE`, `BrowserRendererContract::LOGO_DECISION_NONE`) and a contact sheet
  (`BrowserCaptureFile::$isPreview`) shown to the operator as a gallery; `BrowserSessionRequest::$candidate` saves one
  (`BrowserSessionAnswer::$chosenLogoCandidate`, compare its key). `LogoFindRequestDto::$saveIfClear` (0.10.9) saves the
  best at once when it is clear, by `BrowserLogoCandidates::findDirectSaveCandidate()`: "clear" is the renderer's
  `LOGO_DECISION_CLEAR` (best score ≥ 50, ≥ 15 points ahead of the next, no generic icon or GIF; renderer `decideLogo()`)
  OR the best is the site's own header logo (`BrowserLogoCandidates::HEADER_LOGO_SOURCES`: `homeLink`, `topLogo`) as
  SVG with confidence ≥ `BrowserLogoCandidates::DIRECT_SAVE_HEADER_SVG_MINIMUM_CONFIDENCE` (0.5). The tool then runs a
  second renderer call with that `candidate` (`AgentWebLogoMCPPackage::runCandidateSave()`), answers "Saved at once
  (clear ranking)" with `AgentWebLogoMCPPackage::DIRECT_SAVE_GUIDANCE` and stores no contact sheet; close or unsure
  candidates answer the list and the sheet as before. The list's guidance (`AgentWebLogoMCPPackage::CANDIDATES_GUIDANCE`)
  ends with `AgentWebLogoMCPPackage::LATER_CHOICE_GUIDANCE` (0.10.10): the session closes after a few idle minutes, so
  a number the operator chooses later is saved with `saveWebFile` and the candidate's address from the list (shown in
  full in a result, so a known origin; no new navigation and ranking); only a candidate without an address needs the
  page again. `AgentWebLogoMCPPackage::SAVED_GUIDANCE` asks for a `viewImages` look only when the agent chose the
  candidate itself; a number the operator chose needs none. The renderer still renders the sheet for the ranking (skipping it
  needs a renderer change; no image change in 0.10.9). A logo the export or a capture skipped because no
  candidate is clearly ahead: reason `BrowserRendererContract::SKIP_REASON_UNSURE`,
  `BrowserCaptureSkippedFile::isUnsureLogo()`, `BrowserDownloadAnswersService::hasUnsureLogo()`, guidance
  `BrowserDownloadAnswersService::LOGO_UNSURE_GUIDANCE` (list the candidates, never repeat the same save) and
  `BrowserDownloadAnswersService::LOOK_BEFORE_NAMING_GUIDANCE` (look with `viewImages` before calling a picture the
  logo). The contact sheet's drive reference: `BrowserDownloadAnswersService::findStoredFileReference()`.
- Jobs of files the renderer holds already: kinds `BrowserDownload::KIND_SNAPSHOT`, `BrowserDownload::KIND_ASSETS`
  (`BrowserDownload::HELD_FILE_KINDS`, `BrowserDownload::isOfHeldFiles()`: stored as named, never deduplicated). Every
  save answer starts with `BrowserDownloadAnswersService::buildFinishedLine()` (`Download dl-<n>: done.`); held files
  are answered by `BrowserDownloadAnswersService::buildHeldFilesAnswer()`; a file line names
  `BrowserDownloadFile::getDriveReference()` before the path and the pixel size of a picture
  (`BrowserDownloadFile::isPicture()`).
- Links to files: a snapshot names links of the page's own site whose extension matches
  `BrowserAgentAnswersService::FILE_LINK_EXTENSIONS_PATTERN` as full addresses; `saveWebFile` with a `ref` reads the
  link's target (`BrowserAgentSessionsService::findLinkTargetOfRef()`, `BrowserAgentSessionsService::resolveUrlAgainstPage()`).
  An address of a host the operator named that the session's page linked counts as known
  (`BrowserOriginTexts::$sessionPageUrl`, `BrowserOriginRulesService::isUrlOfNamedHostSeenOnSessionPage()`): a result
  showed its path (`→ /files/price.pdf`) or a full address of that host with the same path and query, in any spelling
  (`www.` or not, `http` or `https`, percent-encoded or not; the port must be the same, none = 80 = 443). The session
  page may since show an ad interstitial (`#google_vignette`): the links its results showed still count. The named
  host alone is not enough: some result of the session must have shown the address. A shown address counts only for
  its own host (a page cannot make an address of another host known), and an address a browser may read as another
  host has none (`BrowserOriginRulesService::extractHost()`: a backslash, a control character, user info). The rule
  is consent, not transport: ignoring the scheme only spares the operator's question; the fetch keeps its http(s)
  rules and the address guard checks every hop.
  The results are read as the model saw them (`BrowserAgentSessionsService::readShownTextsOfToolResult()`): ddd-agents
  stores a result as the JSON of its MCP response, where an address is JSON-escaped (`https:\/\/…`) and followed by
  `\n`, so before 0.10.2 no address of a stored result matched as shown in full. Every address a result names in full
  counts: the `navigated to` target and page address of a click or navigate answer, `Frames loaded:` (the frames an
  action loaded, `BrowserSessionAnswer::$frameUrls`), download addresses, the file address of a waiting page, links.

## Pictures with their text

- `browserListPictures` checks every argument before the renderer is called (`kinds` from
  `BrowserRendererContract::PICTURE_KINDS`, `minSize` 0 to `BrowserRendererContract::MAX_PICTURE_MIN_SIZE`, ids by
  `BrowserRendererContract::PICTURE_ID_PATTERN` (`a5`, a place `a5#2`), `picture` from
  `AgentWebPicturesMCPPackage::PICTURE_CHOICES`), then refuses a renderer without the feature
  (`BrowserAgentSessionsService::hasRendererFeature()`, `AgentWebPicturesMCPPackage::RENDERER_TOO_OLD_TEXT`). Request
  fields `BrowserSessionRequest::$kinds`, `BrowserSessionRequest::$minSize`, `BrowserSessionRequest::$ref`.
- The answer `BrowserSessionAnswer::$pagePictures` (`BrowserPagePictures`): entries `BrowserPageAsset` with
  `BrowserPageAsset::$context` (`BrowserPageAssetContext`: section, heading, caption, text, price, was, legend,
  before, after, hidden, link, mail, phone; a link only when http(s)), `BrowserPageAsset::$via` (card, caption,
  legend, before, after, order, hidden, alt, file; anything else is dropped), `BrowserPageAsset::$isWeak` (the `?`),
  `BrowserPageAsset::$layers` / `BrowserPageAsset::$layerIds` (the other layers of a hover swap: `stack with`),
  `BrowserPageAsset::$uses` (carousel copies: `3×`), `BrowserPageAsset::$isOffScreen` (an off-screen slide),
  `BrowserPageAsset::$top` (page order), `BrowserPageAsset::$attributeWords` (id, class and title words of the
  picture and its card: read by `match`, never shown); the cards without a picture as the set
  `BrowserPageAssetContexts`; the counts of what was not read. The lines of one answer are `BrowserPictureLines` of
  `BrowserPictureLine` (a picture or a card, `AgentWebPicturesMCPPackage::orderLinesByPlace()`).
- A line names where its name comes from: hover text as the field `hidden:`, a picture without any text
  (`AgentWebPicturesMCPPackage::VIA_FILE`) its file name as the field `file name:` (not repeated in the tail of
  `urls: name`; an inline `data:` picture has no file name and keeps `inline` in the tail).
- The alt shows on lines `via` alt, hidden and file (and without a `via`: `AgentWebPicturesMCPPackage::VIA_SHOWING_ALT`,
  `AgentWebPicturesMCPPackage::VIA_HIDDEN`), folded to one line and cut at 80 characters. When the hover text or the
  file name names the same person as the alt, the tail carries `alt confirms`
  (`AgentWebPicturesMCPPackage::ALT_CONFIRMS_MARKER`) right after `via`, so it is never cut with the text.
  `AgentWebPicturesMCPPackage::isNameConfirmedByAlt()` decides: both sides folded
  (`AgentWebPicturesMCPPackage::foldForNameMatch()`: case, the accents of Latin, Greek and Cyrillic letters only
  (U+0300–U+036F; the marks of other scripts tell names apart, `が` is not `か`; without intl no accent is dropped),
  `ß` → ss; `AgentWebPicturesMCPPackage::readNameTokens()`: words split at every non-letter, `ae`/`oe`/`ue` read as
  `a`/`o`/`u`), the words of the name one after the other within one part of the alt, whole words only, with at most
  a one-letter word (an initial) between two of them (`Jane M. Doe` confirms `Jane Doe`; `Jane Smith meets John Doe`
  or `Jane Maria Doe` does not); parts split at `|`, `,`, `;`, `/`, `·`, `:`, brackets and a dash between spaces. Conservative: an alt
  with a joining word (`AgentWebPicturesMCPPackage::NAME_CONNECTOR_WORDS`, `&`, `+`) confirms nothing; a one-word name
  must be the whole first part, not followed by a comma (`Anna` against `Anna and Ben`, `Anna, Ben` or `Portrait of
  Anna`: no marker); a name of more than `AgentWebPicturesMCPPackage::MAX_NAME_TOKENS` words is no name; a file name
  drops its extension and every word with a digit (`Jane-Doe-1.jpg` → jane doe). The renderer sets `via file` only
  for a picture with an empty alt, so the file-name marker shows only when a renderer passes both.
  Known misses (no marker, the line stays unsure; accepted, the rule errs to unsure): a title or middle word only in
  the name (`Dr. Jane Doe`, `Jane M. Doe` or `Jane Doe-Smith` against an alt `Jane Doe`); a full middle name only in
  the alt (`Jane Maria Doe`); an alt with a one-letter joining word as a word of a name (`Maria y Garcia`,
  `Sean O'Brien` and `Jane E. Doe` split into `o`, `e`); `Jürgen` against `Jurgen` matches only because `ue` and `ü`
  both read as `u`, so `Michael`/`Michal` and `Joe`/`Jo` meet too (the same picture naming two such people is not
  expected). A common word as the name (`Team` against `Team | Portrait`) is confirmed: alt and hover text agree,
  no other person is named. The marker is fixed text after `via`; an alt or hover text that spells it out sits
  inside its own field of the untrusted segment and gains its author nothing a matching alt would not.
  `AgentWebPicturesMCPPackage::LIST_GUIDANCE` keeps both unsure unless the list shows the same name as
  visible text or alt, says a line marked `alt confirms` is sure and its answer says the name is confirmed by the alt
  text (in the conversation's language), says an unchecked `?` line stays unsure and that a sheet or crop confirms no
  such name; the skill `Agent.Web.Downloads` says the same (`tests/Config/BrowserDownloadsSkillTextTest.php`).
- `match` runs in PHP (`BrowserPageAssetsFilter`, also over the context fields and the attribute words); the renderer
  never gets a pattern. Defaults live as constants on `AgentWebPicturesMCPPackage` (`DEFAULT_KINDS`, `DEFAULT_MIN_SIZE`
  48, `DEFAULT_LIMIT` 30, `MAX_LIMIT` 60, `PICTURE_NONE`, `URL_MODE_NAME`).
- Untrusted text: every line (headings, names, captions, alt, prices, file names, links) sits in ONE
  `ToolResultUntrustedSegments::wrap()` passage, each field folded to one line (`AgentWebPicturesMCPPackage::oneLine()`).
  Outside it: the header with the session's page address, the counts, the caller's own filter and what was not read;
  a page-supplied name there (the covering layer's `tag#id`) is wrapped on its own with
  `ToolResultUntrustedSegments::wrapSingleLine()`, as the click overlay text does.
- `picture` (`BrowserRendererContract::PICTURE_MODES`: `BrowserRendererContract::PICTURE_MODE_SHEET` tiles of the
  files, `BrowserRendererContract::PICTURE_MODE_CROP` each card as painted, `BrowserRendererContract::PICTURE_MODE_PAGE`
  the page area) is a second call (`markPictures`, request fields `BrowserSessionRequest::$picture` and `BrowserSessionRequest::$ids`, at most
  `BrowserRendererContract::MAX_MARKED_PICTURES`; answer `BrowserSessionAnswer::$markedPicture`, `BrowserMarkedPicture`).
  It is skipped for a blind model (`AIConversation::findEffectiveModelHasVision()`); only JPEG or PNG reach the model,
  cut into pieces of 1,500 px (`AgentWebPicturesMCPPackage::slicePicture()`). Without a list of the tab's page the
  renderer answers `BrowserRendererContract::REASON_NOT_LISTED`.
- `browserSaveAssets` takes place ids; `names` rename the held files by `BrowserCaptureFile::$assetId`
  (`AgentWebAssetsMCPPackage::applyFileNames()`). The renderer resolves a place only from its own list of the page (a
  caller sends ids, never addresses): when the place still shows the listed file it is saved as the element shows it;
  when the page swapped it, the listed file is taken from the buffer or fetched with the guarded fetch, else skipped
  `BrowserRendererContract::SKIP_REASON_MOVED`.
- `browserScreenshot` `marks` (`AgentWebBrowserMCPPackage::readScreenshotMarks()`, request field
  `BrowserSessionRequest::$marks`): picture ids or refs, not with `target: element`; the answer names
  `BrowserSessionAnswer::$markedIds` and `BrowserSessionAnswer::$unmarkedIds`.
- Outcome `web.picturesListed` (`BrowserDownloadOutcomesService::ACTION_PICTURES_LISTED`,
  `BrowserDownloadOutcomesService::buildOutcomeOfPictureList()`).

### Drift check of evaluation cases

`checkEvalPicturePageDrift` (`Presentation\Mcp\Client\Browser\Evals\BrowserEvalHarnessMCPPackage`, bound to no skill,
so no agent and no operator is offered it) answers ddd-agents' `drift` block of a case over a live page: number of
picture places and `BrowserEvalHarnessMCPPackage::buildContentHash()` (sorted distinct file names) against the gold's
`pictureCount` and `contentHash`. A call without `AgentToolCallProvenance::$isEvalHarnessCall` is refused
(`BrowserEvalHarnessMCPPackage::HARNESS_ONLY_TEXT`). The harness reaches it through
`Services\Browser\Agents\Evals\BrowserEvalHarnessPackagesProviderService` (ddd-agents' `AgentEvalHarnessPackagesProvider`);
that namespace is gated by `AgentBrowserModule::EVAL_HARNESS_PACKAGES_PROVIDER_CLASS`, so beside an older ddd-agents
it is neither a service nor loaded, and the drift check simply is not offered to the harness.

## Click downloads

Off by default: `AI.Browser.downloads.acceptClickDownloads` (`BrowserRendererService::acceptsClickDownloads()`),
`AI.Browser.downloads.maxDownloadBytes` (`BrowserRendererService::getMaxDownloadBytes()`, default
`BrowserRendererService::DEFAULT_MAX_DOWNLOAD_BYTES`), sent on the call that opens a session
(`BrowserSessionRequest::$acceptClickDownloads`, `BrowserSessionRequest::$maxDownloadBytes`,
`BrowserSessionRequest::opensSession()`). The renderer watches the file while it arrives and cancels it over the cap
(fails closed: a renderer that cannot watch the size refuses with `BrowserClickDownload::REASON_SIZE_UNWATCHABLE` and
leaves `clickDownloads` out of `/healthz` features, renderer/README.md › Click downloads), every hop of it passes the
address guard (a new window's too), and holds it; `act` answers `BrowserSessionAnswer::$clickDownloads`. A stored
one goes into the drive as a job (`<web root>/<domain>/files`); the type is read from the bytes, the name is
`sanitizeFileName()`'s (letters, digits, `.`, `-`, `_`). A refused one is named with its reason; the site's offered
name is shown escaped (`UnsafeNameCharacters`) inside the untrusted marks. Off or `SIZE_UNWATCHABLE`: the answer carries
`AgentWebBrowserMCPPackage::CLICK_DOWNLOADS_OFF_GUIDANCE` (save by address with `saveWebFile`).
A click with `download: true` that started no download: `BrowserAgentAnswersService::buildNoClickDownloadText()`.
When the address changed only its fragment (`BrowserAgentAnswersService::findFragmentOnlyChange()`, e.g.
`#google_vignette`) or the renderer names a layer the click made appear over the viewport (`act` `overlay {kind:
iframe|layer, tag, id}`, renderer ≥ 0.10.1: an iframe, a fixed element, an open dialog or an `aria-modal` element
covering ≥ 85 % of the viewport at its centre; `BrowserSessionAnswer::$overlayKind` with
`BrowserRendererContract::OVERLAY_KIND_IFRAME` / `BrowserRendererContract::OVERLAY_KIND_LAYER`,
`BrowserSessionAnswer::$overlayElement`), the line is `BrowserAgentAnswersService::CLICK_OPENED_OVERLAY_TEXT`: the
click opened an overlay (likely an ad interstitial); close it (Escape or its close button) and click again, or save
the file with `saveWebFile` and the link's ref. For Google's ad vignette (the new fragment starts with
`BrowserAgentAnswersService::GOOGLE_VIGNETTE_FRAGMENT`, `google_vignette`) the line adds
`BrowserAgentAnswersService::GOOGLE_VIGNETTE_TEXT`: if Escape and a second click do not reach the file, open the page
again without the fragment (`browserNavigate` to the page's address without it,
`BrowserAgentAnswersService::removeFragment()`, in the untrusted marks; shown in full, so the navigation needs no
operator question). Nothing clicks into an ad frame. Otherwise `BrowserAgentAnswersService::NO_CLICK_DOWNLOAD_TEXT`.
Page strings (fragment, element, address) stand in the untrusted marks. Nothing site-specific beyond naming the
fragment.

A click with `download: true` sends `BrowserSessionRequest::$expectDownload` (renderer ≥ 0.10.2): the renderer waits
up to `RENDER_CLICK_DOWNLOAD_WAIT_MS` (15 s, capped by the act deadline) for a download that starts late — a waiting
page ("Downloading…, please wait", often in an iframe) whose script starts it seconds later, from a frame or a popup —
and takes a file the click's navigation answered (attachment, or no HTML: a PDF Chrome shows in its viewer, since it
runs headed) as the download, by the guarded fetch (no cookies, ending before the act deadline) under the same caps; in a frame
other than the main frame a picture, text, a script, JSON or XML counts only as an attachment (an ad frame's pixel is no
download)
(renderer/README.md › Click downloads › A click that should download). The answer's
`BrowserSessionAnswer::$clickDownloadWait` (`BrowserClickDownloadWait`: `state` download / fileResponse / none,
`waitedMs`, `waitingPage`, `fileUrl`): with `BrowserClickDownloadWait::startedNoDownload()` and no overlay, the line is
`BrowserAgentAnswersService::NO_DOWNLOAD_YET_WAITING_PAGE_TEXT` (a waiting page) or
`BrowserAgentAnswersService::NO_DOWNLOAD_WITHIN_WAIT_TEXT`, followed by
`BrowserAgentAnswersService::FILE_ADDRESS_OF_WAITING_PAGE_TEXT` when the renderer named the file's address (in the
untrusted marks; a result that shows it in full makes it known for `saveWebFile`). Renderer ≥ 0.10.3: while a
navigation of the click has not answered (a slow server, a file built before its first byte) the renderer waits on up
to the act deadline less 10 s, and the click does not wait for its navigation to commit (no `ACTION_TIMEOUT` from a
slow file server); when still nothing came, `BrowserClickDownloadWait::$pendingUrl` adds
`BrowserAgentAnswersService::PENDING_CLICK_NAVIGATION_TEXT` (the address had not answered; a download it starts later
is named in the next browser action's answer), `BrowserClickDownloadWait::$failedUrl` / `BrowserClickDownloadWait::$failure` add
`BrowserAgentAnswersService::FAILED_CLICK_NAVIGATION_TEXT` (the request failed, with Chrome's error).

**No download is silent.** Every download an answer carries is named, whatever the tool: `browserClick` saves a
stored one and names a refused one; `browserNavigate`, `browserPressKey`, `browserType`, `browserSelectOption` and
`browserScroll` name them through `AgentWebBrowserMCPPackage::appendDownloadsNotSaved()` (a download a page began
after the click's answer arrives with the next action): a refused one as
`AgentWebBrowserMCPPackage::buildRefusedDownloadLine()` (name and address as page text, the renderer's reason —
`TOO_LARGE` when the size watch cancelled it, `SESSION_DOWNLOAD_LIMIT`, `BLOCKED`, `TIMEOUT`, … — and its sentence), a
stored one as `AgentWebBrowserMCPPackage::buildHeldDownloadLine()` (`AgentWebBrowserMCPPackage::HELD_DOWNLOAD_NOT_SAVED_TEXT`: held by the
browser, not saved; only a click with `download: true` saves). A download to another host (a link, a redirect, a new
window) reaches the renderer's listener like one of the same host (renderer integration suite, a 100 MiB
`application/octet-stream` with `Content-Length`).

## Uploads into a web form

Off by default: `AI.Browser.sessions.allowFileUploads` (`BrowserRendererService::allowsFileUploads()`, sent when a
session opens as `BrowserSessionRequest::$allowFileUploads`), `AI.Browser.sessions.maxUploadBytes`
(`BrowserAccessService::getMaxUploadBytes()`), feature `BrowserRendererContract::FEATURE_FILE_UPLOADS`.
`browserClick` `upload` takes 1–`BrowserAgentSessionsService::MAX_UPLOAD_FILES_PER_CLICK` files of the own drive:
read by the drive store under the call's rights, the operator's yes bound to the files and the page's host (no
question only when operator messages name every file and that host:
`BrowserOriginRulesService::isHostNamedByOperator()`), because the page's scripts can read a chosen file at once. The
name the page sees is `BrowserAgentSessionsService::buildUploadFileName()` (Core's unsafe name characters removed).
The bytes go in `upload` calls (`BrowserRendererContract::SESSION_ACTION_UPLOAD`) of
`BrowserRendererContract::UPLOAD_CHUNK_BYTES` (45,000 bytes, base64 inside the 64 KB body): `BrowserSessionRequest::$fileName`,
`BrowserSessionRequest::$mimeType`, `BrowserSessionRequest::$uploadId`, `BrowserSessionRequest::$offset`,
`BrowserSessionRequest::$content`, `BrowserSessionRequest::$final`; answers `BrowserSessionAnswer::$uploadId`,
`BrowserSessionAnswer::$uploadComplete`, a refusal's `BrowserSessionAnswer::$reasonMessage`. The click passes
`BrowserSessionRequest::$uploadIds` and answers `fileChoosers[]` (`BrowserFileChooserOutcome`). A form's submission
asks again; a session opened before the switch answers `UPLOADS_OFF` (open a new one).

## Limits

The renderer reads every limit from its environment (`RENDER_*`, renderer/README.md › "Environment" › "Limits", feature
`BrowserRendererContract::FEATURE_CONFIGURABLE_LIMITS`; per-request caps `BrowserRendererContract::FEATURE_REQUEST_CAPS`).
Raise the tab limit with `RENDER_SESSION_MAX_TABS` (default 6) on the session deployment, then measure the pod's
memory. PHP keeps what the renderer names (`BrowserRendererService::rememberSessionLimits()`,
`BrowserSessionAnswer::$sessionLimits`, `BrowserRendererService::findRendererLimit()` with
`BrowserRendererService::RENDERER_LIMIT_MAX_TYPED_CHARS` / `BrowserRendererService::RENDERER_LIMIT_SNAPSHOT_MAX_CHARS`):
`browserType` refuses over `BrowserRendererService::findRendererMaxTypedCharacters()`
(`BrowserAgentSessionsService::findMaxTypedTextCharacters()`), a snapshot page is cut at
`BrowserRendererService::findRendererSnapshotMaxCharacters()` (`BrowserRendererContract::LEGACY_SNAPSHOT_MAX_CHARS`
for an older renderer). `AI.Browser.files.maxFileBytes` (`BrowserRendererService::getMaxFileBytes()`, default
`BrowserRendererService::DEFAULT_MAX_FILE_BYTES`) goes as `BrowserSessionRequest::$maxFileBytes` on every call that
stores files (`BrowserSessionRequest::storesFilesUnderFileCap()`).

## PDF over HTTP (page reader)

`AI.Browser.pageText.httpContentTypes` (`BrowserWebPageTextSourceService::getHttpContentTypes()`, allowed
`BrowserWebPageTextSourceService::SUPPORTED_HTTP_CONTENT_TYPES`) with `BrowserWebPageTextSourceService::PDF_CONTENT_TYPE`:
the bytes through `GuardedHttpFetchService` (every hop guarded) up to `httpMaxDocumentBytes`
(`BrowserWebPageTextSourceService::DEFAULT_HTTP_MAX_DOCUMENT_BYTES`; a cut PDF answers `TOO_LARGE`), the text by
ddd-agents' document extraction (poppler as an `IsolatedProcess`), pages as markdown
(`BrowserWebPageTextSourceService::buildPdfMarkdown()`). poppler-utils in the image that runs the agent.

## Trigger questions

- "Save the logo of a website" → `browserFindLogo`, section "Saving what the page shows".
- "Download a file behind a button" → `browserClick` `download: true`, section "Click downloads".
- "The agent should upload a file into a web form" → section "Uploads into a web form".
- "Raise the browser tab limit" → `RENDER_SESSION_MAX_TABS`, section "Limits".
