# Knowledge check 0.10.9

Version: 0.10.9
Since: v0.10.8

## Changelog entries

- feat(logo): `browserFindLogo` `saveIfClear: true` (bulk tasks): a clear best candidate is saved by the same call,
  without storing or showing the contact sheet; otherwise the list as before. Clear: the renderer's `clear` (score
  ≥ 50, ≥ 15 points ahead, no generic icon or GIF) or the site's header logo (`homeLink`/`topLogo`) as SVG with
  confidence ≥ 0.5 (`BrowserLogoCandidates::findDirectSaveCandidate()`). The renderer still builds the sheet for the
  ranking. — references/web-tooling.md › the logo bullet (what "clear" means, the second renderer call, the answer and
  guidance, the renderer unchanged; added in this pass); references/web-downloads.md › the tool table row of
  `browserFindLogo` (added in this pass); README › the package table (`saveIfClear`) and the paragraph on
  `browserFindLogo` (added in this pass).
- `Agent.Web.Downloads`: bulk web work in the agent's own turn, never in sub-agents; a clear logo is taken without
  `viewImages`; doubts named in the summary; own intermediate files deleted once nothing depends on them. — the agent
  skill text itself (config/app/AI/Skills/Agent/Web/Downloads.md, "Many items, one thing each" and "The logo"); the
  cleanup and sub-agent rule is the shared one of ddd-agents 0.45.1 (`Agent.Storage`).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserLogoCandidates::findDirectSaveCandidate()` | src/Domain/AI/Entities/Browser/Sessions/Answers/BrowserLogoCandidates.php | references/web-tooling.md, references/web-downloads.md |
| `BrowserLogoCandidates::HEADER_LOGO_SOURCES` | same | references/web-tooling.md |
| `BrowserLogoCandidates::DIRECT_SAVE_HEADER_SVG_MINIMUM_CONFIDENCE` | same | references/web-tooling.md |
| `AgentWebLogoMCPPackage::DIRECT_SAVE_GUIDANCE` | src/Presentation/Mcp/Client/Browser/AgentWebLogoMCPPackage.php | references/web-tooling.md, references/web-downloads.md |
| `LogoFindRequestDto::$saveIfClear` | src/Presentation/Mcp/Client/Browser/Dtos/LogoFindRequestDto.php | references/web-tooling.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `b5a4bbb` since v0.10.8 reviewed against the code and `## Unreleased` by a session that did not
  build it.
- **Developer skill:** the feature commit changed the agent skill text and code only; `ddd-module-agent-browser-specialist`
  did not name `saveIfClear`, the clear rule or the direct-save answer. Added in this pass (both references, README);
  `metadata.version` 0.10.9. The thresholds were checked against the renderer: `LOGO_CLEAR_MINIMUM_SCORE` 50,
  `LOGO_CLEAR_MARGIN` 15 and the penalty for generic icons / GIFs in renderer/lib/analysis/logo-select.mjs.
- **Skill description:** unchanged (1,022 characters, no `#`): the trigger "the agent should save a page, site, file or
  logo" and the tool name `browserFindLogo` route it. No new skill.
- **Stale knowledge:** the old agent-skill line "decision clear: save that candidate at once" is replaced by
  `saveIfClear`; the developer references said `browserFindLogo` never saves without `candidate`, now qualified. "Look
  at it with `viewImages` before you call it the logo" keeps its exception for a `saveIfClear` save in the agent text.
- **ddd-standards:** no token, link, secret, setting or env variable.
- **Floor:** the vendor stays on ddd-agents 0.16.0 on purpose; the two new tests run there.
- **Version fields (not changed in this pass, for the release):** `composer.json`,
  `BrowserRendererContract::CONTRACT_VERSION`, renderer/package.json and package-lock.json,
  renderer/deploy/k8s/sessions/kustomization.yaml, web/package.json, web/i18n-keys.json read 0.10.8. The renderer is
  unchanged (PHP only).

## Trigger questions

- "In a 40-company logo task the agent shows a contact sheet for every company; how do we make it save the obvious
  logos directly, and what counts as obvious?" → `ddd-module-agent-browser-specialist` (references/web-tooling.md, the
  logo bullet: `saveIfClear`, `findDirectSaveCandidate()`).
- "The agent saved a logo without looking at it and without a gallery — is that intended?" → same skill (a
  `saveIfClear` save of a clear ranking, `DIRECT_SAVE_GUIDANCE`).

## Findings of this pass

- No blocking finding.
- Not blocking: the header-SVG branch applies neither a minimum score nor the renderer's penalty (`isPenalised`); a
  lone low-scoring SVG in the home link (confidence 1.0 as the only candidate) is saved at once. A minimum score there
  would match the renderer's rule.
- Not blocking: the direct save is a second renderer ranking with the candidate number of the first; a page that
  changed in between may number differently (the answer's `chosenLogoCandidate` names what was saved). Same as the
  manual `candidate` path.
- Not blocking: the image type is compared to the literal `'svg'`, no constant.

## Checks

- `vendor/bin/phpunit`: 267 tests OK, 1819 assertions, 2 skipped (the provider test, ddd-agents 0.16.0 in the vendor).
- `vendor/bin/ddd-knowledge-check release --since v0.10.8 --dir .` (composer.json version set to 0.10.9 for the run,
  restored after): 5 new symbols, 5 named, 513 symbols and 2 links checked, 0 findings, OK.
