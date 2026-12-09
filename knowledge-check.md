# Knowledge check 0.10.8

Version: 0.10.8
Since: v0.10.7

## Changelog entries

- feat(storage): beside ddd-agents with the storage port, the web download folder states its place for
  `describeStorage` (`BrowserStorageFactsProviderService`: `<web root>/<domain>/` from `AI.Browser.downloads.rootFolder`,
  living as the own drive keeps that folder, `lifetimeFromDrivePath`), and every download answer's platform note names
  the folder and its lifetime (`BrowserDownloadAnswersService::buildStoredUnderLine()`; nothing beside an older
  ddd-agents). — references/web-downloads.md › Where the files land (new paragraph "Storage facts (`describeStorage`)":
  port, namespace gate `AgentBrowserModule::STORAGE_FACTS_PROVIDER_CLASS`, the one place and where its lifetime comes
  from, no place without a file sink; added in this pass) and › the guidance table (new row `buildStoredUnderLine()`:
  every job with a folder, beside ddd-agents ≥ 0.45.0; added in this pass); SKILL.md › Pieces (new row "Storage
  facts"; description trigger "how long downloads stay"; added in this pass).
- docs(skill): `Agent.Web.Downloads` names where files land and how long they stay, and the route for work over many
  items. — the agent skill text itself (config/app/AI/Skills/Agent/Web/Downloads.md: "Where it lands", new paragraph
  "Many items, one thing each"; the `describeStorage` call sits in an `ifToolOffered` block). The developer reference
  already documents the tools it names (`browserFindLogo`, `browserListAssets`, `browserSaveAssets`).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentBrowserModule::STORAGE_FACTS_PROVIDER_CLASS` | src/Modules/AgentBrowser/AgentBrowserModule.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md, references/web-downloads.md |
| `BrowserDownloadAnswersService::buildStoredUnderLine()` | src/Domain/AI/Services/Browser/Agents/BrowserDownloadAnswersService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md, references/web-downloads.md |
| `BrowserStorageFactsProviderService` | src/Domain/AI/Services/Browser/Agents/Storage/BrowserStorageFactsProviderService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md, references/web-downloads.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `d53581c` since v0.10.7 reviewed against the code and `## Unreleased` by a session that did not
  build it.
- **Developer skill:** the change touched only the agent skill text; `ddd-module-agent-browser-specialist` did not name
  the provider, its gate, when it registers or the new guidance line. Added in this pass (SKILL.md row, reference
  paragraph and guidance-table row).
- **Skill description:** trigger "how long downloads stay" added; two phrases shortened to stay within 1,024
  characters (1,022, no `#`). No new skill.
- **Stale knowledge:** no fixed lifetime in README, the skill, its references or the agent skill texts (`git grep` for
  day counts outside CHANGELOG, PHP, TS and the lock: none). The example "lives 30 days" in the changelog and in the
  docblock of `buildStoredUnderLine()` is an example of the drive's live answer, not a stated lifetime.
- **ddd-standards:** no token, link, secret or env variable added; the folder is the existing setting
  `AI.Browser.downloads.rootFolder` read through `BrowserFileSinksService::getWebRootFolder()` (Config), the lifetime
  comes live from the drive's storage place.
- **Floor:** the vendor stays on ddd-agents 0.16.0 (the package floor) on purpose: the provider test skips there
  (2 skipped), `buildStoredUnderLine()` answers null through `interface_exists()` and the existing `buildGuidanceLines()`
  tests run that path. Verified green against ddd-agents 0.45.0 in a scratch copy by the building session (not re-run
  here).

## Trigger questions

- "Where do `saveWebSite` files land and how long does the agent say they are kept? Where does that number come
  from?" → `ddd-module-agent-browser-specialist` (references/web-downloads.md › Where the files land, "Storage facts":
  the drive's place of the web root, `buildStoredUnderLine()`).
- "`describeStorage` lists no web download folder in our installation. Why?" → same skill (ddd-agents before 0.45.0:
  the namespace gate; no file sink: no place).

## Findings of this pass

- No blocking finding.
- Not blocking: the provider's behaviour against 0.45.0 is covered only by the skipped test in this vendor; CI on the
  floor does not exercise it.

## Checks

- `vendor/bin/phpunit`: 265 tests OK, 1806 assertions, 2 skipped (the provider test, ddd-agents 0.16.0 in the vendor).
- `vendor/bin/ddd-knowledge-check release --since v0.10.7 --dir .` (composer.json version set to 0.10.8 for the run,
  restored after): 3 new symbols, 3 named, 505 symbols and 2 links checked, 0 findings, OK. The first run found 3
  consistency findings: `AgentStorageFactsProvider` and `AgentStorageFactsService` are not in the 0.16.0 vendor; both
  are now `consistencyExceptions` in knowledge-check.json with that reason.
