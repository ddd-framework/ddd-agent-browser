# Knowledge check 0.11.0

Version: 0.11.0
Since: v0.10.10

## Changelog entries

- **Breaking (hosts): the ddd-agents floor is now 0.46.0** (Composer `conflict` `<0.46.0`, before `<0.16.0`). —
  README › Install step 1 and the downloads "Host:" paragraph (feature commit); references/web-downloads.md › Host
  checklist step 1 (feature commit) and › "The conversation view" (floor line added in this pass); SKILL.md › host
  setup paragraph (feature commit) and the new row "Conversation view" (added in this pass); composer.json `suggest`
  `^0.46.0`.
- **feat(agents): the conversation view of ddd-agents sees what the browser tools did and stored.** —
  references/web-downloads.md › "The conversation view (outcomes, phases, file list)" (feature commit; this pass adds
  the phase constants, `BrowserDownloadsService::recordFilesOfCall()`, the floor and how addresses are shortened);
  SKILL.md › row "Conversation view" and the description trigger (added in this pass). The changelog's "the ddd-agents
  release after 0.45.0" is reworded to "ddd-agents 0.46.0".
  - Outcomes (`BrowserDownloadOutcomesService`, action keys, counts, issue codes, `web.redirected`,
    `web.runsInBackground`, attempt key `logo@<host>`) — web-downloads.md, SKILL.md.
  - Phases `capture` / `download` (`AgentWebSavesMCPPackage::PHASE_CAPTURE`, `AgentWebSavesMCPPackage::PHASE_DOWNLOAD`,
    `AgentWebSavesMCPPackage::PHASE_FOLLOWED_BY_BACKGROUND_JOB`) — web-downloads.md.
  - Stored files once into the file list (`BrowserDownloadConversationFilesService`,
    `BrowserDownloadFileOrigins::$isRecordedInConversation`, no DDL; call vs worker slice; status check records
    nothing; fail-open) — web-downloads.md.
  - `AgentWebSavesMCPPackage::buildDownloadResponse()` optional parameters, `BrowserDownloadsService::buildOutcomeOfDownload()`
    — web-downloads.md (the builder), the parameters are optional and change no caller.

## New symbols

| Symbol | Knowledge |
|---|---|
| `BrowserDownloadOutcomesService` | references/web-downloads.md, SKILL.md |
| `BrowserDownloadConversationFilesService` | references/web-downloads.md, SKILL.md |
| `BrowserDownloadFileOrigins::$isRecordedInConversation` | references/web-downloads.md |
| `BrowserDownloadsService::buildOutcomeOfDownload()` | references/web-downloads.md, SKILL.md |
| `BrowserDownloadsService::recordFilesOfCall()` | references/web-downloads.md, SKILL.md (added in this pass) |
| `AgentWebSavesMCPPackage::PHASE_CAPTURE`, `AgentWebSavesMCPPackage::PHASE_DOWNLOAD`, `AgentWebSavesMCPPackage::PHASE_FOLLOWED_BY_BACKGROUND_JOB` | references/web-downloads.md (added in this pass) |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `47455ae` since v0.10.10 reviewed against the code and `## Unreleased` by a session that did not
  build it.
- **Developer skill:** the reference section existed; SKILL.md had only the floor in the host paragraph. Added: the
  "Conversation view" row (action keys, services, phases, file list, link to the reference), the phase constants and
  `recordFilesOfCall()` in the reference, the floor line and the address rule. `metadata.version` 0.11.0.
- **Skill description:** trigger "no web outcome in the conversation view" added; room made by "Builds" (was "Builds,
  changes"), "saving a page, site, file or logo", "download lifetimes", "renderer image mismatch", "a download job is
  STALLED, FAILED". 1,021 characters, no `#`, quoted. No new skill.
- **Stale floors:** no "0.16" floor left in README, the skill or its references; composer `suggest` names `^0.46.0`.
  `knowledge-check.json`: the consistency exceptions for `AgentStorageFactsProvider` / `AgentStorageFactsService`
  (only needed while the vendor was on ddd-agents 0.16) are removed; the gate passes without them. The skip in
  `BrowserStorageFactsProviderTest::setUp()` for an older ddd-agents stays (never taken under the floor).
- **ddd-standards / untrusted input:** no token, link, secret, setting or env variable. Every address in an outcome
  goes through ddd-agents' `ToolCallOutcomeText::shortenAddress()` (target via `ToolCallOutcomeTarget::url()`, issue
  addresses and the redirect target explicitly): host and path, no query or fragment. The recorded file's source
  address is shortened by ddd-agents when it writes the row. Stored files carry the drive node of the host's sink;
  opening them is left to the drive's state provider under the reader's rights.
- **Version fields (not changed in this pass, for the release):** `composer.json`, `metadata.version` (set to 0.11.0
  here), `BrowserRendererContract::CONTRACT_VERSION`, renderer/package.json and package-lock.json,
  renderer/deploy/k8s/sessions/kustomization.yaml, web/package.json, web/i18n-keys.json. The renderer is unchanged.

## Trigger questions

- "A site save ran as a background job; the conversation view shows the job but no saved files. When does the
  browser put them into the file list?" → `ddd-module-agent-browser-specialist` (references/web-downloads.md › "The
  conversation view": after each worker slice under the background job, before the job may end).
- "Why does the outcome of `saveWebPage` show `example.org/docs` and not the full address with `?session=…`?" → same
  skill (addresses as host and path through `shortenAddress()`).

## Findings of this pass

- No blocking finding.
- Not blocking: `BrowserDownloadConversationFilesService::filterUnrecordedStoredFiles()` returns
  `BrowserDownloadFile[]` (a list of objects on public surface; AGENTS.md "Arrays Are Not a Substitute for
  ValueObjects / ObjectSets" would make it a `BrowserDownloadFiles`).

## Checks

- `vendor/bin/phpunit`: 272 tests OK, 1871 assertions (vendor on ddd-agents 0.46.0).
- `vendor/bin/ddd-knowledge-check release --since v0.10.10 --dir .` (composer.json version set to 0.11.0 for the run,
  restored after): 8 new symbols (6 of them members of classes the tag had), 8 named, 0 findings, OK.
