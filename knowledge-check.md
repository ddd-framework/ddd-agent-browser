# Knowledge check 1.1.0

Version: 1.1.0
Since: v1.0.4

## Changelog entries

- **Host step: tokens as files** (`RENDER_TOKENS_<CLASS>_FILE`, `RENDER_PEER_TOKEN_FILE`, `RENDER_METRICS_TOKEN_FILE`;
  variable and file both set stop the start; a variable logs a warning, with the proxy it stops the start; the base
  deployment now mounts the Secret and sets the `_FILE` variables, an overlay that patches in the variables must drop
  them). — Taught by: CHANGELOG host steps; `renderer/README.md` › Environment table and › "Security fences" (Chrome's
  environment, tokens); `deploy/k8s/sessions/deployment.yaml` comments; `lib/secret-files.mjs` header; SKILL host
  checklist and troubleshooting row (`set RENDER_TOKENS_PROD or RENDER_TOKENS_PROD_FILE, not both`)
- **Host step: renderer caps** (`RENDER_RENDERER_HEAP_BYTES`, `RENDER_RENDERER_WASM_BYTES`). — Taught by: README ›
  Environment table, › "Security fences" (Renderer caps); `deployment.yaml` comment; `lib/chrome-arguments.mjs`
  (`rendererCapsFromEnv()`); SKILL host checklist
- **Host step: X display cookie** (xauth, no `-ac`; own entrypoints need the same). — Taught by: README › "Security
  fences" (X display); `docker-entrypoint.sh` comments; SKILL host checklist
- **Host step: egress proxy (opt-in)** with its start aborts (Node ≥ 24.5.0, secrets as `_FILE`, fetch self-test,
  `EGRESS_PROXY_MAX_CREDENTIAL_SECONDS` ≥ session maximum age + 300 s, cluster addresses outside the blocked ranges,
  `publishNotReadyAddresses`). — Taught by: CHANGELOG; `egress-proxy/README.md` (credential, environment, self-test
  host, control port, deploy); README › "Security fences" (Egress proxy) and Environment table;
  `deploy/k8s/sessions/network-policy-egress-proxy.yaml` header; SKILL host checklist and troubleshooting rows
  (self-test failed, `cluster addresses outside every blocked range`, `EGRESS_BYPASS`, refused `ws://`)
- **New blocked ranges** (`168.63.129.16/32`, `fec0::/10`, `2001::/23`, `::ffff:0:0:0/96`, `.svc`, absolute names). —
  Taught by: `egress-proxy/README.md` (built-in blocked set); README › "Security fences" (address guard); both
  NetworkPolicies; SKILL troubleshooting row (refused by design)
- **`RENDER_CHROME_SANDBOX=1` under gVisor: namespaces required.** — Taught by: README › "Security fences" (how the
  state is read, gVisor counters compared for equality only); `docs/b0-spike-runbook.md`; SKILL host checklist and
  troubleshooting row (namespace `unreadable` or shared → B0 spike, else `=0`)
- **Memory under gVisor** (949–953 MiB idle). — Taught by: README › "Image and runtime"; `deployment.yaml` resources
  comment; runbook › Known measurements; SKILL host checklist
- **feat(security): sandbox check with namespaces and forbidden switches; violation kills offenders, closes sessions
  (`sandboxLost`), not ready.** — Taught by: README › "Security fences"; `lib/chrome-sandbox-state.mjs`
  (`FORBIDDEN_SANDBOX_SWITCHES`, `SANDBOX_NAMESPACES`); SKILL troubleshooting row
- **fix(renderer): an unreadable process is no exit** (only ENOENT / ESRCH). — Taught by: README › "Security fences";
  SKILL troubleshooting row (`could not be read (EACCES …): the check is incomplete`)
- **fix(renderer): one normalised switch list** (`--no-sandbox=1`, `-no-sandbox`, GPU and utility switches). — Taught
  by: README › "Security fences"; SKILL host checklist (switch list, "read as Chrome reads them")
- **feat(egress): browser-egress-proxy.** — Taught by: `egress-proxy/README.md`; release workflow header (image)
- **feat(egress): the renderer through the proxy.** — Taught by: README › "Security fences" (Egress proxy, `/healthz`
  `egressProxy`); `lib/egress-proxy.mjs` header
- **fix(egress)** (bypass check `EGRESS_BYPASS`, fetch self-test, agents replaced not destroyed, revocation retries,
  IPv6 literal port, registry leak, cluster-address start check, key and control token read byte for byte as the proxy
  reads them). — Taught by: README › "Security fences" and Environment table; `egress-proxy/README.md` (Environment,
  Control port); SKILL troubleshooting rows
- **feat(limits):** tab and context reservation, action timeouts closing tab / session, caps, `oom_score_adj` 1000,
  downloads directory 0700. — Taught by: README › "Security fences" (Tabs and contexts, Action timeouts, OOM order,
  Downloads directory) and the session action table; SKILL troubleshooting row (`TIMEOUT` with `tabClosed`)
- **feat(security): Chrome's and Xvfb's environment, secrets from files, xauth.** — Taught by: README › "Security
  fences" (Chrome's environment, X display); `lib/chrome.mjs` (`CHROME_ENVIRONMENT_VARIABLES`)
- **Residual risks.** — Taught by: README › "Security fences" (Residual risk); `egress-proxy/README.md` › Control port;
  SKILL host checklist
- **test:** container suite, B0 spike, CI jobs. — Taught by: README › "Run and test locally" (`npm run test:container`, B0
  spike); `docs/b0-spike-runbook.md`; `.github/workflows/ci.yml`
- **docs:** the 1.0.4 gVisor text states the condition. — Taught by: CHANGELOG 1.0.4 (corrected), README, deployment
  comment, SKILL host checklist

## New symbols

None in PHP or the published npm package (`web/`). The renderer is the module's private npm package (`"private":
true`) and the egress proxy a Go program (`package main`): their new exports and functions (`egressProxySettingsFromEnv`,
`EgressFetchAgents`, `runEgressSelfTest`, `runEgressFetchSelfTest`, `readSharedSecretFileBytes`, `secretFromEnvOrFile`,
`findForbiddenSandboxSwitches`, `findSharedRendererNamespaces`, `applyRendererOomScores`, `rendererCapsFromEnv`, …)
are named in `renderer/README.md` where the behaviour needs them or documented in their file headers.

## Knowledge pass (a fresh session, not the one that built the change)

- Status: done by a session that built neither the change nor its review fixes (review of `v1.0.4..HEAD` against the
  two external reviews and the gVisor field facts, plus one fix commit: the shared key and control token are read as
  raw bytes like the proxy, the overlay host step for the token files).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist`:
  `description` now names "egress proxy" under Covers (1010 characters; `image,` and `a limit changes` dropped, both
  already covered by "renderer image mismatch" and "limits"); host checklist (tokens as files, caps, X cookie, egress
  proxy and its start aborts, residual risks, B0 spike); troubleshooting rows (proxy self-test, cluster addresses,
  `EGRESS_BYPASS`, refused requests, `TIMEOUT` with `tabClosed`, tokens set twice after the upgrade, unreadable
  processes, namespaces); metadata version.
- References and READMEs updated: `renderer/README.md` › "Security fences", Environment table, tests; `README.md`
  (pointer to the security settings and the runbook); `egress-proxy/README.md` (new); `docs/b0-spike-runbook.md` (new);
  `deploy/k8s/sessions/deployment.yaml` and both NetworkPolicies; CHANGELOG host steps.
- Stale knowledge removed: the 1.0.4 claim that `--oci-seccomp` is on by default in current runsc (field facts: off on
  the dev cluster, state `on` under RuntimeDefault) — corrected in CHANGELOG 1.0.4, README, deployment comment, SKILL.
  The deployment's `secretKeyRef` token variables are gone; the README and SKILL name the `_FILE` variables. No
  renamed or removed public symbol; no package links into these sections.
- Standards (`ddd-standards`): the proxy credential is an HMAC of the renderer and the Go proxy, not a PHP signed
  link: `JWTPayload` is not available to either (Node and Go, no PHP, no shared JWT library), the key is derived per
  purpose (`ddd-egress-proxy:context-credential`) like Core's purpose tokens, and one base key serves the one purpose.
  Accepted as the transport credential of a non-PHP service, not an own variant of the signed-link standard. Secrets
  come as mounted files (secret manager → Secret), settings as the renderer's and proxy's own process environment
  (container settings, no PHP config). No foreign input reaches an interpreter: the proxy parses only HTTP.
- Trigger questions (a fresh session picks the skill):

| Question | Skill picked |
|---|---|
| "After updating the browser renderer to 1.1.0 the session pods crash-loop with `set RENDER_TOKENS_PROD or RENDER_TOKENS_PROD_FILE, not both` — what changed?" | `ddd-module-agent-browser-specialist` (troubleshooting row → CHANGELOG host steps) |
| "How do I put the browser renderer behind the egress proxy, and which start errors can I expect?" | `ddd-module-agent-browser-specialist` (description "egress proxy" → host checklist → `egress-proxy/README.md`) |
| "The browser-egress-proxy pod exits with `cluster addresses outside every blocked range`." | `ddd-module-agent-browser-specialist` (troubleshooting row) |
| "We run the renderer with `RENDER_CHROME_SANDBOX=1` under gVisor — is 1.1.0 safe to roll out?" | `ddd-module-agent-browser-specialist` (host checklist → B0 runbook) |
| "Sandbox state `unknown` with `could not be read (EACCES)`: what does it mean?" | `ddd-module-agent-browser-specialist` (troubleshooting row) |
| "An agent action answers `TIMEOUT` with `tabClosed`." | `ddd-module-agent-browser-specialist` (troubleshooting row) |
| "A page in a browser session cannot open a `ws://` socket." | `ddd-module-agent-browser-specialist` (troubleshooting row: refused by design) |
