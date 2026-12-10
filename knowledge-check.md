# Knowledge check 0.13.0

Version: 0.13.0
Since: v0.12.0

## Changelog entries

- **feat(agents): `browserListPictures`** (`AgentWebPicturesMCPPackage`, `agent.web.downloads.pictures`). Covered by
  references/web-tooling.md › "Pictures with their text": the feature commit had a short section, which this pass
  rewrote. It now covers argument checks before the renderer call, the answer's value objects, the untrusted passage,
  the second `markPictures` call, saves by place, screenshot `marks` and the outcome. Also covered by the table row in
  "Saving what the page shows" (feature commit; this pass qualified the route constants), the web-downloads.md tool
  table (new row in this pass), SKILL.md's Tools row (feature commit), the README tool table and renderer contract
  table (feature commit), and the agent skills `Agent.Web.Downloads` and `Agent.Web.Browser` (feature commit).
  - Place ids `a5` / `a5#2`, `via`, `?`, the not-read header, `kinds`, `minSize`, `match` in PHP, `picture` with the
    blind-model rule: all in web-tooling.md.
  - Outcome `web.picturesListed`: added in this pass to web-tooling.md, web-downloads.md › "The conversation view" and
    SKILL.md's Conversation view row.
- **feat(agents): `browserSaveAssets` place ids and `names`, `MOVED`**: web-tooling.md (the save path: ids only, the
  renderer resolves the place from its own list, buffer or guarded fetch, else `MOVED`), web-downloads.md tool row
  (stale in the feature commit: no place ids, no `names`, no `MOVED`; fixed in this pass), README, agent skill
  `Agent.Web.Downloads`.
- **feat(agents): `browserScreenshot` `marks`**: web-tooling.md, README renderer table, agent skill `Agent.Web.Browser`.
- **Shared filter DTO, value objects and contract constants**: web-tooling.md (every symbol below). The DTOs are left
  out by `knowledge-check.json` (`*RequestDto`).
- **Renderer: `pictures`, `markPictures`, deadlines, read budget, lazy-load scroll, drawing page, `npm run test:local`**:
  renderer/README.md › "Pictures with their text" and the env table (feature commit; checked in this pass and still
  correct); README renderer contract table.
- **feat(evals): `checkEvalPicturePageDrift`**: web-tooling.md › "Drift check of evaluation cases" (feature commit;
  this pass added the harness-only refusal, the gating and what happens beside an older ddd-agents); SKILL.md › new
  symptom row.
- **Skills `Agent.Web.Downloads` / `Agent.Web.Browser`**: the agent skill files themselves (feature commit).

## New symbols

| Symbol | Knowledge |
|---|---|
| `AgentWebPicturesMCPPackage` and its constants and helpers | references/web-tooling.md, SKILL.md (Tools row) |
| `BrowserPagePictures`, `BrowserPageAssetContext`, `BrowserPageAssetContexts`, `BrowserPictureLine`, `BrowserPictureLines`, `BrowserMarkedPicture` | references/web-tooling.md (the last four added in this pass) |
| `BrowserPageAsset::$context`, `$via`, `$isWeak`, `$layers`, `$layerIds`, `$uses`, `$isOffScreen`, `$top`, `$attributeWords` | references/web-tooling.md (added in this pass) |
| `BrowserSessionAnswer::$pagePictures`, `$markedPicture`, `$markedIds`, `$unmarkedIds` | references/web-tooling.md (the last three added in this pass) |
| `BrowserSessionRequest::$minSize`, `$picture`, `$marks` | references/web-tooling.md (added in this pass) |
| `BrowserRendererContract::FEATURE_PICTURE_CONTEXT`, `SESSION_ACTION_PICTURES`, `SESSION_ACTION_MARK_PICTURES`, `PICTURE_KINDS`, `PICTURE_MODES`, `PICTURE_MODE_SHEET`, `PICTURE_MODE_CROP`, `PICTURE_MODE_PAGE`, `PICTURE_ID_PATTERN`, `MAX_MARKED_PICTURES`, `MAX_PICTURE_MIN_SIZE`, `REASON_NOT_LISTED`, `SKIP_REASON_MOVED` | references/web-tooling.md (all but the first added or qualified in this pass) |
| `BrowserAgentSessionsService::hasRendererFeature()` | references/web-tooling.md (added in this pass) |
| `BrowserDownloadOutcomesService::ACTION_PICTURES_LISTED`, `buildOutcomeOfPictureList()` | references/web-tooling.md (added in this pass) |
| `AgentWebAssetsMCPPackage::applyFileNames()`, `AgentWebBrowserMCPPackage::readScreenshotMarks()` | references/web-tooling.md |
| `BrowserEvalHarnessMCPPackage` (with `buildContentHash()`, `HARNESS_ONLY_TEXT`), `BrowserEvalHarnessPackagesProviderService`, `AgentBrowserModule::EVAL_HARNESS_PACKAGES_PROVIDER_CLASS` | references/web-tooling.md › Drift check (the constant added in this pass) |
| `PagePicturesListRequestDto`, `PageAssetsFilterRequestDto`, `PageAssetsSaveRequestDto::$names`, `BrowserScreenshotRequestDto::$marks`, `EvalPicturePageDriftRequestDto`, `EvalPicturePageDriftResponseDto` | left out by `knowledge-check.json` (`*RequestDto`, `*ResponseDto`: the tool's generated schema); the fields are named in README and web-tooling.md |

`knowledge-check.json`: new consistency exception `AgentEvalHarnessPackagesProvider`. It is ddd-agents' harness port,
newer than this package's ddd-agents floor (0.46.0), so the installed vendor does not declare it.

## Knowledge pass (a fresh session, not the one that built the change)

- Status: `143adb0` since v0.12.0 reviewed against the code and `## Unreleased` by a session that did not build it.
  **One blocking code finding (below): fix it before the tag.**
- **Developer skill:**
  - The pictures section of web-tooling.md is rewritten: it now names every new symbol and states the untrusted,
    vision and save rules.
  - The web-downloads.md tool table gained a `browserListPictures` row, and its `browserSaveAssets` row now names
    place ids, `names` and `MOVED`.
  - `web.picturesListed` is added to the outcome lists.
  - Two symptom rows are added to SKILL.md: "renderer too old" / `NOT_LISTED` / `MOVED` / `?`, and the drift check
    that never runs.
  - The "not offered" row now names `pictureContext`.
  - `metadata.version` is 0.13.0.
- **Skill description:** `browserListPictures` and the trigger "pictures with names" are added. The description was
  shortened elsewhere to stay at 1,022 characters (quoted, no `#`). No new skill.
- **Stale knowledge:** the `browserSaveAssets` row in web-downloads.md was stale (fixed). "Assets: ids match
  `ASSET_ID_PATTERN`" still holds for `browserListAssets`. The renderer README section and env table match the code
  (`RENDER_PICTURES_BUDGET_MS` 45,000; deadlines 60,000).
- **ddd-standards / untrusted input:** no token, link format, secret, setting or env variable of PHP; the renderer env
  `RENDER_PICTURES_BUDGET_MS` / `RENDER_DEADLINE_*_MS` are deployment limits like the existing `RENDER_*`.
  - (a) Page text in the answer: every line sits in ONE `ToolResultUntrustedSegments::wrap()` passage, each field
    folded to one line (`oneLine()`). This covers headings, names, captions, alt, prices, hover text, legends, file
    names, links, mail, phone and section headings. `via` is reduced to `[a-z]{1,12}`. Ids and `layerIds` must match
    `PICTURE_ID_PATTERN`, and a context link must be http(s).
    **BLOCKING:** `src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php:337` prints
    `covered by <tag>#<id>` in the header, outside the passage. The value comes from
    `BrowserSessionAnswer.php` `readPagePictures()`: the covering element's DOM `id`, page-controlled, ≤ 60 characters,
    not folded. The same value in the click overlay text is wrapped with `ToolResultUntrustedSegments::wrapSingleLine()`
    (`BrowserAgentAnswersService.php:284`). Fix: wrap it the same way, and add a test
    with an id that carries a closing mark or a newline. web-tooling.md already states the fixed rule.
    Not blocking: `buildMarkedPictureLine()` and the screenshot header print renderer-generated ids and reasons
    (renderer echoes of validated ids, reasons ≤ 20 characters).
  - (b) No bytes by default (`picture` defaults to `none`). With `picture`, a conversation whose model has no image
    input gets a text line only, and the renderer is not called (`AgentWebPicturesMCPPackage.php:214`, test
    `testAPictureIsASecondCallForTheAskedIdsAndNeverForABlindModel`). Only PNG or JPEG (detected by
    `RasterImageDecoder::detectFormat()`) is sliced and sent. Not blocking: a call without a conversation (a direct or
    harness call) gets the picture, because no model is known there.
  - (c) `checkEvalPicturePageDrift` refuses unless `AgentToolCallProvenance::$isEvalHarnessCall`, which only
    ddd-agents' `forEvalHarness()` factory sets (test
    `testACallThatIsNoHarnessCallOrLacksTheGoldOrMeetsAnOldRendererIsRefused`). The package is bound to no skill.
    ddd-agents adds harness packages only in `AgentEvalRunnerService::getHarnessPackageClasses()`. The answer carries
    counts and hashes, no page text.
  - (d) Beside ddd-agents 0.46.0 (installed here, without the port):
    `AgentBrowserModule::isClassOfAnInactivePart(BrowserEvalHarnessPackagesProviderService)` is true, so Core's
    `ModuleCompilerPass` neither registers nor loads it. `BrowserEvalHarnessMCPPackage` itself stays active but uses
    only floor-level API (`$isEvalHarnessCall` exists in 0.46.0). The suite passes with the provider test skipped.
  - (e) `saveAssets` by place takes ids only (validated on both sides: `/^a\d{1,7}(#\d{1,3})?$/`, trimmed in PHP). The
    renderer resolves a place from its own `tab.pictureList` of the current navigation. A `#` id without a listed place
    is `NOT_FOUND`. The live element's addresses are compared with the listed file. On a mismatch, only the listed
    `largestUrl` / `url` are tried: the buffer first, then `guardedFetch` (unchanged, same SSRF guard, cap
    `maxFileBytes`, 10 s). Lazy addresses read from `data-src` are http(s) only (`readLazyAddressesInPage`). Page
    addresses are page-controlled in any case; the guard is what protects. `names` go through
    `BrowserFileSinksService::sanitizeFileName()`.
  - (f) Renderer validation (`renderer/lib/session/requests.mjs`):
    - `pictures`: `kinds` ⊂ `PICTURE_KINDS`, `minSize` integer 0–2000, `ref` by the ref pattern.
    - `markPictures`: `ids` 1–60 by `OCCURRENCE_ID_PATTERN`, `picture` from `PICTURE_MODES`.
    - `screenshot` `marks`: 1–60 ids or refs, not with `target: element`.
    - `saveAssets` `ids`: by the occurrence pattern.
    - PHP checks the same arguments before any call.
- **Not blocking:** `browserSaveAssets` dedupes `ids` but not `names`. A repeated id with `names` is therefore refused
  as "not parallel", with a confusing count.
- **Version fields (not changed in this pass, for the release):** `composer.json`, `metadata.version` (set to 0.13.0
  here), `BrowserRendererContract::CONTRACT_VERSION`, renderer/package.json and package-lock.json,
  renderer/deploy/k8s/sessions/kustomization.yaml, web/package.json and web/i18n-keys.json. The renderer changed: a
  new image is needed.
- **Checks run:** `vendor/bin/phpunit` 298 tests OK, 1 skipped (the provider test beside ddd-agents without the
  port). `cd renderer && npm test` 143/143. `ddd-knowledge-check release --since v0.12.0` passes with
  `composer.json` temporarily at 0.13.0.

## Trigger questions

- "The agent must save the team page's photos, each named after the person shown beside it; which tool, and how does
  it know which name belongs to which photo?" → `ddd-module-agent-browser-specialist` (description: `browserListPictures`,
  "pictures with names"; references/web-tooling.md › Pictures with their text; agent skill `Agent.Web.Downloads`).
- "`browserSaveAssets` skipped `a7#2` with `MOVED`, and `browserListPictures` with `picture: sheet` answers
  `NOT_LISTED`; what happened?" → same skill (SKILL.md › "Symptom → where": the page swapped the picture / list the
  tab's page first).
