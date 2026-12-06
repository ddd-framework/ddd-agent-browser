# Knowledge check 0.9.2

Version: 0.9.2
Since: v0.9.1

## Changelog entries

- fix(downloads): the download tools name the exact saved paths — a page answer `Folder:`, `Manifest:` (DONE or
  REPEATED), `Text:` (page.md stored) per page; `getWebDownload` and the site answer list the saved pages with folder and
  manifest (at most `BrowserDownloadAnswersService::LISTED_SAVED_PAGES`, a finished site first its `site.json`); the end
  report names the manifests or `site.json` (`BrowserDownloadReportsService::buildSavedPagesText()`); the file names are
  `BrowserDownloadWorkService::MANIFEST_FILE_NAME`, `PAGE_MARKDOWN_FILE_NAME`, `SITE_LIST_FILE_NAME`. —
  `references/web-downloads.md` › "Where the files land" (Exact paths in every answer); agent skill
  `Agent.Web.Downloads` › Where it lands.
- fix(downloads): the four tools answer `WebDownloadMcpResponseDto` (facts `download`, `state`, `folderPath`,
  `pageFolderPaths`, `manifestPaths`; structured shape only, the markdown carries the paths as text); hosts that pin
  their agent surface regenerate it (descriptions of `saveWebPage` and `getWebDownload`, result type). —
  `references/web-downloads.md` › "Where the files land" (Facts in the result); CHANGELOG.md.
- fix(downloads): the guidance (`PATHS_SENTENCE`; for page and site jobs `EXACT_PATHS_SENTENCE`, `FOREIGN_NOTE`;
  `BrowserDownloadAnswersService::buildGuidanceLines()`) moved from the result into the platform note
  (ddd-agents' `MCPToolResponsePlatformNoteProvider`), out of what the injection screening reads. —
  `references/web-downloads.md` › "Where the files land" (guidance in the platform note); agent skill
  `Agent.Web.Downloads` › Analyse afterwards, Foreign content (unchanged, already named the same guidance).
- fix(downloads): the answers and the end report state facts only (all four tools return untrusted content and are
  screened whatever their `MCPToolEffect`); the guidance `RUNNING_GUIDANCE`, `RESUME_GUIDANCE`,
  `SCAN_PENDING_GUIDANCE`, `FILES_FOREIGN_NOTE` goes into the platform note; `RUNNING_SENTENCE`,
  `SCAN_PENDING_SENTENCE` (count only), `BrowserDownloadReportsService::RESUME_SENTENCE` ("Resumable: …"),
  `SAVED_FILES_HEADING` are facts. — `references/web-downloads.md` › "Where the files land" (guidance table);
  agent skill `Agent.Web.Downloads` › Jobs.
- fix(downloads): texts of ddd-agents out of the screened result — a background job as the fact
  `BACKGROUND_JOB_SENTENCE` (`buildRunningLine()`), ddd-agents' detached-job sentence and `STOP_GUIDANCE` in the
  platform note (`buildGuidanceLines()` with the `AgentBackgroundJob`); a refused background job as the fact
  `BrowserDownloadBackgroundJobsService::REFUSED_REASON` in the `Reason:` lines and the end report
  (`buildFactualReason()`), the refusal text in the platform note (`findRefusalTextOfReason()`,
  `REFUSAL_REASON_PREFIX`). — `references/web-downloads.md` › "Where the files land" (Texts of ddd-agents stay out of
  the result, guidance table); agent skill `Agent.Web.Downloads` › Jobs (quoted answer sentence).
- fix(downloads): the manifest's own file row (`BrowserDownloadFile::ROLE_MANIFEST`, `PAGE_FOLDER_ROLES`, `ROLE_TEXT`)
  keeps the path the drive answered; `findManifestPath()` falls back to `buildManifestPathOfFolder()` for older pages;
  a manifest the drive refused is listed under "Not saved:" and has no path (`findManifestPath()` null,
  `isRefusedFile()`, "manifest not saved", left out of `getManifestPaths()`). — `references/web-downloads.md` › "Where
  the files land" (Exact paths in every answer).
- fix(downloads): the saved pages of an answer are loaded once and limited (`findListedSavedPages()`,
  `BrowserDownloadSavedPages`, `BrowserDownloadSavedPage`, `BrowserDownloadPagesService::findPagesOfDownloadInStates()`,
  `BrowserDownloadFilesService::findFilesOfPagesWithRoles()`). — `references/web-downloads.md` › "Where the files land"
  (Saved pages, loaded once).
- feat(downloads): `AI.Browser.downloads.rootFolder` (`BrowserFileSinksService::getWebRootFolder()`,
  `findInvalidWebRootFolderReason()`, `WEB_ROOT_FOLDER_SETTING`, `DEFAULT_WEB_ROOT_FOLDER`,
  `MAX_WEB_ROOT_FOLDER_SEGMENTS`, `WEB_ROOT_FOLDER_SEGMENT_PATTERN`; no segment ending in a dot, a value that is no
  string fails like an invalid one, `readWebRootFolderSetting()`). — README › "Web downloads";
  `references/web-downloads.md` › "Where the files land" (The web root), › Configuration, › Troubleshooting; SKILL.md
  (Refs line); agent skill `Agent.Web.Downloads` › Where it lands; `config/app/AI/Browser/downloads.php`.
- fix: docblock of `DEFAULT_PAGE_PARTS`, the DTO's 10-page note. — no knowledge beyond the code.
- test(downloads): `BrowserDownloadAnswersTest` (exact folder and manifest in every answer, the drive-answered folder
  and manifest, the old-page fallback, one limited lookup, facts in the answers and guidance per state),
  a refused manifest, `BrowserWebRootFolderTest` (trailing dot, a value that is no string),
  `BrowserDownloadBackgroundJobTest` (background job and refusal as facts, their texts as guidance), integration
  `BrowserDownloadSavedPagesDatabaseTest`. — test files; CHANGELOG.md only.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `WebDownloadMcpResponseDto` | src/Presentation/Mcp/Client/Browser/Dtos/WebDownloadMcpResponseDto.php | references/web-downloads.md, CHANGELOG.md |
| `BrowserDownloadSavedPage` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadSavedPage.php | references/web-downloads.md |
| `BrowserDownloadSavedPages` | src/Domain/AI/Entities/Browser/Downloads/BrowserDownloadSavedPages.php | references/web-downloads.md, CHANGELOG.md |

New public members of existing classes, named in `references/web-downloads.md`:
`BrowserDownloadAnswersService::LISTED_SAVED_PAGES`, `EXACT_PATHS_SENTENCE`, `RUNNING_GUIDANCE`, `RESUME_GUIDANCE`,
`SCAN_PENDING_GUIDANCE`, `FILES_FOREIGN_NOTE`, `SAVED_FILES_HEADING`, `BACKGROUND_JOB_SENTENCE`, `STOP_GUIDANCE`,
`buildRunningLine()`, `isRefusedFile()`, `buildGuidanceLines()`, `findListedSavedPages()`,
`findPageFolderPath()`, `findManifestPath()`, `buildManifestPathOfFolder()`, `buildSavedPageLines()`;
`BrowserDownloadReportsService::buildSavedPagesText()`; `BrowserDownloadWorkService::MANIFEST_FILE_NAME`,
`PAGE_MARKDOWN_FILE_NAME`, `SITE_LIST_FILE_NAME`; `BrowserDownloadFile::ROLE_TEXT`, `ROLE_MANIFEST`,
`PAGE_FOLDER_ROLES`; `BrowserDownloadPagesService::findPagesOfDownloadInStates()`;
`BrowserDownloadFilesService::findFilesOfPagesWithRoles()`; `BrowserDownloadBackgroundJobsService::REFUSAL_REASON_PREFIX`,
`REFUSED_REASON`, `findRefusalTextOfReason()`, `buildFactualReason()`; `BrowserFileSinksService::getWebRootFolder()`,
`findInvalidWebRootFolderReason()`, `WEB_ROOT_FOLDER_SETTING`, `DEFAULT_WEB_ROOT_FOLDER`,
`MAX_WEB_ROOT_FOLDER_SEGMENTS`, `WEB_ROOT_FOLDER_SEGMENT_PATTERN`. Helpers without own knowledge (internal steps of
the above): `findPageMarkdownPath()`, `buildSiteListPath()`, `countPendingScanFiles()`,
`findConfiguredWebRootFolder()`, `readWebRootFolderSetting()` (protected), `BrowserDownloadSavedPages::getFolderPaths()`, `getManifestPaths()`.
Removed before release: `findSavedPages()`, `findSavedPageFolderPaths()`.

## Knowledge pass (a session that did not build the change)

- Checked by: the maintainer session, which did not build the change; read `git diff v0.9.1..HEAD`
  (`BrowserDownloadAnswersService`, `BrowserDownloadReportsService`, `BrowserDownloadWorkService`,
  `AgentWebDownloadsMCPPackage`, `WebDownloadMcpResponseDto`, the tests) against the CHANGELOG,
  `references/web-downloads.md`, the agent skill `Agent.Web.Downloads`, SKILL.md and README › "Web downloads", and
  ddd-agents' result rendering (`MCPToolExecutorService::renderToolResultForModel()`, platform note).
- Skills new or updated, their `description` triggers: no new skill; `references/web-downloads.md` (by the builder,
  completed in this pass) and the agent skill `Agent.Web.Downloads` › Where it lands. SKILL.md and its description are
  unchanged (the download tools and `Agent.Web.Downloads` are already named; the reference is linked from the Tools and
  Downloads rows).
- Stale knowledge removed: the result no longer carries `PATHS_SENTENCE` / `FOREIGN_NOTE`; the docs say so. The 0.9.1
  entries of this file are superseded by this release's file.
- Findings of this pass (docs fixed here): the CHANGELOG now says the facts ride only in the structured shape, caps at
  10 pages, names the surface regeneration for hosts and that `EXACT_PATHS_SENTENCE` / `FOREIGN_NOTE` apply to page and
  site jobs only; the reference says when `Manifest:` / `Text:` appear, that the manifest path is derived and where the
  facts are visible; the agent skill says a finished site's paths are in its `site.json`. Code findings (no change to
  `src/` in this pass): the result still carries imperative sentences (`RUNNING_SENTENCE`, `SCAN_PENDING_SENTENCE`
  "Tell the operator", `BrowserDownloadReportsService::RESUME_SENTENCE`); the manifest path is derived from the
  folder of page.md, not from the sink's answer for the manifest; `findSavedPages()` loads every page row of a job, twice
  per answer; a docblock in `BrowserDownloadWorkService` lost its constant. Reported to the maintainer for a follow-up;
  fixed in the follow-up of this release (entries above), together with the new setting `rootFolder`.
- Trigger questions:
  1. "The agent saved a page and then could not read pages/funktionen/manifest.json — where is it?" →
     `ddd-module-agent-browser-specialist`; `references/web-downloads.md` › "Where the files land" (Exact paths in every
     answer: the slug is the whole address path, the answer names `Folder:` and `Manifest:`).
  2. "Why did the injection screening remove a download answer, and where did the 'ask the operator' line go?" →
     `ddd-module-agent-browser-specialist`; `references/web-downloads.md` › "Where the files land" (guidance in the
     platform note, `buildGuidanceLines()`).

## Open points

- None for the tag. The follow-up (facts-only answers, manifest row, single limited lookup, `rootFolder`) was reviewed
  by a session that did not build it: `git diff d798f53..HEAD` read against CHANGELOG, `references/web-downloads.md`,
  README › "Web downloads", SKILL.md, `Agent.Web.Downloads`, and ddd-agents' screening
  (`AgentToolResultScreeningService`, `ToolCall::holdsOnlyPlatformText()`), detached-job text and admission refusals.
  Result: conventions hold (`BrowserDownloadSavedPage` with `uniqueKey()` by folder, `BrowserDownloadSavedPages` an
  `ObjectSet`, no `private`, `@var T[]`); old pages without a manifest row fall back to the derived path; the
  `rootFolder` validation rejects absolute paths, `..`, `.`, empty segments, backslashes and more than two segments,
  and an invalid value fails loudly (setting, value, reason in the tool error; a worker run retried, then FAILED)
  without writing anywhere. Docs fixed in this pass: CHANGELOG and reference name which counters the manifest row
  changes (`fileCount`, `filesDone`, `bytesStored`, the scan-pending count, `failedCount`) and that no quota reads
  them; where an invalid `rootFolder` fails, that a non-string value counts as missing, and that a change applies to
  folders built afterwards. Code findings of that review, fixed before the tag: ddd-agents' detached-job sentence and a
  `Reason:` quoting an admission refusal reached the screened result (now facts in the result, the texts in the
  platform note); a manifest the drive refused was missing from the page answer's "Not saved:" while its `Manifest:`
  line named a path that does not exist (now listed, no path named); a segment could end in a dot (`web.`) and a
  value that is no string fell back to `web` (both now fail with the setting's name). Not blocking 0.9.2, kept for a
  later release: `buildFailureLines()` still loads every page and file of a job per progress answer;
  `BrowserDownloadSavedPages` keyed by folder merges two pages that share one folder.
