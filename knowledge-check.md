# Knowledge check 0.9.0

Version: 0.9.0
Since: v0.8.0

## Changelog entries

- Breaking (head of the entry): the renderer's `sessionKey` has the form `<incarnation>.<secret>`
  (`^[0-9a-f]{16}\.[0-9a-f]{32}$`), a key of the old form answers `SESSION_GONE`; PHP keeps the key as opaque text.
  Host duties: renderer image before the PHP release, the first multi-pod rollout replaces the old deployment,
  `RENDER_PEER_SERVICE` = the headless Service, `RENDER_PEER_TOKEN` required in peer mode (a new value = replace all
  pods) plus a NetworkPolicy on 8081, the same caller tokens on every pod, `terminationGracePeriodSeconds` ≥
  `RENDER_DRAIN_TIMEOUT_SECONDS` + 30, the cap per pod. — `renderer/README.md` › "Several session pods" › Host duties
  and › Environment; README › "Renderer contract" (key form, opaque in PHP); SKILL.md › Host checklist and › Pieces
  (Renderer image).
- feat(renderer): sessions over N pods without an external store — the key names the holding pod, any pod forwards to
  that pod's peer port (`RENDER_PEER_PORT`, 8081, there answered locally only), a create goes to the pod with the most
  room (`429` with `Retry-After: 60` when every pod is full), `SESSION_GONE` `cause: podGone`, `502` / `504` (240 s), a
  non-fitting key of up to 64 characters is `SESSION_GONE (unknown)`, the peer table (DNS of the headless Service plus
  self-registration on `GET /peer/state`, at most 64 entries, rounds every 10 s, the first at most about 2 s, the
  one-second rediscovery gap waited out), the next candidate also on a connection that breaks before the answer
  headers. — `renderer/README.md` › "Several session pods" (peer mode, two listeners, peer table, routing, forwarding
  faults, placement), › Sessions; README › "Renderer contract"; SKILL.md › Symptom → where (podGone row) and the reason
  table (`SESSION_GONE`, 429, 502 / 504).
- feat(renderer): drain on SIGTERM in peer mode (`lib/peer/drain.mjs`, `createDrain()`) — open sessions keep working,
  creates go elsewhere, close when empty or after `RENDER_DRAIN_TIMEOUT_SECONDS` (600), a second signal closes at once;
  a single pod closes at once. — `renderer/README.md` › "Several session pods" › Drain (module and function named by
  this pass); `renderer/deploy/k8s/sessions/README.md` and `deployment.yaml` (grace period 630).
- feat(renderer): `/healthz` of the session roles adds `pod {incarnation}`, `caps`, `draining`, `peerService`, in peer
  mode `peers {seen, reachable, checkedAt}` (200 after the first peer round, then independent of peers, 200 while
  draining); `GET /metrics` on the peer port (`lib/metrics.mjs`, `createMetrics()`, eight series, `timeout` for a
  silent placement, `count(name, labels, 0)` declares fixed-label series); `X-Render-Incarnation` on the peer port. —
  `renderer/README.md` › "Common contract" (`/healthz` row) and › "Several session pods" (`GET /metrics`, two
  listeners; `createMetrics()` named by this pass); README › "Renderer contract" › Health.
- feat(renderer): `RENDER_SESSION_IDLE_SECONDS` (300, at least 30, `max(idle, 900)` with a waiting release),
  `RENDER_SESSION_MAX_SECONDS` (1800, at least the idle time), a bad value stops the start, `limits` carry the values in
  force. — `renderer/README.md` › Environment and › Sessions (Limits); README › "Renderer contract" (Deadlines).
- feat: `BrowserSessionAnswer::isBusy()` (HTTP 429 or `BUSY`); `BrowserDownloadWorkService::capturePage()` keeps the
  page PENDING on a 429 and the slice waits `AI.Browser.downloads.busyRetrySeconds`. — `references/web-downloads.md` ›
  Worker and › Configuration (`busyRetrySeconds` 30); SKILL.md reason table (HTTP 429); README › "Renderer contract".
- feat: `BrowserRendererHealth::$podIncarnation`, `$isDraining`, `$peersSeen`, `$peersReachable` (read tolerantly by
  `ArgusBrowserRendererHealth`) and `missesPeers()`; `BrowserRendererService::checkDeployment()` reports `the answering
  pod reaches x of y peers (…)`; `app:agent-browser:check-renderer` names the answering pod
  (`BrowserCheckRenderer::buildPodLine()`) and adds the four fields to its JSON rows. — README › "Renderer contract" ›
  Health and › Console (`buildPodLine()` and the JSON fields named by this pass); SKILL.md › Pieces (Renderer image)
  and › Symptom → where.
- feat: `BrowserSessionAnswer::isForwardingFailure()` (HTTP 502 or 504); `capturePage()` treats it like a transport
  failure on the navigation and the capture (page PENDING, the job waits, bounded by `stallTimeoutSeconds`). —
  `references/web-downloads.md` › Worker (reason prefix `waiting for the renderer, it is not reachable:`); SKILL.md
  reason table (HTTP 502 / 504); README › "Renderer contract".
- docs: example manifests `renderer/deploy/k8s/sessions/` (Deployment with 3 replicas, rolling update with drain,
  ClusterIP and headless Service, PodDisruptionBudget, NetworkPolicy) with README and acceptance run. — the knowledge
  itself; linked from `renderer/README.md` › "Several session pods" and SKILL.md › Pieces.
- test(renderer): unit tests (`test/drain.test.mjs`, `test/metrics.test.mjs`, `test/peer.test.mjs`), container test with
  three pods (`test/integration/peers.test.mjs`), cluster acceptance (`test/cluster/acceptance.mjs`,
  `RENDER_ACCEPTANCE_TOKEN`); PHP `BrowserRendererPodsTest`, the 429 / 502 / 504 cases of `BrowserDownloadJobTest`. —
  `renderer/README.md` › Tests; `renderer/deploy/k8s/sessions/README.md` › Acceptance. PHP tests: CHANGELOG.md only.

## New symbols

No new PHP class, interface or trait since v0.8.0 (the tool counts 0 new symbols). New public members of existing
classes, all named by the standing knowledge:

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserSessionAnswer::isBusy()` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md, SKILL.md, README.md |
| `BrowserSessionAnswer::isForwardingFailure()` | src/Domain/AI/Entities/Browser/Sessions/BrowserSessionAnswer.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md, SKILL.md, README.md |
| `BrowserRendererHealth::$podIncarnation`, `$isDraining`, `$peersSeen`, `$peersReachable` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererHealth.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md, README.md |
| `BrowserRendererHealth::missesPeers()` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererHealth.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md, README.md |
| `BrowserCheckRenderer::buildPodLine()` | src/Symfony/Commands/Browser/BrowserCheckRenderer.php | README.md › Console |
| `createDrain()` (renderer, JS) | renderer/lib/peer/drain.mjs | renderer/README.md |
| `createMetrics()` (renderer, JS) | renderer/lib/metrics.mjs | renderer/README.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v0.8.0..HEAD` (the PHP changes in
  `BrowserSessionAnswer`, `BrowserRendererHealth`, `ArgusBrowserRendererHealth`, `BrowserRendererService`,
  `BrowserDownloadWorkService`, `BrowserCheckRenderer`; the renderer's `server.mjs`, `lib/peer/*`, `lib/metrics.mjs`,
  `lib/session/manager.mjs`; the manifests in `renderer/deploy/k8s/sessions/`) and checked the CHANGELOG, README,
  `renderer/README.md`, `renderer/deploy/k8s/sessions/README.md`, SKILL.md and `references/web-downloads.md` against it.
  Spot-checked in code: the key pattern and the 64-character limit, connect 2 s / idle 240 s, rounds 10 s, first round
  2 s, at most 64 peers, `Retry-After: 60`, drain 600 s, idle minimum 30 s / 900 s with a waiting release, the eight
  metric names and the result labels, `X-Render-Incarnation`, the env variables of the code against the Environment
  table, the manifests (3 replicas, maxSurge 1 / maxUnavailable 0, grace 630, headless Service with
  `publishNotReadyAddresses`, NetworkPolicy on 8081).
- Skills new or updated, their `description` triggers: no new skill. SKILL.md (by the builder): Pieces › Renderer image,
  the reason table (`podGone`, 429, 502 / 504), Host checklist (several session pods), Symptom → where (podGone row).
  The description is unchanged.
- References and READMEs updated: by the builder `references/web-downloads.md` › Worker, README › "Renderer contract",
  `renderer/README.md` (Environment, Sessions, "Several session pods", Tests), the new
  `renderer/deploy/k8s/sessions/README.md`. This pass: README › Console (`BrowserCheckRenderer::buildPodLine()`, the
  four JSON fields), `renderer/README.md` › Drain (`lib/peer/drain.mjs`, `createDrain()`) and › `GET /metrics`
  (`createMetrics()`). `web/README.md` needs no change (no web change).
- Stale knowledge removed: none found; the session key described as "random 32 hex" in README › "Renderer contract"
  was already replaced by the builder; SKILL.md › Pieces no longer pins the contract to 0.7.0.
- Findings of this pass: none in code. Docs gaps listed above, all fixed before the tag.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After scaling the browser renderer's session deployment to three pods, half of the browser tool calls answer
     `SESSION_GONE` with cause `podGone` — what is wrong?" → `ddd-module-agent-browser-specialist` (description:
     renderer, sessions); SKILL.md › Symptom → where (peer token, NetworkPolicy on 8081, headless Service) and
     `renderer/README.md` › "Several session pods" › Host duties.
  2. "`app:agent-browser:check-renderer` says `the answering pod reaches 1 of 2 peers` — is the deploy broken?" → same
     skill; README › "Renderer contract" › Health (`missesPeers()`, a pod that is starting) and › Console (a second run
     may show another pod).
