# Knowledge check 0.10.1

Version: 0.10.1
Since: v0.10.0

## Changelog entries

- feat(renderer): the `act` answer of a click names a layer the click made appear over the whole viewport: `overlay {kind: iframe|layer, tag, id}` (an iframe such as an ad interstitial, a fixed element, an open dialog or an `aria-modal` element covering ≥ 85 % of the viewport at its centre; left out otherwise). — README › Renderer contract (`act` … `overlay?`); renderer/README.md; references/web-tooling.md › Click downloads.
- fix: a click with `download: true` that started no download but opened an overlay says so. The answer said "the link opened a page" after a click that ended on `…#google_vignette`; now: "No download started: the page opened an overlay (…). Close it (e.g. browserPressKey Escape, or click its close button) and click again, or save the file with saveWebFile and the link's ref." Detected from a fragment-only change of the address (`BrowserAgentAnswersService::findFragmentOnlyChange()`) or the renderer's `overlay` (`BrowserSessionAnswer::$overlayKind`, `$overlayElement`); `BrowserAgentAnswersService::buildNoClickDownloadText()`. — references/web-tooling.md › Click downloads; agent skill `Downloads.md`.
- fix: an address of a host the operator named that the session's page linked is known in any spelling. A file link is shown in full (`→ https://www.example.com/files/a.pdf`, WordPress content links are absolute, often `http://`), and the rule matched such an address only character by character: `saveWebFile` on the same file without `www.`, with the other scheme or percent-decoded asked the operator. Host and path count now (`BrowserOriginRulesService::isUrlOfNamedHostSeenOnSessionPage()`); the named host alone is still not enough. The port must be the same; ignoring the scheme only spares the operator's question, the fetch and the address guard keep their rules. — references/web-tooling.md › Saving what the page shows (known address: spelling, port, consent not transport).
- fix: an address a browser may read as another host than PHP's `parse_url()` has no host for the origin rules (`BrowserOriginRulesService::extractHost()`: a backslash, a control character, user info): the model address `https://evil.example\@example.com/` counted as the start page of a named `example.com`, while Chrome loads `evil.example`. The start page of a named host counts only on the default port. — references/web-tooling.md › Saving what the page shows (`BrowserOriginRulesService::extractHost()`); SKILL.md rule 3.
- fix: answers name a download only by its id `dl-N`, never by the number of its background job. A model quoted "Job #18" to the operator instead of `dl-38` after `saveWebPage parts:["all"]`: the result said "background job #18" (`BrowserDownloadAnswersService::BACKGROUND_JOB_SENTENCE` now takes `dl-N`), the platform note carried ddd-agents' sentence with `job #18` (now `BrowserDownloadAnswersService::DETACHED_GUIDANCE` with `dl-N`), and a stop reason named `#18 «label»` (now the label). `BrowserDownloadAnswersService::findDownloadKeyOfJob()` finds the id of a job's download. — references/web-downloads.md (answer table: `BACKGROUND_JOB_SENTENCE`, `DETACHED_GUIDANCE`); agent skill `Downloads.md`.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserAgentAnswersService::CLICK_OPENED_OVERLAY_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::NO_CLICK_DOWNLOAD_TEXT` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::buildNoClickDownloadText()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserAgentAnswersService::findFragmentOnlyChange()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::DETACHED_GUIDANCE` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadAnswersService::findDownloadKeyOfJob()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserRendererContract::OVERLAY_KIND_IFRAME` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserRendererContract::OVERLAY_KIND_LAYER` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$overlayElement` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserSessionAnswer::$overlayKind` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `0bbe29d`, `ead79ef`, `0f45e56`, `f5f45e1`, `397f734` since v0.10.0 reviewed adversarially against
  the code and the standards (`ddd-standards`, `ddd-untrusted-input-specialist`); two fixes of this pass (below).
  `ddd-knowledge-check release --since v0.10.0`: 10 new symbols, 10 named, 0 left out, 0 not named. phpunit 232
  tests; renderer `npm test` 117 of 117. Persistence untouched: no integration run on MariaDB / PostgreSQL needed.
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — references
  `web-tooling.md` (known address in any spelling, port, parser-differential hosts, overlay of a click) and
  `web-downloads.md` (download answers by `dl-N`). The `description` already names click downloads, origin rules with
  owner consent and `CONSENT_REQUIRED`: no change needed.
- References and READMEs updated: README › Renderer contract (`act` `overlay?`); renderer/README.md (`overlay`); agent
  skill `config/app/AI/Skills/Agent/Web/Downloads.md` (name a download by `dl-N`); CHANGELOG.
- Stale knowledge removed: web-downloads.md no longer says the running answer carries ddd-agents' sentence with the
  job's number; earlier CHANGELOG entries that quote "background job #N" describe their own release and stay.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "The agent clicked a download button and only got an ad interstitial (#google_vignette), what now?" →
     `ddd-module-agent-browser-specialist` (description: click downloads) → references/web-tooling.md › Click
     downloads (`CLICK_OPENED_OVERLAY_TEXT`, renderer `overlay`).
  2. "saveWebFile asks the operator for a PDF the page linked, only without www." →
     `ddd-module-agent-browser-specialist` (origin rules with owner consent) → references/web-tooling.md › known
     address (`isUrlOfNamedHostSeenOnSessionPage()`).
  3. "The agent told the operator 'Job #18' instead of the download id" → `ddd-module-agent-browser-specialist` (web
     downloads, getWebDownload) → references/web-downloads.md (`DETACHED_GUIDANCE`, `findDownloadKeyOfJob()`).

## Findings of this pass

1. Fixed (`fix:` commit): the origin rules read a model address's host with `parse_url()`, which takes
   `https://evil.example\@example.com/` for `example.com` while Chrome reads the backslash as a slash and loads
   `evil.example`. Such an address counted as the start page of a named host (a 0.10.0 rule) and, with this release,
   as a file the session page linked: the operator question fell away for another host. `extractHost()` now gives no
   host for a backslash, a control character or user info (the operator is asked). The known-address rule also
   compares the port (none = 80 = 443), and a bare start page counts only on the default port. Tests:
   `BrowserWebToolingRulesTest::testAnAddressOfAnotherHostNeverCountsAsLinkedBySessionPage()` (red before the fix).
2. Fixed (`fix(renderer):` commit): the overlay read before a click was also placed in `navigateTab()`, which has no
   `request` and no `page`: every `navigate` threw `request is not defined` (HTTP 500), the defect 0.10.0 had fixed.
   The read stays in the click path; a unit test runs `navigateTab()` on a stubbed tab.
3. Verified: the looser matching compares the lower-cased host without `www.` on both sides, so `www.evil-example.com`,
   `example.com.evil.net`, an IDN look-alike and a trailing dot (`example.com.`, asked) never match; a shown address
   counts only for its own host, so a page that plants an escaped (JSON `\/`, HTML `&amp;`) address can make only an
   address of the named session host known. Scheme-insensitivity is consent, not transport: the fetch keeps its http(s)
   rules and the address guard checks every hop (now said in references/web-tooling.md and the method's doc).
4. Verified: overlay detection is generic (the element at the viewport's centre and its ancestors: an iframe, a fixed
   element, an open dialog or `aria-modal` covering ≥ 85 %; a layer that covered the page before the click is not
   named); the only site name is the fragment `#google_vignette` in texts and tests. Page strings (fragment, tag, id)
   are clipped and stand in the untrusted marks.

## Open points

- The renderer integration suite (against the image) was not run in this pass; it covers `navigate` and should run
  against the 0.10.1 image before the tag.
- A click that navigates to a page with a full-viewport fixed wrapper reports that wrapper as `overlay`; the answer
  then says "opened an overlay" only when no download started, a misleading but harmless next-move hint.
