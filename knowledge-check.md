# Knowledge check 1.1.2

Version: 1.1.2
Since: v1.1.1

## Changelog entries

- **fix(rights), security: who reads every browser row is ddd-agents' reader of every agent row** (the row rights of
  `DBBrowserSession`, `DBBrowserSessionEvent`, `DBBrowserDownload`, `DBBrowserDownloadPage` and
  `DBBrowserDownloadFile` no longer pass every `roles->isAdmin()` account; they ask
  `BrowserAccessService::isAccountReaderOfAllBrowserRows()`: beside ddd-agents its
  `AgentAccountRightsService::isAccountReaderOfAllAgentRows()`, without it `Account::isAdminWithAccessToAllResources()`;
  any other account reads only its own rows; the admin screens read under these rights; host check: a scoped admin now
  sees its own browser sessions and downloads only). — Taught by: CHANGELOG `## Unreleased` (with the host check);
  README › install step 8 (row rights of the browser's tables, `BrowserAccessService::AGENT_ACCOUNT_RIGHTS_SERVICE_CLASS`,
  a host's override of the agent predicate covers the browser rows) and README › "Admin" (reads under the row rights,
  see Rights); SKILL host checklist (the row rights: own rows only, every row for
  `BrowserAccessService::isAccountReaderOfAllBrowserRows()`; a host narrows who reads all rows in ddd-agents, never with
  a role check of its own); doc comments of `BrowserAccessService` (class and method), the five DB repositories,
  `BrowserSessionsAdminService` and `BrowserDownloadsAdminService`.

Not a changelog entry: `test:` commit 2339974 (the test fake `ScriptedGuardedHttpFetchService::fetch()` takes the
parameters of ddd 4.3's `GuardedHttpFetchService::fetch()`); test code only, no behaviour or requirement changes.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserAccessService::AGENT_ACCOUNT_RIGHTS_SERVICE_CLASS` | src/Domain/AI/Services/Browser/BrowserAccessService.php | README.md |
| `BrowserAccessService::isAccountReaderOfAllBrowserRows()` | src/Domain/AI/Services/Browser/BrowserAccessService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: done by a session that did not build the change. Review of `v1.1.1..HEAD` against `ddd-rights-specialist`:
  each of the five `applyReadRightsQuery()` returns `false` only on the path that adds no condition (a reader of every
  row), the own-rows path adds its condition and returns `true` (expand joins merge it; update and delete follow the
  read rule, covered by `BrowserRowRightsTest::testUpdateAndDeleteFollowTheReadRule`); no account binds account id 0.
  The predicate fails closed: no account, or a rights service without `isAccountReaderOfAllAgentRows()`, answers
  false. The changelog's claims hold: `isAccountReaderOfAllAgentRows()` exists in ddd-agents v0.46.0 (the oldest the
  `conflict` allows) and v1.0.0; `Account::isAdminWithAccessToAllResources()` (ddd 4.x) is SUPERADMIN, or ADMIN while
  the roles count as admin roles. `vendor/bin/phpunit`: 332 tests green (unit suite; the new
  `tests/Integration/Rights/BrowserRowRightsDatabaseTest.php` needs a database and was not run in this pass).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist`: the host
  checklist names the row rights and the predicate; `description` unchanged (it already routes through "rights" and
  "admin screens"; 1,010 characters, under the limit); metadata version at release.
- References and READMEs updated: README › install step 8 (row rights) and › "Admin"; CHANGELOG. `references/
  web-downloads.md` › "Admin routes and screens" states no rights of its own (it points to the same trait and hook),
  so nothing there contradicts the change.
- Stale knowledge removed: "an admin reads every session" (README › Admin, `BrowserSessionsAdminService`), "an admin
  sees every job" (`BrowserDownloadsAdminService`) and "an admin reads and writes every …" in the five repositories'
  doc comments now name the predicate. No renamed or removed public symbol; no package links into these sections.
- Standards (`ddd-standards`): no token, secret, setting or foreign-input concern touched; the "who reads every row"
  rule reuses ddd-agents' predicate instead of a role check of its own.
- Trigger questions (a fresh session picks the skill):

| Question | Skill picked |
|---|---|
| "Who may read all browser sessions and web downloads of every account, and how does a host narrow it?" | `ddd-module-agent-browser-specialist` (host checklist › row rights → `BrowserAccessService::isAccountReaderOfAllBrowserRows()`, override ddd-agents' `isAccountReaderOfAllAgentRows()`; README › install step 8) |
| "After the browser update a partner admin sees only its own sessions in the browser admin screen — bug or intended?" | `ddd-module-agent-browser-specialist` (row rights; CHANGELOG 1.1.2 host check: intended, scoped admins read their own rows) |
