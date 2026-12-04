# Knowledge check 0.9.1

Version: 0.9.1
Since: v0.9.0

## Changelog entries

- Host duty (head of the entry): multi-pod session deployments add the `preStop` sleep (5 s) and raise
  `terminationGracePeriodSeconds` to drain + 30 + 5 (635 with the default drain). — `renderer/README.md` › Host duties
  (`RENDER_DRAIN_TIMEOUT_SECONDS` + 30 + the preStop time); `renderer/deploy/k8s/sessions/README.md` › Rules (Ending a
  pod); `renderer/deploy/k8s/sessions/deployment.yaml`.
- fix(renderer): a SIGTERM / SIGINT during the start ends the pod at once with 0 — the entrypoint's trap while it waits
  for Xvfb, `lib/early-signals.mjs` (`takeOverSignals()`, preloaded with `node --import` and the first import of
  `server.mjs`) holds an early signal until the server takes it over; a pod still starting opens no further listener,
  takes no session and never reports ready. — `renderer/README.md` › "Several session pods" (Signal during the start)
  and › "Image and runtime"; SKILL.md › Pieces (Renderer image).
- fix(renderer): example manifest with `lifecycle.preStop` `sleep 5` and grace 635. — `renderer/deploy/k8s/sessions/README.md`
  › Rules (Ending a pod), `renderer/README.md` › Host duties.
- test(renderer): `test/signals.test.mjs`, `test/fixtures/signal-before-takeover.mjs`, the two signal cases of
  `test/entrypoint.test.mjs`, `RENDER_TEST_FAKE_CHROME_START_MS` of the stand-in sessions. — test files;
  CHANGELOG.md only.

## New symbols

No new PHP class, interface or trait since v0.9.0 (no PHP change).

| Symbol | Declared in | Knowledge |
|---|---|---|
| `takeOverSignals()` (renderer, JS) | renderer/lib/early-signals.mjs | renderer/README.md, SKILL.md |

## Knowledge pass (a session that did not build the change)

- Checked by: the maintainer session, which did not build the change; read `git diff v0.9.0..HEAD`
  (`docker-entrypoint.sh`, `lib/early-signals.mjs`, `server.mjs`, the manifest, the tests) against the CHANGELOG,
  `renderer/README.md`, `renderer/deploy/k8s/sessions/README.md` and SKILL.md.
- Skills new or updated, their `description` triggers: no new skill; SKILL.md › Pieces (Renderer image) names the
  early-signal behaviour (by the builder). The description is unchanged (renderer, sessions, deployment already named).
- Stale knowledge removed: grace 630 and "drain + 30" in the docs are replaced by 635 and "drain + 30 + preStop" (by the
  builder); the 0.9.0 entries of this file are superseded by this release's file.
- Findings of this pass: none.
- Trigger questions:
  1. "A renderer session pod that was stopped right after it started kept running for ten minutes and took sessions —
     why?" → `ddd-module-agent-browser-specialist`; `renderer/README.md` › "Several session pods" (Signal during the
     start): fixed in 0.9.1, older images drop the early signal.
  2. "Scaling the session deployment down loses a request now and then" → `ddd-module-agent-browser-specialist`;
     `renderer/deploy/k8s/sessions/README.md` › Rules (Ending a pod: `preStop` sleep, grace 635).

## Open points

None.
