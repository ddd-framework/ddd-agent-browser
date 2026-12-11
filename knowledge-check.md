# Knowledge check 1.0.4

Version: 1.0.4
Since: v1.0.3

## Changelog entries

- **Host step before the upgrade** (hosts with `RENDER_CHROME_SANDBOX=1` or the older `RENDER_CHROME_NO_SANDBOX=0`:
  ignored by 1.0.3, enforced by 1.0.4, a runtime that cannot sandbox now crash-loops; under gVisor no seccomp profile
  inside the sandbox). — Taught by: CHANGELOG `## Unreleased` (host step paragraph); `renderer/README.md` › "Security
  fences" (Chrome sandbox, the gVisor `--oci-seccomp` requirement); `deploy/k8s/sessions/deployment.yaml` comment at
  `runtimeClassName`; SKILL host checklist and troubleshooting row (`cannot be told apart`)
- **Launch:** `launchChrome()` passes `chromiumSandbox` from the setting (`chromeLaunchOptions()`), no
  `ignoreDefaultArgs`; with 1.0.3 Playwright added `--no-sandbox` itself while log, health and metric said on. — Taught
  by: README › "Security fences" and › Environment (`RENDER_CHROME_SANDBOX`); `lib/chrome-arguments.mjs` and
  `lib/chrome.mjs` headers; SKILL troubleshooting row "started without its sandbox although RENDER_CHROME_SANDBOX=1"
- **The state is read from the processes** (`lib/chrome-sandbox-state.mjs`): `on` only without `--no-sandbox` and with
  every renderer under a seccomp-bpf filter of its own, else `off`, `mismatch`, `unknown`; a required sandbox that is
  not `on` ends the start (exit 1). — Taught by: README › "Security fences" (how the state is read, `Seccomp: 2` alone
  proves nothing, no `Seccomp_filters` under gVisor); SKILL host checklist and troubleshooting row
- **Processes started later** are read again every 30 s while `on`. — Taught by: README › "Security fences"
  (Processes started later; utility processes judged by `--no-sandbox` only; zygotes and GPU process not judged);
  SKILL troubleshooting row (`chrome runs a process without its sandbox`)
- **Reported:** `/healthz` `chromeSandbox`, `chromeSandboxState`, `chromeSandboxRequired` (authenticated callers
  only); `renderer_chrome_sandbox` 1 only for `on`; log fields. — Taught by: README › Contract table (`GET /healthz`),
  › "Security fences", › metrics list; `lib/endpoint-access.mjs` (`PRIVATE_HEALTH_FIELDS`)
- **Memory under gVisor** (about 920 MiB idle against 330 MiB under runc). — Taught by: README › "Image and runtime";
  `deployment.yaml` resources comment; SKILL host checklist

## New symbols

None in PHP or the published npm package (`web/`). The renderer is the module's private npm package (`"private":
true`); its new exports (`chromeLaunchOptions`, `chromeSandboxStateOf`, `watchChromeSandbox`, `inspectChromeSandbox`,
`readSandboxViolations`, `judgeChromeSandbox`, `runsUnderOwnSeccompFilter`, `readChromeProcessTree`,
`findChromeBrowserPids`) are named in `renderer/README.md` where the behaviour needs them or documented in their file
headers.

## Knowledge pass

- Status: done by a session that built neither part of the change (review of `v1.0.3..HEAD` plus one fix commit).
- Skills new or updated: no new skill. `ddd-module-agent-browser-specialist`: host checklist (gVisor without a seccomp
  profile inside, enforced since 1.0.4), troubleshooting row (`cannot be told apart`). `description` unchanged: the
  security settings (`RENDER_*`) and renderer troubleshooting already route there.
- References and READMEs updated: README › "Security fences" (gVisor `--oci-seccomp`, utility processes judged by
  `--no-sandbox` only), `deploy/k8s/sessions/deployment.yaml`, CHANGELOG host step.
- Stale knowledge removed: the builder's README and deployment comment said "a gVisor RuntimeClass plus `1`" as the
  whole recipe; with the example's `seccompProfile: RuntimeDefault` and current runsc (`--oci-seccomp` on by default,
  off up to release-20251020) that recipe crash-loops. Now named in every place that gives the recipe.
- Standards: no own token, HMAC, secret or settings variant; the sandbox switch stays an env setting of the renderer
  image (a process setting of the container, not a PHP config value).
- Fail-open review (`lib/chrome-sandbox-state.mjs`):
  - `/proc` parse errors: a missing `Seccomp` / `Seccomp_filters` / `PPid` parses to null and never counts as
    sandboxed; a whole-check error is `unknown`. An unreadable zygote hides its renderers: at launch that is
    `mismatch` (no renderer), in the 30 s re-read it is no violation (no renderer is no violation). Accepted: same uid,
    `status` and `cmdline` stay world-readable for non-dumpable processes.
  - PID reuse: root pids are fixed per launch, a lost browser process ends the server on disconnect. A suspect pid
    reused by a new renderer within 30 s could give a false violation (fail-closed); needs a pid wrap within 30 s.
  - Outside the tree: every Chrome process descends from the browser process by `PPid` (also in Chrome's PID
    namespace: `PPid` is read in the reader's namespace, on Linux and gVisor). A descendant without `--type=` (the
    crash handler) is left out but its children are still walked.
  - GPU and utility processes: judged by `--no-sandbox` only. Justified: they run no page content and their seccomp
    policy depends on the sandbox type Chrome assigns; a seccomp check would end every start.
  - Two-reads rule: a renderer without its filter that lives under 30 s is never flagged. Accepted: the re-read finds
    configuration drift, which repeats on every renderer, not single short-lived processes.
  - Exit race: a process gone between `readdir` and the reads is left out; a zombie has an empty `cmdline` and drops
    out as a non-Chrome descendant. Neither turns a state `on`.
- gVisor (from code and gVisor source, not run): gVisor's `/proc/<pid>/status` prints `Seccomp:` and `PPid:` but no
  `Seccomp_filters`. Without a profile inside the sandbox the browser process shows `Seccomp: 0` and a renderer's
  `Seccomp: 2` counts (`on`, test added). With the pod's profile loaded inside (current runsc default) the browser
  shows `Seccomp: 2`, the filters cannot be counted, the state is `mismatch` and a pod with `1` exits; RuntimeDefault
  also refuses Chrome's user namespaces there. Fix: the reason names this and the host step; README, deployment,
  SKILL and CHANGELOG name `--oci-seccomp=false` or `seccompProfile: Unconfined`. Sandboxed Chrome under runsc is still
  unproven (the builder's local runsc run crashed Chrome even with `--no-sandbox`): dev cluster first.
- Tests: renderer unit tests 168 pass (Node 24, `node:24` container), including two new cases (gVisor without a
  profile inside → `on`; with one → `mismatch` naming the host step). No PHP changed.

## Trigger questions

| Question | Skill picked |
|---|---|
| "After updating the browser renderer to 1.0.4 our gVisor session pods crash-loop with `state read from its processes: mismatch` — what do we change?" | `ddd-module-agent-browser-specialist` (troubleshooting row → README › "Security fences") |
| "We set `RENDER_CHROME_SANDBOX=1` before; is there anything to do before rolling out 1.0.4?" | `ddd-module-agent-browser-specialist` (host checklist → CHANGELOG host step) |
| "Our renderer reports `chromeSandboxState: mismatch` although `RENDER_CHROME_SANDBOX=1` — why?" | `ddd-module-agent-browser-specialist` (troubleshooting row) |
| "The renderer pod exited with `chrome runs a process without its sandbox` after running for a while." | `ddd-module-agent-browser-specialist` (troubleshooting row) |
| "How much memory does a session pod need under gVisor?" | `ddd-module-agent-browser-specialist` (host checklist) |
