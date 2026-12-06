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
- test(downloads): `BrowserDownloadAnswersTest` (exact folder and manifest in every answer, the drive-answered folder,
  guidance out of the result and in the platform note). — test files; CHANGELOG.md only.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `WebDownloadMcpResponseDto` | src/Presentation/Mcp/Client/Browser/Dtos/WebDownloadMcpResponseDto.php | references/web-downloads.md, CHANGELOG.md |

New public members of existing classes, named in `references/web-downloads.md`:
`BrowserDownloadAnswersService::LISTED_SAVED_PAGES`, `EXACT_PATHS_SENTENCE`, `buildGuidanceLines()`,
`findSavedPageFolderPaths()`, `findPageFolderPath()`, `buildManifestPathOfFolder()`;
`BrowserDownloadReportsService::buildSavedPagesText()`; `BrowserDownloadWorkService::MANIFEST_FILE_NAME`,
`PAGE_MARKDOWN_FILE_NAME`, `SITE_LIST_FILE_NAME`. Helpers without own knowledge (internal steps of the above):
`buildSavedPageLines()`, `findSavedPages()`, `findPageMarkdownPath()`, `buildSiteListPath()`.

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
  per answer; a docblock in `BrowserDownloadWorkService` lost its constant. Reported to the maintainer for a follow-up.
- Trigger questions:
  1. "The agent saved a page and then could not read pages/funktionen/manifest.json — where is it?" →
     `ddd-module-agent-browser-specialist`; `references/web-downloads.md` › "Where the files land" (Exact paths in every
     answer: the slug is the whole address path, the answer names `Folder:` and `Manifest:`).
  2. "Why did the injection screening remove a download answer, and where did the 'ask the operator' line go?" →
     `ddd-module-agent-browser-specialist`; `references/web-downloads.md` › "Where the files land" (guidance in the
     platform note, `buildGuidanceLines()`).

## Open points

None.
