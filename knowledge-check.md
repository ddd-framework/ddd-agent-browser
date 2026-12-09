# Knowledge check 0.10.2

Version: 0.10.2
Since: v0.10.1

## Changelog entries

- fix(renderer): a click with `download: true` waits for a download that starts late. A download button that led to a waiting page ("Downloading…, please wait", in an iframe) whose script starts the download seconds later answered at once with no download and no hint. `act` takes `expectDownload` (sent by `browserClick` with `download: true`, `BrowserSessionRequest::$expectDownload`): once the click settled without a download, the renderer waits up to `RENDER_CLICK_DOWNLOAD_WAIT_MS` (new, 15,000; capped by the `act` deadline less 10 s), polling every 250 ms, for a download event (the tab, its frames, a popup) or a navigation of the click whose response is a file (`Content-Disposition: attachment`, or no HTML). The answer names `downloadWait {state, waitedMs, waitingPage, fileUrl}` (`BrowserSessionAnswer::$clickDownloadWait`, `BrowserClickDownloadWait`). — renderer/README.md › Click downloads › A click that should download; references/web-tooling.md › Click downloads; README › Renderer contract (`act` `expectDownload`)
- fix(renderer): a click with `download: true` that navigates to a PDF stores the PDF. Chrome runs headed and showed the PDF in its viewer: the answer said "navigated to …file.pdf" and nothing was downloaded. The file a click's navigation answered becomes the download by the guarded fetch (address guard on every hop, no cookies; the tab's network buffer holds the viewer's document, not the file), under the download caps, fail closed (`via: "navigation"`). No Chrome preference (`plugins.always_open_pdf_externally`): it needs a persistent profile per session and would turn every PDF a session only reads into a download. In a frame other than the main frame a picture, plain text, a script, a style, JSON or XML counts only as an attachment (an ad frame's tracking pixel ended the wait as a bogus download), and the fetch ends before the `act` deadline (at most `RENDER_DOWNLOAD_WAIT_MS`, never past the deadline less 5 s; `TIMEOUT` instead of an `act` answer lost to the deadline). — renderer/README.md › A click that should download (frame types, fetch timeout); references/web-tooling.md › Click downloads; references/web-downloads.md › Troubleshooting
- feat: when nothing came within the wait, the answer says "No download started yet: the page shows a waiting page; the download may start later." and, when the page names the file (an address of the click's navigations, a meta refresh or a file link in the frames it loaded), "The file's address appears to be <address> — save it with saveWebFile." (the address as page text; `BrowserAgentAnswersService::NO_DOWNLOAD_YET_WAITING_PAGE_TEXT`, `NO_DOWNLOAD_WITHIN_WAIT_TEXT`, `FILE_ADDRESS_OF_WAITING_PAGE_TEXT`). — references/web-tooling.md › Click downloads; references/web-downloads.md (tools table, Troubleshooting); README › browserClick
- feat(renderer): `act` names the frames an action loaded (`frameUrls[]`, at most 5, http(s) only; `BrowserSessionAnswer::$frameUrls`); the click answer shows them as `Frames loaded: …` in the untrusted marks. — README › Renderer contract (`frameUrls`); renderer/README.md (`act` table); references/web-tooling.md › known address
- fix: an address a result showed in full counts as shown for the known-address rule. ddd-agents stores a tool result as the JSON of its MCP response, where an address is JSON-escaped (`https:\/\/…`) and followed by `\n`: neither the full-address rule nor the named-host rule of 0.10.1 matched, so `saveWebFile` on exactly the address a click answer named as its navigation target, on the host the operator named, still asked the operator. The results are read as the model saw them (`BrowserAgentSessionsService::readShownTextsOfToolResult()`: the text parts and the structured content, beside the stored text). The 0.10.1 protections stay: same host as named (`www.` or not), same port, no host for an address with a backslash, user info or a control character. — references/web-tooling.md › known address; references/web-downloads.md › Troubleshooting

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserAgentAnswersService::FILE_ADDRESS_OF_WAITING_PAGE_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::NO_DOWNLOAD_WITHIN_WAIT_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::NO_DOWNLOAD_YET_WAITING_PAGE_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentSessionsService::readShownTextsOfToolResult()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserClickDownloadWait` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserClickDownloadWait.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$clickDownloadWait` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$frameUrls` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionRequest::$expectDownload` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionRequest.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `49e7119`, `1279b50`, `2fb247e` since v0.10.1 reviewed adversarially against the code and the
  standards (`ddd-standards`, `ddd-untrusted-input-specialist`); one renderer fix and one test of this pass (below).
  `ddd-knowledge-check release --since v0.10.1`: 8 new symbols, 8 named, 0 left out, 0 not named. phpunit 237 tests;
  renderer `npm test` 123 of 123; image rebuilt with `--no-cache`, integration suite 26 of 26. Persistence untouched:
  no MariaDB / PostgreSQL run needed.
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — references
  `web-tooling.md` (the wait for a late download, the navigated PDF, frame types, `readShownTextsOfToolResult()`) and
  `web-downloads.md` (tools table, three troubleshooting rows). The `description` already names click downloads,
  `saveWebFile`, the origin rules with owner consent and the renderer image: no change needed.
- References and READMEs updated: README › browserClick and Renderer contract (`expectDownload`, `downloadWait`,
  `frameUrls`); renderer/README.md (`act` table, "A click that should download", `RENDER_CLICK_DOWNLOAD_WAIT_MS`);
  CHANGELOG.
- Stale knowledge removed: none found; the 0.10.1 known-address text stays true and now says stored results are read
  as shown. No other package links the changed sections.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "browserClick with download: true on a download button only says the page shows 'Downloading, please wait' and
     nothing lands in the drive" → `ddd-module-agent-browser-specialist` (click downloads) → references/web-tooling.md
     › Click downloads (`expectDownload`, `RENDER_CLICK_DOWNLOAD_WAIT_MS`, `FILE_ADDRESS_OF_WAITING_PAGE_TEXT`).
  2. "The agent clicked a PDF link with download: true and the answer says 'navigated to …pdf' but no file was saved"
     → `ddd-module-agent-browser-specialist` (click downloads, renderer image must match) →
     references/web-downloads.md › Troubleshooting (renderer before 0.10.2).
  3. "saveWebFile asks the operator for the exact address the click answer just named" →
     `ddd-module-agent-browser-specialist` (origin rules with owner consent) → references/web-tooling.md › known
     address (`BrowserAgentSessionsService::readShownTextsOfToolResult()`).

## Findings of this pass

1. Fixed (`fix(renderer):` commit `8cebd55`): any non-HTML navigation response of any frame ended the wait as the
   download — an ad frame's tracking pixel (`image/gif`) or a text frame on the very waiting pages this release
   targets became a bogus download and the real file was not waited for. In a frame other than the main frame a
   picture, plain text, a script, a style, JSON or XML now counts only as an attachment
   (`FRAME_PAGE_PART_TYPE_PATTERN`); unit test in `renderer/test/downloads.test.mjs`.
2. Fixed (same commit): the guarded fetch of the navigated file had a fixed 30 s timeout while the wait may already
   have used the act deadline less 10 s: the act answered `TIMEOUT` and the stored file was lost to the answer. The
   fetch now ends at the act deadline less 5 s (`navigatedFileFetchTimeoutMs()`, at least 1 s, `TIMEOUT` fail closed).
3. Verified, guarded fetch: every hop is classified by the address guard and the connect goes only to the checked
   public address (`publicOnlyLookup`), at most 5 redirects; a declared or streamed size over the cap → `TOO_LARGE`
   (session / store caps mapped to their reasons), a 3xx without `Location` → no body → `FAILED`; no cookies or
   credentials. The fetched URL is the final URL of a navigation the page made (`response.url()`); a page can make a
   frame navigate anywhere public, but then it only gets what the browser already loaded, through the same guard. The
   bytes reach PHP like a click download: type from the bytes (`BrowserFileSinksService::detectContentType()`), name
   via `sanitizeFileName()`.
4. Verified, the file address line: `fileUrl` and `frameUrls` are http(s)-only and clipped in PHP
   (`BrowserSessionAnswer`), both shown through `ToolResultUntrustedSegments::wrapSingleLine()`; the sentence around
   them is the package's own constant.
5. Verified, known-address rule: decoding yields exactly the text the model saw. The path rule still needs the model
   address's own host = the session page's host = a host the operator named, the same port, and `extractHost()` (no
   host for backslash, user info, control characters) on both the model address and every shown address; a decoded
   `\u0040` / `\u005c` / a look-alike host shows no path of the named host. New test
   `AgentWebDownloadsOriginRuleTest::testEscapesInAStoredResultMakeNoAddressOfTheNamedHostKnown()`. The full-address
   rule was already met by the JSON-escaped spelling (`buildUrlForms()`); decoding widens it only by the unescaped
   spelling of the same string.
6. Verified, the wait loop: bounded by `clickDownloadWaitMs()` (act deadline less 10 s), polls every 250 ms, stops on
   a closed tab; the context `response` listener is removed in `finally`; actions of a session run one at a time
   (`BrowserSession::run()` queue), so no other action shares the tab during the wait.

## Open points

- After an act `TIMEOUT` the work keeps running while the queue moves on (pre-existing for every action); a late
  download can then land in the next action's answer. The fix above keeps this release's fetch inside the deadline.
- The User-Agent of the navigated-file fetch is read with `page.evaluate()` (as the logo and asset fetches do): a page
  can change it; an invalid header value makes the fetch fail (`FAILED`), nothing more.
- `guardedFetch` connects with `rejectUnauthorized: false` (pre-existing, shared with asset fetches): the file of a
  navigation is not TLS-verified although the browser verified the page. Worth a decision in a later release.
