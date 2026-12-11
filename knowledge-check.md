# Knowledge check 1.1.1

Version: 1.1.1
Since: v1.1.0

## Changelog entries

- **fix(renderer): a renderer that exits while its OOM score is set is no error** (EACCES / EPERM count as gone when
  the process's `status` is missing, its `State:` is `Z` or `X`, or it is no longer a renderer of the tree; `/healthz`
  `rendererOomScore.state` turns `failing` only when the same live renderer failed in two rounds in a row; the change
  is logged at `warn`, was `error`; no host step). — Taught by: CHANGELOG `## Unreleased`; `renderer/README.md` ›
  "Security fences" › OOM order (states, the two-round rule, the log lines, what counts as gone and why);
  `lib/chrome.mjs` (`isRendererGone()`, `applyRendererOomScores()`, `watchRendererOomScores()` doc comments); SKILL
  troubleshooting row (`rendererOomScore.state` `failing`, log `renderer OOM score not applied` at warn, the single
  EACCES at start of older images)

## New symbols

None in PHP or the published npm package (`web/`). The renderer is the module's private npm package (`"private":
true`); its change adds no export: `applyRendererOomScores()` returns two more fields (`gone`, `failedPids`) and takes
an optional `writeOomScoreAdj`, `watchRendererOomScores()` takes optional `rootPids` and `writeOomScoreAdj` (test
seams), all named in their doc comments. `isRendererGone()` is module-local.

## Knowledge pass (a fresh session, not the one that built the change)

- Status: done by a session that did not build the change. Review of `v1.1.0..HEAD` for fail-open paths: a live
  renderer that refuses every write is reported (`status` readable, state not `Z`/`X`, still a renderer of the tree →
  error in every round → `failing` from the second round); a `status` that cannot be read for a reason other than
  ENOENT / ESRCH counts as an error, not an exit; a pid reused by a foreign process is correctly gone (it is no longer a
  renderer of the tree); state machine `applied` → one failed round (`applied`, `errors` filled, nothing logged) → the
  same pid again (`failing`, one `warn`) → a clean round (`applied`, `info`). One test commit added (refused write on a
  live renderer, unreadable status, reused pid); no code defect found.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist`: one
  troubleshooting row; `description` unchanged (the symptom is reached through "renderer" and the troubleshooting
  table); metadata version.
- References and READMEs updated: `renderer/README.md` › "Security fences" › OOM order; CHANGELOG.
- Stale knowledge removed: the `watchRendererOomScores()` doc comment ("`failing` with the errors", "a failure is
  logged once per change"; now the two-round rule and `warn`); the README named only `/healthz` `rendererOomScore` and
  now states the states. No renamed or removed public symbol; no package links
  into this section.
- Standards (`ddd-standards`): no token, secret, setting or foreign-input concern touched; `/proc` is read as before.
- Trigger questions (a fresh session picks the skill):

| Question | Skill picked |
|---|---|
| "The browser renderer's `/healthz` shows `rendererOomScore.state: failing` and the log says `renderer OOM score not applied` — what is wrong and what must the host do?" | `ddd-module-agent-browser-specialist` (troubleshooting row → README › Security fences › OOM order) |
| "After a renderer pod starts under runc it logs one `renderer OOM score not applied` with `EACCES` — is that a problem?" | `ddd-module-agent-browser-specialist` (troubleshooting row: a dying renderer, counted as gone from 1.1.1) |
