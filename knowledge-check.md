# Knowledge check 1.0.4

Version: 1.0.4
Since: v1.0.3

## Changelog entries

- **Launch:** `launchChrome()` passes `chromiumSandbox` from the setting (`chromeLaunchOptions()`), no
  `ignoreDefaultArgs`; with 1.0.3 Playwright added `--no-sandbox` itself while log, health and metric said on. — Taught
  by: `renderer/README.md` › "Security fences" (Chrome sandbox) and › Environment (`RENDER_CHROME_SANDBOX`);
  `lib/chrome-arguments.mjs` and `lib/chrome.mjs` headers; SKILL troubleshooting row "started without its sandbox
  although RENDER_CHROME_SANDBOX=1" (an image of 1.0.3 or older never sandboxed Chrome)
- **The state is read from the processes** (`lib/chrome-sandbox-state.mjs`): `on` only without `--no-sandbox` and with
  every renderer under a seccomp-bpf filter of its own (`Seccomp: 2` with more `Seccomp_filters` than the browser
  process), else `off`, `mismatch`, `unknown`; a required sandbox that is not `on` ends the start (exit 1). — Taught
  by: README › "Security fences" (how the state is read, why `Seccomp: 2` alone proves nothing, unreadable processes
  never count as sandboxed); `deployment.yaml` comment; SKILL host checklist and troubleshooting row
- **Processes started later** are read again every 30 s while `on`; a violation turns the state to `mismatch` and, when
  required, ends the process. — Taught by: README › "Security fences" (Processes started later, what is not judged:
  zygotes, GPU process); SKILL troubleshooting row (`chrome runs a process without its sandbox`)
- **Reported:** `/healthz` `chromeSandbox` (true only for `on`), `chromeSandboxState`, `chromeSandboxRequired`, all for
  authenticated callers only; `renderer_chrome_sandbox` 1 only for `on`; log fields `sandbox` / `sandboxRequired`,
  `listening` `chromeSandboxRequired`. — Taught by: README › Contract table (`GET /healthz`), › "Security fences"
  (`/healthz`), › metrics list; `lib/endpoint-access.mjs` (`PRIVATE_HEALTH_FIELDS`)
- **Memory under gVisor** (about 920 MiB idle against 330 MiB under runc). — Taught by: README › "Image and runtime";
  `deployment.yaml` resources comment; SKILL host checklist

## New symbols

None in PHP or the npm package. The renderer is the module's private npm package; its new exports
(`chromeLaunchOptions`, `chromeSandboxStateOf`, `watchChromeSandbox`, `inspectChromeSandbox`,
`readSandboxViolations`, `judgeChromeSandbox`, `runsUnderOwnSeccompFilter`) are named in `renderer/README.md` where the
behaviour needs them or documented in their file headers.

## Knowledge pass

- Status: written by the session that finished the change (the first builder's session ended uncommitted); a pass by
  a session that built neither part is still open before the tag.
- Skills new or updated: no new skill. `ddd-module-agent-browser-specialist`: host checklist (state read, re-read
  every 30 s, gVisor memory), two troubleshooting texts. `description` unchanged (no new trigger: the sandbox
  crash-loop and security settings were already named).
- References and READMEs updated: `renderer/README.md` › "Security fences", Contract table, Environment, metrics,
  "Image and runtime"; `deploy/k8s/sessions/deployment.yaml` comments; CHANGELOG `## Unreleased`.
- Stale knowledge removed: "state logged from the setting" and "`Seccomp: 2` means sandboxed" are gone from README,
  SKILL and the metric help text. PHP reads none of the new `/healthz` fields (`BrowserRendererHealth` unchanged).
- Fail-open review:
  - A `/proc` read error of the whole check is `unknown` (never `on`); a single unreadable process is left out, so
    `on` still needs a renderer read with its own filter and the browser process read.
  - Docker's default seccomp profile shows `Seccomp: 2` / `Seccomp_filters: 1` on every process of the container
    (measured): the first version judged a `--no-sandbox` Chrome there as `mismatch` and could have judged a Chrome
    whose renderer never set its own filter as `on`. Fixed: a renderer counts only with more filters than the browser
    process (or with the browser process outside any filter).
  - New renderers after the probe: re-read every 30 s while `on` (two reads for a renderer without its filter,
    `--no-sandbox` at once).
  - Zygotes run no page and are not judged; `--no-zygote-sandbox` is not counted as `--no-sandbox`. The GPU process
    runs from the unsandboxed zygote with `Seccomp: 0` (measured) and is not judged: stated in the README.
- Tests: renderer unit tests 168 pass (Node 24; `engines` asks for it). Real runs of the image (arm64, Chrome 159):
  Docker default seccomp + `RENDER_CHROME_SANDBOX=1`: exit 1, `did not start with its sandbox`; default seccomp +
  `0`: state `off` (reasons: `--no-sandbox` on all processes, renderers only under the runtime's filter);
  `seccomp=unconfined` + `1`: state `on`, renderers `Seccomp: 2` / `Seccomp_filters: 1` in their own PID namespace,
  browser and zygotes `Seccomp: 0`, still `on` after the 30 s re-reads with a session open. `/healthz` without
  `X-Render-Token` (tokens set) names no `chromeSandbox*`, `sessions` or `caps`; `/metrics` without its Bearer `401`.
  gVisor (`runsc do`, release 20261207.3, Docker Desktop arm64): Chrome ends with SIGTRAP at its start even with
  `--no-sandbox`, so the sandbox could not be tried there; the 920 MiB figure stays from the dev cluster. No PHP
  changed.

## Trigger questions

| Question | Skill picked |
|---|---|
| "Our renderer reports `chromeSandboxState: mismatch` although `RENDER_CHROME_SANDBOX=1` — why?" | `ddd-module-agent-browser-specialist` (troubleshooting row → README › "Security fences") |
| "How much memory does a session pod need under gVisor?" | `ddd-module-agent-browser-specialist` (host checklist) |
| "The renderer pod exited with `chrome runs a process without its sandbox` after running for a while." | `ddd-module-agent-browser-specialist` (troubleshooting row) |
