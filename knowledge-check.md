# Knowledge check 1.2.0

Version: 1.2.0
Since: v1.1.2

## Changelog entries

- **feat(origins): known hosts of an agent space, and bare hosts in tool results.** Saving or opening the business's own website asked the operator although it is the space's website and earlier results named it: a result counted only when it showed the address in full with the same spelling (`https://example.com`), so a bare `example.com` or `www.example.com` in a profile or a page text never made the start page known, and the tool results of a delegated sub-agent were not read at all (only its answer). - Host hook `BrowserOriginRulesService::findKnownHostsOfAgentSpace(AgentSpace $agentSpace): array` (default none): every address of a host it returns runs without the question (default port only). - The bare start page of a host a tool result names (`example.com`, `www.example.com`) runs, like one an operator message names; a full address a result showed counts with or without `www.`. - The tool results of the conversation's delegation children count (`MAX_DELEGATION_LEVELS_READ` 3, `MAX_DELEGATION_CHILDREN_READ` 50, under the caller's read rights); a sub-agent's answer (`delegate`, `check_delegations`, `message_sub_agent`) is a model's text: its full addresses count as before, a host it merely names does not. - **Host step (optional):** to name the known hosts of an agent space, add a same-path subclass of `DDD\Domain\AI\Services\Browser\BrowserOriginRulesService` in the application and override `findKnownHostsOfAgentSpace()` to return the space's website and listing addresses from the application's own records (hosts or URLs, e.g. `['https://www.example.com/', 'listings.example.org']`). Return only hosts the space itself controls, never a shared platform (a marketplace, a social network, a review or map platform): a known host lifts the guard against data sent in an address's path or query for every page of it. Without it nothing changes but the two result rules above. No schema change. — Taught by: CHANGELOG `## Unreleased` (with the optional host step and its security limit); README › "Session rules" (the URL rule: known hosts, bare start page named by an operator message or a tool result, `www.` the same host, results of delegation children with `BrowserAgentSessionsService::MAX_DELEGATION_LEVELS_READ` / `MAX_DELEGATION_CHILDREN_READ`, sub-agent answers apart in `BrowserOriginTexts::$subAgentAnswerTexts`) and README › "Known hosts of an agent space" (the host hook, `normalizeKnownHosts()`, `isUrlOfKnownHost()`, default port only, the security note); SKILL `ddd-module-agent-browser-specialist` › Rules 3 (the rule with the hook, `SUB_AGENT_ANSWER_TOOL_NAMES` and the security limit); the agent skill `config/app/AI/Skills/Agent/Web/Browser.md` › "Addresses and texts you send" (what the model is told); doc comments of `BrowserOriginRulesService` (class, the hook with its security note), `BrowserOriginTexts`, `BrowserAgentSessionsService` (origin texts, delegation children), the `browserNavigate` tool and its `url` field.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserAgentSessionsService::MAX_DELEGATION_CHILDREN_READ` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | README.md |
| `BrowserAgentSessionsService::MAX_DELEGATION_LEVELS_READ` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | README.md |
| `BrowserAgentSessionsService::SUB_AGENT_ANSWER_TOOL_NAMES` | src/Domain/AI/Services/Browser/Agents/BrowserAgentSessionsService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserOriginRulesService::findKnownHostsOfAgentSpace()` | src/Domain/AI/Services/Browser/BrowserOriginRulesService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserOriginRulesService::isUrlOfKnownHost()` | src/Domain/AI/Services/Browser/BrowserOriginRulesService.php | README.md |
| `BrowserOriginRulesService::normalizeKnownHosts()` | src/Domain/AI/Services/Browser/BrowserOriginRulesService.php | README.md |
| `BrowserOriginTexts::$knownHosts` | src/Domain/AI/Entities/Browser/Origins/BrowserOriginTexts.php | README.md |
| `BrowserOriginTexts::$subAgentAnswerTexts` | src/Domain/AI/Entities/Browser/Origins/BrowserOriginTexts.php | README.md |
| `BrowserOriginTexts::getResultTextsWithSubAgentAnswers()` | src/Domain/AI/Entities/Browser/Origins/BrowserOriginTexts.php | README.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: done by a session that did not build the change. Review of `v1.1.2..HEAD` (commit 34a3e3b): the known-host
  check runs first and only on the default port; the bare-start-page rule now also takes tool results, but never a
  sub-agent's answer (`delegate`, `check_delegations`, `message_sub_agent` are kept apart and only their full
  addresses count, as before); delegation children are read through ddd-agents' `findDelegationChildrenOfMessages()`
  under the caller's read rights, bounded by 3 levels and 50 children, and an older ddd-agents without the method reads
  none (fails closed). `vendor/bin/phpunit`: 339 tests green. `ddd-server-messages build --check`: 12 problems that predate this change (hints under 40 characters); neither workflow runs it, so left for a later pass.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist`: Rules 3
  names the hook, the result rules and the security limit; `description` gains "known hosts" beside "origin rules,
  owner consent" (1,019 characters, under 1,024; "a download job STALLED" shortened to "a download STALLED" to fit);
  metadata version at release. The agent skill `Agent.Web.Browser` tells the model the new sources and that a site a
  sub-agent merely names does not count.
- References and READMEs updated: README › "Session rules" and the new "Known hosts of an agent space" item; CHANGELOG.
  `references/web-tooling.md` and `references/web-downloads.md` speak of addresses shown in full in session results
  (Referer, file links), which still holds; nothing there contradicts the change.
- Stale knowledge removed: the texts that said only an operator-named host's start page or a full address in a result
  counts — the agent skill `Agent.Web.Browser` ("start page of a site the operator named, or appeared in full"), the
  `browserNavigate` tool description and its `url` field (`BrowserNavigateRequestDto`), the origin-rule doc comments of
  `AgentWebSavesMCPPackage::requireKnownOrigins()` and `BrowserAgentSessionsService::requireKnownOriginOfUrl()` — now
  name known hosts and hosts a tool result names. No renamed or removed public symbol.
- Standards (`ddd-standards`): no token, signed link, secret, env variable or setting touched; the hook is a class
  override (same-path subclass), not a setting. Security intent: a known host switches off, for every path of that
  host, the guard that keeps a model from sending read data inside an address; this was stated nowhere and is now in
  the hook's doc comment, README › "Known hosts of an agent space", SKILL Rules 3 and the CHANGELOG host step: return
  only hosts the space controls, never a shared platform. The bare start page a tool result names carries no path or
  query (the README says why that is safe); a host only a model wrote (a sub-agent's answer) never counts.
- Trigger questions (a fresh session picks the skill):

| Question | Skill picked |
|---|---|
| "The agent asks the operator before opening the business's own website although it is the space's site. How does the application make it known?" | `ddd-module-agent-browser-specialist` (description: origin rules, known hosts, owner consent → Rules 3, `BrowserOriginRulesService::findKnownHostsOfAgentSpace()` in a same-path subclass; README › "Known hosts of an agent space", with the shared-platform limit) |
| "A sub-agent found the shop's address and wrote `example.com` in its answer, yet `browserNavigate` to it still asks the operator — bug?" | `ddd-module-agent-browser-specialist` (Rules 3: a sub-agent's answer names no host; the sub-agent's tool results do count; `BrowserAgentSessionsService::SUB_AGENT_ANSWER_TOOL_NAMES`) |
