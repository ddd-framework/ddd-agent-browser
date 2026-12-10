# Knowledge check 1.0.2

Version: 1.0.2
Since: v1.0.1

## Changelog entries

- `browserListPictures`: a line named by hover text (`via hidden`) now shows the picture's alt as well (before, only lines `via` alt, file or none did), so the rule "sure only when the list shows the same name as visible text or alt" can be met; same one-line folding and 80-character cap. When the hover text or the file name names the same person as the alt, the line carries `alt confirms` after `via` (`AgentWebPicturesMCPPackage::ALT_CONFIRMS_MARKER`, `isNameConfirmedByAlt()`): case, diacritics (Latin, Greek and Cyrillic accents only) and separators ignored, the words of the name one after the other within one part of the alt (only an initial may stand between them, so `Jane Smith meets John Doe` confirms no `Jane Doe`); conservative (an alt with `and`, `&`, `with` … confirms nothing, a one-word name must be the whole first part). `LIST_GUIDANCE` and the skill `Agent.Web.Downloads`: such a pairing counts as sure and the answer says the name is confirmed by the alt text, in the conversation's language; a sheet still confirms no name. — Taught by: agent skill `config/app/AI/Skills/Agent/Web/Downloads.md` › "Pictures with their text" (pinned by `tests/Config/BrowserDownloadsSkillTextTest.php`); the guidance constant itself; developer reference `references/web-tooling.md` › picture list (marker, matching rule, known misses); `SKILL.md` troubleshooting row "no `alt confirms`"; `references/web-downloads.md` tool table.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentWebPicturesMCPPackage::ALT_CONFIRMS_MARKER` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebPicturesMCPPackage::MAX_NAME_TOKENS` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebPicturesMCPPackage::NAME_CONNECTOR_WORDS` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebPicturesMCPPackage::VIA_HIDDEN` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebPicturesMCPPackage::VIA_SHOWING_ALT` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebPicturesMCPPackage::foldForNameMatch()` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebPicturesMCPPackage::isNameConfirmedByAlt()` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |
| `AgentWebPicturesMCPPackage::readNameTokens()` | src/Presentation/Mcp/Client/Browser/AgentWebPicturesMCPPackage.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-tooling.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: `d6a50fe` since v1.0.1 reviewed against the code and `## Unreleased` by a session that did not build it,
  with an adversarial review of the name match. Two false-confirm defects fixed with tests in a separate `fix:` commit
  (below); no blocking finding left.
- Skills new or updated, their `description` triggers: no new skill. Agent skill `Agent.Web.Downloads` updated (`alt:`
  on hover and file name lines, `alt confirms` = sure, the answer says so); its `description` already names
  `browserListPictures` and names beside pictures. Developer skill `ddd-module-agent-browser-specialist`: description
  unchanged (already names pictures with names); troubleshooting row gained "no `alt confirms`".
- References and READMEs updated: `references/web-tooling.md` (marker, `VIA_HIDDEN` / `VIA_SHOWING_ALT`, the matching
  rule, now also the known misses and the marker spoofing note), `references/web-downloads.md` (tool table). README
  needs no change (no new tool, setting, route or contract).
- Stale knowledge removed: the agent skill said a line "ends in `alt confirms`"; the marker stands right after `via`
  and the address or file name follows it in `urls: name` mode: now "its tail carries" (and the pinned test string).
  No renamed or removed symbol; no package links to the changed lines.
- Adversarial review of `isNameConfirmedByAlt()` (probes in a scratch script, the defects pinned in
  `tests/Presentation/Mcp/AgentWebPicturesTest.php`):
  - False confirms found and fixed: the name's words were matched as a subsequence of an alt part, so
    `Jane's colleague John Doe`, `Jane Smith meets John Doe`, `Photo by Jane Smith of John Doe` confirmed `Jane Doe`;
    now the words stand side by side, only a one-letter word (an initial) between them. `foldForNameMatch()` dropped
    every combining mark (`\p{Mn}`), so kana voicing marks folded `ながた` and `なかた` together (also Devanagari and
    Thai vowel signs); now only U+0300–U+036F, and without intl no accent is dropped (the iconv fallback turned
    non-Latin text into nothing).
  - Held: whole-word equality, not substring (`Ann Lee` vs `Anna Leeds`: no); shared surname across parts
    (`John Doe | Jane's colleague`: no); all caps (folded); Cyrillic and Greek (accents folded, `й` ≈ `и` accepted);
    emoji (not a letter, dropped; an emoji-only name is no name); a one-word name must be the whole first part
    (`Logo, Company`: no). A common word as the name (`Team` vs `Team | Portrait`, `Our Team | Berlin`) confirms: both
    texts agree and no other person is named; accepted and documented. `ue`/`ü` → `u` also joins `Michael`/`Michal`,
    `Joe`/`Jo`: on one picture expected to be the same person; documented.
  - Host's real form: `Zoë Saldaña-Núñez | Portrait` (and `Jörg Müßig`, `François Lefèvre`, `JANE DOÉ`) against the
    same hover text with diacritics confirms (test). `Jane M. Doe` / `Dr. Jane Doe` in the alt confirm `Jane Doe`.
  - False refusals, accepted (err to unsure) and documented in `web-tooling.md`: a title, initial or second surname
    only in the hover or file name (`Dr. Jane Doe`, `Jane M. Doe`, `Jane Doe-Smith` vs alt `Jane Doe`); a full middle
    name only in the alt (`Jane Maria Doe`).
  - One-letter joining words `e`, `o`, `y` in `NAME_CONNECTOR_WORDS`: they block `Maria y Garcia`, and because words
    split at every non-letter also `Sean O'Brien` and `Jane E. Doe`. Acceptable: the line stays unsure and says where
    the name comes from; documented. Possible later refinement: test joining words on whitespace words only.
  - Foreign text: the alt shown is `oneLine(…, 80)` like on alt lines (C0/DEL, line separators folded, capped); the
    match reads at most 400 characters (`foldForNameMatch()` → `oneLine(…, 400)`); every line sits inside
    `ToolResultUntrustedSegments::wrap()`. The marker is fixed text; an alt spelling out `· alt confirms` stays inside
    the untrusted segment and gains its author nothing a matching alt would not (the page author controls both).
- Renderer: no contract change (PHP-only); `CONTRACT_VERSION` follows the release (1.0.2), a 1.0.x image stays
  compatible (`isCompatibleContractVersion()`, same major).
- `ddd-standards`: no own token, link format or secret; no setting added.
- Tests: PHP 310 OK (308 before the fix commit); `ddd-knowledge-check release --since v1.0.1` green with every
  version field at 1.0.2 (restored afterwards).

## Trigger questions

| Question | Skill picked |
|---|---|
| "The picture list shows `alt confirms` on a hover-named team photo — when is it set, and why did `Dr. Jane Doe` not get it?" | `ddd-module-agent-browser-specialist` (references/web-tooling.md › picture list, `isNameConfirmedByAlt()`, known misses) |
| (agent) "Save the team photos with the people's names; the names only show on hover." | `Agent.Web.Downloads` (`alt confirms` = sure, the answer says the name is confirmed by the alt text) |
