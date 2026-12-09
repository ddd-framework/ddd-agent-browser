# Knowledge check 0.10.7

Version: 0.10.7
Since: v0.10.6

## Changelog entries

- fix(downloads): `saveWebPage` and `saveWebSite` no longer hold the tool call for a page capture. Before, the call worked on its job itself for the detach window and a capture started inside it ran to its end (PHP waits up to `BrowserRendererService::CAPTURE_TIMEOUT_SECONDS`, 190 s) before the rest became a background job: one call held a turn up to ~220 s. Now a page or site job by address whose call ddd-agents would move to the background (`BrowserDownloadBackgroundJobsService::mayRunJobOfCallInWorker()`: `decideAdmission(…, detachesRunningCall: true)`, which writes nothing) runs in the worker from the start: the call queues the first worker run at once (`BrowserDownloadMessage::$toolCallWindowEndsAt`) and reads the row every 500 ms (`BrowserDownloadsService::runJobInWorkerWithinWindow()`, `WINDOW_POLL_MILLISECONDS`). Ended in the window: the answer carries the result in the step, no background job, no notification. Still running at the window's end: the call starts the background job (`detachDownloadRunningInWorker()`, the worker run is not queued twice); a job the worker ended between the call's last read and that start is ended at once and stamped reported as the call's result (`endBackgroundJobAnsweredByTheCall()`: `claimEndOfJob()`, the outcome, `stampJobReported(TOOL_RESULT)`); an end the worker claimed first keeps its notification. A worker run inside the window (plus `BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS`, 30 s) starts no background job of its own and hands the mark to its next run; after it a run without a job starts one as before, so a call that died in its window still gets its job reported. A run that cannot be queued stops the job (`NOT_QUEUED_REASON`, resumable) and the failure goes on. Unchanged: a file job (its transfer keeps to the window), a save of the browser session's page (the turn must not move the session while it is captured) and a call ddd-agents refuses (a sub-agent, a synchronous drive, an evaluation, too many jobs) work on the job in the call as before. Uses only ddd-agents APIs present since 0.16.0. A subclass overriding `BrowserDownloadsService::runJob()`, `queueJob()` or `runWorkerSlice()` adds the new optional last parameter `?int $toolCallWindowEndsAt = null`. The run of a call is the protected `AgentWebSavesMCPPackage::runJobOfCall()`, which answers the value object `BrowserDownloadCallRun` (`$browserDownload` as stored after the run, `$agentBackgroundJob` or null). — references/web-downloads.md › the job paragraph under Code (worker from the start, 500 ms reads, detach at the window's end, `endBackgroundJobAnsweredByTheCall()`, `isWithinToolCallWindow()`, `NOT_QUEUED_REASON`, `runJobOfCall()` → `BrowserDownloadCallRun`, the optional `$toolCallWindowEndsAt` parameter for subclasses), › Background jobs of ddd-agents (three new rows: admitted call, window end, worker run inside the window + grace), › Traps (no consumer: a page job by address makes no progress in its call; cold worker) and › Troubleshooting ("holds the turn for minutes", "always answers still running"); README.md › Web downloads (first bullet, Host line: keep the consumer running); SKILL.md › rule 10 (the one worker run without a background job) and › Symptom → where; the tool timeouts' reasons (`MCPToolExecutionTimeout` of `saveWebPage` / `saveWebSite`).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserDownloadBackgroundJobsService::detachDownloadRunningInWorker()` | src/Domain/AI/Services/Browser/Agents/BackgroundJobs/BrowserDownloadBackgroundJobsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadBackgroundJobsService::endBackgroundJobAnsweredByTheCall()` | src/Domain/AI/Services/Browser/Agents/BackgroundJobs/BrowserDownloadBackgroundJobsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadBackgroundJobsService::mayRunJobOfCallInWorker()` | src/Domain/AI/Services/Browser/Agents/BackgroundJobs/BrowserDownloadBackgroundJobsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadCallRun` | src/Domain/AI/Entities/Browser/Agents/Downloads/BrowserDownloadCallRun.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadMessage::$toolCallWindowEndsAt` | src/Domain/AI/MessageHandlers/Browser/BrowserDownloadMessage.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserDownloadsService::NOT_QUEUED_REASON` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserDownloadsService::WINDOW_POLL_MILLISECONDS` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadsService::isWithinToolCallWindow()` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserDownloadsService::runJobInWorkerWithinWindow()` | src/Domain/AI/Services/Browser/Downloads/BrowserDownloadsService.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `b5177cd` since v0.10.6 reviewed against the code and the standards (`ddd-standards`: no token,
  link, secret or setting added; the two new timings are constants, the window stays ddd-agents'
  `AI.backgroundJobs.detachWindowSeconds`). phpunit 263 tests green (incl. `BrowserDownloadCallInWorkerTest`).
  `ddd-knowledge-check release --since v0.10.6` green (below).
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — the `description` now
  routes "saveWebPage holds the turn for minutes" (1,023 characters, within 1,024; no '#'; room made by shortening
  wording, no trigger dropped); rule 10 names the one worker run without a background job (the call's window);
  Symptom → where names `saveWebPage` / `saveWebSite` holding the turn.
- References and READMEs updated: references/web-downloads.md (job paragraph with every new symbol by class, background
  jobs table, Traps, Troubleshooting); README.md › Web downloads (first bullet, Host line); CHANGELOG.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here):
  - SKILL.md rule 10 said "never a worker run without a background job": a run queued by the call inside its window
    (plus `TOOL_CALL_WINDOW_GRACE_SECONDS`) is one now → the exception added.
  - references/web-downloads.md › Traps, "No consumer": a page or site job by address no longer progresses in its call
    at all without a consumer → said so.
  - `BrowserDownloadsService`: the docblock of `hasBackgroundJobs()` stood above the new `currentTime()` (two
    docblocks in a row) → moved back to `hasBackgroundJobs()`, `pauseMilliseconds()` got its own.
  - Checked and left: no knowledge says a page capture runs in the call for every save, or describes `runJobOfCall()`
    with a by-reference parameter (only the value object `BrowserDownloadCallRun` is documented); the `saveWebPage` /
    `saveWebSite` timeout reasons were rewritten with the change; `AgentWebPageSnapshotMCPPackage`,
    `AgentWebAssetsMCPPackage`, `AgentWebLogoMCPPackage` keep working in the call (held files), as documented; the
    agent skill text `config/app/AI/Skills/Agent/Web/Downloads.md` ("Done within 30 seconds: the answer has the
    result") still holds; ddd-clouddrive's `browser-file-sink.md` names no call timing. No symbol renamed or removed.
- Cold-worker risk documented: references/web-downloads.md › Traps (a downloads worker scaled to zero or started on
  demand spends the window starting; keep at least one consumer of `agent_browser_downloads` running), › Troubleshooting
  (a small page always answers "still running in the background"), README.md › Host line.
- Standards: no own variant of a concern with a standard; no new env variable or setting.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "saveWebPage blocks the agent's turn for three minutes before it answers — why, and how do we stop it?" →
     `ddd-module-agent-browser-specialist` (description: "saveWebPage holds the turn for minutes") → SKILL.md ›
     Symptom → where → references/web-downloads.md › Troubleshooting (session-page save, refused call, package before
     0.10.7).
  2. "Since the update every saveWebPage of a tiny page answers 'still running in the background as download dl-N' —
     what is wrong?" → `ddd-module-agent-browser-specialist` ("a download job is stuck") → references/web-downloads.md
     › Troubleshooting (cold or busy downloads worker) and › Traps (keep a consumer running).

## Findings of this pass

1. Not blocking, for the host: a page or site save by address now depends on a running consumer of
   `agent_browser_downloads` even for its first 30 s. A host that scales that worker to zero should keep at least one
   (documented in Traps, Troubleshooting and the README Host line).
2. Not blocking: SKILL.md `metadata.version` still says 0.10.6; the release bump sets it with the other version
   fields (as in 0.10.6: renderer `package.json` / lock, `BrowserRendererContract`, the sessions kustomization).
