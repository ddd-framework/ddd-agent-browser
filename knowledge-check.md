# Knowledge check 0.7.3

Version: 0.7.3
Since: v0.7.2

## Changelog entries

- fix: a worker slice reads and writes the job's own rows without row rights and acts as the job's operator; the drive
  sink writes in the operator's own USER call context. — skill `ddd-module-agent-browser-specialist`: SKILL.md rule 9;
  `references/web-downloads.md` › Worker, transport and retries (first bullet), Troubleshooting (row "a slice's drive
  write is refused")
- fix: a job whose operator no longer resolves ends FAILED with `BrowserDownloadsService::NO_OPERATOR_REASON` (new
  `abortJob()`, no drive write, reported to the conversation). — SKILL.md rule 9; `references/web-downloads.md` ›
  Job model (services list names `abortJob()`), Worker, transport and retries, Troubleshooting (row "a job ended FAILED
  with `NO_OPERATOR_REASON`")
- refactor: `BrowserDownloadHandler` is a thin dispatcher; the slice lives in `BrowserDownloadsService::runWorkerSlice()`
  with the seams `findOperatorAccount()` and `actAsOperator()`; tests `BrowserDownloadOperatorTest`. —
  `references/web-downloads.md` › Job model (services list), Worker, transport and retries (handler → `runWorkerSlice()`,
  protected seams, retries and no rethrow in `runWorkerSlice()`), Traps (retry chain)
- test (no changelog entry, test-only): the suite also runs inside a host's `vendor/` (host autoloader fallback in
  `tests/bootstrap.php`). — AGENTS.md › Tests

## New symbols

None below `src/` as new classes, commands, `index.ts` names or `exports` subpaths (report: 0 new symbols). New public
members of an existing class (`runWorkerSlice()`, `abortJob()`, `NO_OPERATOR_REASON`) and protected seams
(`findOperatorAccount()`, `actAsOperator()`) are named in `references/web-downloads.md`.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v0.7.2..HEAD` (`BrowserDownloadHandler`,
  `BrowserDownloadsService`, `tests/bootstrap.php`, `BrowserDownloadOperatorTest`) and checked every statement of
  SKILL.md and `references/web-downloads.md` about the worker against it.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist` description
  unchanged (already triggers on "a download job is stuck, STALLED or FAILED" and "the downloads transport is wired";
  1010 chars, no `#`). Body: rule 9 now says the slice runs as the job's operator and an operator gone ends FAILED.
- References and READMEs updated: `references/web-downloads.md` (the builder's update of Worker, transport and
  retries; this pass added `runWorkerSlice()` / `abortJob()` to the services list, fixed the Traps retry line, added two
  Troubleshooting rows); AGENTS.md › Tests (host-vendor bootstrap). README.md needs no change (it does not describe the
  worker; Renderer contract unchanged); `web/README.md` unchanged (no web change).
- Stale knowledge removed: SKILL.md rule 9 said the slices retry "inside the handler" and the handler never rethrows —
  now `runWorkerSlice()`; the Traps bullet said "the handler's own" retries; the previous reference text "the handler
  runs as a system job" was already replaced by the builder.
- Findings and fixes of this pass: the docs fixes above. One code note outside the docs scope: in
  `BrowserDownloadsService` the docblock `/** Closes the job's own renderer session (never the conversation's) */` now
  stands above `findOperatorAccount()`'s docblock instead of above `closeRendererSession()` (cosmetic, no behaviour).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "A download job ended FAILED right away with 'the account that started the download no longer exists' — why?" →
     `ddd-module-agent-browser-specialist` (description: "a download job is stuck, STALLED or FAILED"); answer in
     `references/web-downloads.md` › Troubleshooting and Worker, transport and retries (`NO_OPERATOR_REASON`,
     `abortJob()`).
  2. "Under which account does the download worker write into the drive, and why does the drive refuse a slice?" →
     same skill; SKILL.md rule 9, `references/web-downloads.md` › Worker, transport and retries (operator's USER
     context, never SYSTEM) and Troubleshooting.
  3. "How do I change how the download worker picks the account it runs as?" → same skill; `references/web-downloads.md`
     › Worker, transport and retries (protected seams `findOperatorAccount()` / `actAsOperator()` of
     `BrowserDownloadsService`).
  4. "How do I run the package's phpunit suite inside my app's vendor/?" → AGENTS.md › Tests (read by a session working
     in the package checkout; no skill needed).
