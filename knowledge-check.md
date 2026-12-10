# Knowledge check 1.0.1

Version: 1.0.1
Since: v1.0.0

## Changelog entries

- `browserListPictures`: a name only from hover text or only from a file name counts as sure only when the list shows the same name as visible text or alt of that picture; otherwise it stays unsure and every answer about it says where the name comes from. An unchecked `?` line stays unsure, and a sheet or crop confirms no such name (`AgentWebPicturesMCPPackage::LIST_GUIDANCE`, skill `Agent.Web.Downloads`). A picture without any text carries its file name as the field `file name:` (like `hidden:` for hover text) instead of only in the tail; an inline `data:` picture has none and keeps `inline` in the tail. — Taught by: agent skill `config/app/AI/Skills/Agent/Web/Downloads.md` › "Pictures with their text" (pinned by `tests/Config/BrowserDownloadsSkillTextTest.php`); the guidance constant itself; developer reference `references/web-tooling.md` › picture list (`VIA_FILE`, the `file name:` field, `inline`).
- Saved files: a stored picture whose type differs from its address's extension (a CDN serving WebP for a `.jpg` address) names it in its line: `saved as WebP (.webp; the address says .jpg)`; a `saveWebFile` file, which keeps its address's name, reads `saved as WebP, named .jpg (the address says .jpg)`. The skill `Agent.Web.Downloads` says to keep the delivered format unless the owner asked for a format, and to convert in one step in the shell, never by fetching again. — Taught by: agent skill `Agent.Web.Downloads` › "The format as delivered"; developer reference `references/web-downloads.md` › answers (`buildStoredFormatText()`, both wordings, which tool names a file after what).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentWebPicturesMCPPackage::VIA_FILE` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `BrowserDownloadAnswersService::PICTURE_TYPES_BY_EXTENSION` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadAnswersService::PICTURE_TYPE_NAMES` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadAnswersService::buildStoredFormatText()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: `e56cf13`, `07fd569` since v1.0.0 reviewed against the code and `## Unreleased` by a session that did not
  build them. Two small defects fixed with tests in a separate `fix:` commit (below); no blocking finding left.
- Skills new or updated, their `description` triggers: no new skill. Agent skill `Agent.Web.Downloads` updated (picture
  names, delivered format); its `description` already names `browserListPictures` (names beside pictures) and
  `browserSaveAssets` / `saveWebFile`. Developer skill `ddd-module-agent-browser-specialist`: description unchanged
  (already names pictures with names and the download answers); only its references changed.
- References and READMEs updated: `references/web-tooling.md` (the `file name:` field, `VIA_FILE`, `inline` for a
  `data:` picture), `references/web-downloads.md` (format note, both wordings). README needs no change (no new tool,
  setting, route or contract).
- Stale knowledge removed: the skill said "a save … names the file by its bytes"; true for `browserSaveAssets` (the
  renderer's `named()` in `renderer/lib/analysis/asset-save.mjs` corrects the extension), false for `saveWebFile`
  (`BrowserDownloadWorkService` names a `KIND_FILES` file after its final address, `buildTargetFileName()` keeps it).
  Reworded in the skill and the reference. No renamed or removed symbol; no package links to the changed lines.
- List-line format (`file name:` field, no file name in the default tail): nothing parses these lines. The renderer
  only produces `via`; `browserSaveAssets` takes ids (`BrowserRendererContract::PICTURE_ID_PATTERN`), not lines; the
  eval drift check (`BrowserEvalHarnessMCPPackage`) hashes file names from the answer's assets, not lines; no surface
  or request snapshot in this repository holds a picture line.
- Format note per download path: `browserSaveAssets` `form: "source"` names by bytes → `(.webp; …)`; `saveWebFile`
  keeps the address's name → was `saved as WebP (.jpg; the address says .jpg)` (self-contradictory), now
  `saved as WebP, named .jpg (…)`. `form: "png"` / `"svg"` carry the page's address as `sourceUrl`, so the note fires
  only when the page itself is a picture address; the note is then true and harmless, and `form` is not stored on
  `BrowserDownloadFile` (a "converted as asked" wording would need a new column): left as is.
- Foreign text in `file name:`: the same guard as `hidden:` and the former tail — `oneLine()` folds whitespace,
  C0/DEL and line separators, `buildFileName()` bounds it to `MAX_FILE_NAME_CHARACTERS` (48), the field to 120, the
  line to `MAX_LINE_CHARACTERS`, and the list is wrapped in `ToolResultUntrustedSegments`. Neither field goes through
  `UnsafeNameCharacters` (bidi controls stay); model-facing only and unchanged by this release: non-blocking.
- Renderer: no contract change, no new feature flag; `CONTRACT_VERSION` follows the release (1.0.1), a 1.0.0 image
  stays compatible (`isCompatibleContractVersion()`, same major).
- `ddd-standards`: no own token, link format or secret; no setting added.
- Tests: PHP 305 OK (303 before the fix commit); `ddd-knowledge-check release --since v1.0.0` and `check` green with composer.json at 1.0.1 (restored afterwards).

## Trigger questions

| Question | Skill picked |
|---|---|
| "The agent named a team photo after its hover text and stated it as fact — where is the rule that such a name stays unsure?" | `ddd-module-agent-browser-specialist` (references/web-tooling.md › picture list; the agent side is `Agent.Web.Downloads`) |
| (agent) "Save the team photos from this page with the people's names." | `Agent.Web.Downloads` (browserListPictures, `hidden:` / `file name:` stay unsure) |
| "A saved picture from a `.jpg` address is WebP in the drive — why, and what does the answer tell the agent?" | `ddd-module-agent-browser-specialist` (references/web-downloads.md › `buildStoredFormatText()`) |
| (agent) "Download this product picture as JPG." | `Agent.Web.Downloads` (keep the delivered format unless asked; convert in one step in the shell) |
