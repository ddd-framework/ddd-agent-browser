# Knowledge check 0.7.2

Version: 0.7.2
Since: v0.7.0

## Changelog entries

- docs: web downloads in the skill (`references/web-downloads.md`: tools, job model, worker and `max_retries: 0`, file sink contract, capture value objects, admin routes and screen exports, renderer 0.7.0); `knowledge-check.json`, gate `check --since v0.5.3` green. — skill `ddd-module-agent-browser-specialist`: SKILL.md (description, rows Tools / Skills / Downloads / Admin / npm / Console / Renderer image, rule 9, installation paragraph, "Symptom → where") and `references/web-downloads.md` (Tools and skill, Job model, Where the files land, The file sink contract, Worker, transport and retries, Configuration, Admin routes and screens, Host checklist, Traps, Troubleshooting); `knowledge-check.json` at the root (exceptions with reasons); CI job `knowledge` in `.github/workflows/ci.yml`

## New symbols

None (documentation-only release: no file added below `src/`, no new console command, no new name in `web/src/**/index.ts`, no new `exports` subpath).

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not write these docs; read `git diff v0.7.0..HEAD` and verified the statements
  of SKILL.md and `references/web-downloads.md` against `src/` (`BrowserDownloadHandler`, `BrowserDownloadsService`,
  `BrowserDownload*` entities and states, `BrowserStoredFile` states, `AgentWebDownloadsMCPPackage` `PARTS` /
  `isAvailable()`, `BrowserSessionsControllerTrait` download routes, `BrowserPurgeSessions`,
  `BrowserFeatureTableConditionProviderService`, `BrowserRendererContract::CONTRACT_VERSION`,
  `config/app/AI/Browser/downloads.php` defaults), `web/src/screen/index.ts` exports, `renderer/` (`/healthz` features
  `pageCapture` / `fileFetch`, `POST /browser/fetch`, Xvfb lock cleanup, `BackForwardCache` disabled), `renames.json`
  and the ddd-clouddrive sink (`findStoredFiles()` / `findFileStates()` since its 0.8.0).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist` (description
  names the download tools, `Agent.Web.Downloads`, download jobs and their worker, and the triggers "the agent should
  download a web page, site or file", "a download job is stuck, STALLED or FAILED", "files stay locked", "the downloads
  transport is wired", "the renderer image must match"; 1010 chars, no `#`).
- References and READMEs updated: new `references/web-downloads.md`, linked from SKILL.md (rows Tools and Downloads,
  installation paragraph, "Symptom → where"); README unchanged (its "Renderer contract" section still holds).
- Stale knowledge removed: the Tools row now names `BrowserDesignAssetsMCPPackage` with its renamed id
  `agent.web.browserDesign.assets` (old id `agent.web.browserDesignAssets` only in "Symptom → where" as the rename,
  backed by `renames.json`); the description no longer lists the skill names and the staff gate (both stay in the body).
- Findings and fixes of this pass: every checked statement matched the code (states, routes and their 409s, retry
  delays 60 / 300 / 900 s and FAILED on the fourth failure, `max_retries: 0`, 512M, the config defaults, the screen
  exports, the renderer features); no fix needed.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "How do I let the agent save a whole website into its drive, and what must the host wire?" →
     `ddd-module-agent-browser-specialist` (description: "web downloads into the own drive (saveWebPage, saveWebSite,
     …)", "the agent should download a web page, site or file"); answer in `references/web-downloads.md` › Tools and
     skill, Host checklist.
  2. "A download job stays RUNNING and the answers only name `dl-…` — why?" → same skill (description: "a download job
     is stuck, STALLED or FAILED"); answer in `references/web-downloads.md` › Troubleshooting (the
     `agent_browser_downloads` consumer) and Traps.
  3. "`saveWebPage` is not offered although the browser tools are" → same skill; SKILL.md › "Symptom → where" →
     Troubleshooting (file sink, renderer `features` `pageCapture`, `useBrowser`, binding).
  4. "Which renderer image goes with this PHP release, and in which order do I deploy?" → same skill (description: "the
     renderer image must match"); SKILL.md row "Renderer image", rule 9, README › "Renderer contract".
