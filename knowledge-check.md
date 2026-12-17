# Knowledge check 1.2.2

Version: 1.2.2
Since: v1.2.1

## Changelog entries

- **fix(pages), behaviour change: `getWebPageAsScreenshot` no longer refuses the next part by default.** While the picture budget held less than two parts, a part opened before the model wrote about the previous one was refused ("Nothing was rendered: describe part 1 of … first") and blocked the agent. The guard is now the setting `AI.Browser.screenshots.requireDescriptionBeforeNextPart` (`config/app/AI/Browser/screenshots.php`), default `false`: the part is rendered and its answer ends with a short reminder to describe the earlier part (`BrowserPageScreenshotPartsOfTheCurrentTurn::buildDescribeEarlierPartHintText()`; read through `BrowserAgentPagesService::isDescriptionRequiredBeforeNextPart()`). The skill `Agent.Web.Pages` no longer says the part is refused. - **Host step (optional):** to keep the old refusal, add `config/app/AI/Browser/screenshots.php` to the application with `'requireDescriptionBeforeNextPart' => true` (or set it in a stage file). No schema change. — Taught by: CHANGELOG `## Unreleased` (with the optional host step); README › "Agent tools" (the setting, its file, default `false`, what `true` does) and README › "Customising the renderer call" ("Stays with the package": describe-before-next-part, now naming its switch); SKILL `ddd-module-agent-browser-specialist` › Agent side (`BrowserAgentPagesService::isDescriptionRequiredBeforeNextPart()`, `BrowserPageScreenshotPartsOfTheCurrentTurn::buildDescribeEarlierPartHintText()`, `BrowserPageScreenshotPart::$refusesUndescribedNextPart`) and a new Symptom → where row for both answers ("Nothing was rendered: describe part N … first" / "You did not describe part N … yet"); the agent skill `config/app/AI/Skills/Agent/Web/Pages.md` (what the model is told: answer the reminder in the next message, one part per step); the default file `config/app/AI/Browser/screenshots.php` with its comment; doc comments of `BrowserAgentPagesService`, `BrowserPageScreenshotPart`, `BrowserPagesMCPPackage` and `BrowserPageScreenshotPartsOfTheCurrentTurn`.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserAgentPagesService::isDescriptionRequiredBeforeNextPart()` | src/Domain/AI/Services/Browser/Agents/BrowserAgentPagesService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserPageScreenshotPart::$refusesUndescribedNextPart` | src/Domain/AI/Entities/Browser/Agents/BrowserPageScreenshotPart.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserPageScreenshotPartsOfTheCurrentTurn::buildDescribeEarlierPartHintText()` | src/Presentation/Mcp/Client/Browser/BrowserPageScreenshotPartsOfTheCurrentTurn.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: done by a session that did not build the change. Review of `v1.2.0..HEAD` (commit 77ad0f2): the tool reads
  the setting through `BrowserAgentPagesService::isDescriptionRequiredBeforeNextPart()` (`Config::getSetting()`, `null`
  → false); off, the undescribed earlier call is found as before and the part is rendered with the reminder appended to
  the coverage text, and `BrowserPageScreenshotPart::buildDescribeBeforeNextPartText()` drops "(a part opened without
  that text is refused)"; on, the refusal is unchanged. The protected `throwIfThePreviousPartIsNotDescribedYet()` stays
  for subclasses and refuses whatever the setting says (its doc comment says so). `tests/Presentation/Mcp/BrowserPagesDescribeBeforeNextPartTest.php`
  covers both settings. `vendor/bin/phpunit`: 343 tests green. `ddd-server-messages build --check`: 12 problems that predate this change (hints under 40 characters, as in 1.2.0); none from this change.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist`: Agent side
  row names the setting and the three new members; a Symptom → where row added in this pass for the refusal and the
  reminder text. The `description` (1,019 characters, at the 1,024 limit) already carries "page screenshots" and
  "config AI.Browser.*"; left unchanged. The agent skill `Agent.Web.Pages` no longer tells the model a part is refused.
- References and READMEs updated: README › "Agent tools" (new paragraph on the setting); README › "Customising the renderer call" › "Stays with the
  package" list now names the switch of describe-before-next-part (this pass); CHANGELOG. `references/web-tooling.md`
  and `references/web-downloads.md` do not speak of screenshot parts' refusal.
- Stale knowledge removed: searched the package (skills, references, README, renderer and egress-proxy READMEs, agent
  skills, doc comments, tool descriptions) and the installed ddd-agents for text saying a part opened before the
  previous one was described is refused: the only remaining hits describe the `true` setting (README, SKILL, config
  comment, `BrowserPageScreenshotPart::$refusesUndescribedNextPart`) or are history (CHANGELOG 0.x entries, ddd-agents'
  CHANGELOG). The tool description of `getWebPageAsScreenshot` ("Describe each part before you open the next one")
  is advice, not a refusal, and still holds. No renamed or removed public symbol.
- Standards (`ddd-standards`): the switch is a setting in `config/app/AI/Browser/screenshots.php` read with
  `Config::getSetting('AI.Browser.screenshots.requireDescriptionBeforeNextPart')`, no env variable; an application
  overrides it with its own config file (keeping every key) or a stage file. No token, signed link or secret touched.
  The owner rule (a guard that blocks agent actions is a switch, default off) is met: default `false`.
- Trigger questions (a fresh session picks the skill):

| Question | Skill picked |
|---|---|
| "The agent keeps getting 'Nothing was rendered: describe part 1 of … first' from getWebPageAsScreenshot and gets stuck. How do we stop that, or bring the refusal back?" | `ddd-module-agent-browser-specialist` (description: page screenshots, config AI.Browser.* → Symptom → where row and Agent side: `AI.Browser.screenshots.requireDescriptionBeforeNextPart`, default false since 1.2.1; README › "Agent tools") |
| "Since the update a screenshot part ends with 'You did not describe part 2 of … yet' — where does that come from and can the application make it strict?" | `ddd-module-agent-browser-specialist` (`BrowserPageScreenshotPartsOfTheCurrentTurn::buildDescribeEarlierPartHintText()`; set the setting to true in the application's `config/app/AI/Browser/screenshots.php`) |
