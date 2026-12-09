# Knowledge check 0.10.10

Version: 0.10.10
Since: v0.10.9

## Changelog entries

- feat(logo): a choice the operator makes later is saved with `saveWebFile` and the candidate's address from the list
  when the browser session has ended (`AgentWebLogoMCPPackage::LATER_CHOICE_GUIDANCE`, `Agent.Web.Downloads`): no new
  navigation and ranking. A number the operator chose needs no `viewImages` before the answer. —
  references/web-downloads.md › the tool table row of `browserFindLogo` (feature commit); references/web-tooling.md ›
  the logo bullet (`CANDIDATES_GUIDANCE` ends with `LATER_CHOICE_GUIDANCE`, the address counts as a known origin
  because the list shows it in full, `SAVED_GUIDANCE` asks for a look only for the agent's own choice; added in this
  pass); README › the paragraph on `browserFindLogo` (added in this pass); the agent skill text
  config/app/AI/Skills/Agent/Web/Downloads.md › "The logo" (feature commit).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentWebLogoMCPPackage::LATER_CHOICE_GUIDANCE` | src/Presentation/Mcp/Client/Browser/AgentWebLogoMCPPackage.php | references/web-downloads.md, references/web-tooling.md |

`AgentWebLogoMCPPackage::CANDIDATES_GUIDANCE` and `AgentWebLogoMCPPackage::SAVED_GUIDANCE` changed their text, no new
public symbol.

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `e7dc675` since v0.10.9 reviewed against the code and `## Unreleased` by a session that did not
  build it.
- **Developer skill:** `ddd-module-agent-browser-specialist` named the later choice in references/web-downloads.md
  only; the logo bullet of references/web-tooling.md and the README paragraph now say it too. No new skill.
- **Skill description:** unchanged (1,022 characters, no `#`, quoted): the trigger "the agent should save a page, site,
  file or logo" and the tool names `browserFindLogo`, `saveWebFile` route it.
- **Stale knowledge:** "look at it with `viewImages` before you call it the logo" (agent text, `SAVED_GUIDANCE`,
  `BrowserDownloadAnswersService::LOOK_BEFORE_NAMING_GUIDANCE` in the reference) now has two exceptions — a
  `saveIfClear` save and a number the operator chose; the agent text and `SAVED_GUIDANCE` say both, the reference says
  so in the logo bullet. No text says a later choice needs a new `browserFindLogo` run.
- **Origin rule:** the candidate's address appears in full in the list result, so `saveWebFile` runs it without
  consent (`BrowserOriginRulesService::isUrlOfKnownOrigin()`: an address shown in full in a result).
- **ddd-standards / untrusted input:** hint text only; no token, link, secret, setting, env variable or new sink.
- **Floor:** the vendor stays on ddd-agents 0.16.0 on purpose.
- **Version fields (not changed in this pass, for the release):** `composer.json`, `metadata.version` of the developer
  skill, `BrowserRendererContract::CONTRACT_VERSION`, renderer/package.json and package-lock.json,
  renderer/deploy/k8s/sessions/kustomization.yaml, web/package.json, web/i18n-keys.json. The renderer is unchanged
  (PHP and agent text only).

## Trigger questions

- "The operator picked logo candidate 3 ten minutes after the list; the agent opened the site again and ranked anew —
  what should it do instead?" → `ddd-module-agent-browser-specialist` (references/web-tooling.md, the logo bullet:
  `LATER_CHOICE_GUIDANCE`, `saveWebFile` with the listed address).
- "Why does the agent no longer look at the logo with `viewImages` after saving the number the operator chose?" → same
  skill (`SAVED_GUIDANCE`: a look only for the agent's own choice).

## Findings of this pass

- No blocking finding.
- Not blocking: `LATER_CHOICE_GUIDANCE` is appended to every candidate list, also while the session is still open; the
  text conditions itself ("when … this page is no longer open"), so `browserFindLogo` with `candidate` stays the path
  of an open session.

## Checks

- `vendor/bin/phpunit`: 267 tests OK, 1819 assertions, 2 skipped (ddd-agents 0.16.0 in the vendor).
- `vendor/bin/ddd-knowledge-check release --since v0.10.9 --dir .` (composer.json version set to 0.10.10 for the run,
  restored after): 1 new symbol, 1 named, 517 symbols and 2 links checked, 0 findings, OK.
