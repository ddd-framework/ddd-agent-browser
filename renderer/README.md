# ddd-agent-browser renderer

The browser half of `mgamadeus/ddd-agent-browser`: it renders **public** web pages and runs browser sessions an agent
drives by refs. The PHP module calls it over HTTP. The image is built from this folder and released with the package
(`ghcr.io/ddd-framework/ddd-agent-browser-renderer:<version>`), and its contract version is the package version.

- **Engine:** real Google Chrome stable, headed in Xvfb, driven by Patchright (the Playwright API without its CDP
  leaks). Camoufox (Firefox) can be tried once after a bot challenge on a screenshot when the host switches it on
  (`RENDER_CAMOUFOX=1`; off by default, "Security fences"). A challenge is never solved.
- **Consent banners:** rejected with `@duckduckgo/autoconsent` (opt-out) plus own site rules, then hidden with the
  cosmetic CSS of Fanboy's Cookie List. Nothing ever clicks "accept".
- **Network:** only public addresses on ports 80 and 443. Every request of every tab, frame, worker and redirect hop
  is checked against the address guard inside the browser (CDP Fetch per page; site isolation is off so cross-site
  frames are covered), the address each answer came from is checked again (DNS rebinding), next to the NetworkPolicy
  of the deployment and the URL check of the caller ("Security fences").
- **No data in the browser:** no profile, no logins, no credentials, no uploads, no permissions. A session's cookies
  live until it ends.

## Security fences

One renderer serves every account of a host, so each fence below keeps one caller's page from reaching another's
sessions or the pod.

- **Ports and loopback.** The guard refuses every port other than 80 and 443 (`ALLOWED_PORTS` in `lib/guard.mjs`: what
  the NetworkPolicy lets out) and every loopback, link-local and private address in any spelling (`127.1`,
  `2130706433`, `[::ffff:127.0.0.1]`, `[::127.0.0.1]`, `localhost`), on the tab's CDP layer (every request and redirect
  hop, before it is sent) and in the context route layer. A NetworkPolicy never applies to loopback inside the pod;
  with the port rule a host rebound to loopback or to a peer pod reaches no renderer port (8080, 8081). The IPv6
  prefixes that embed an IPv4 address of any range are refused too (NAT64 `64:ff9b::/96` and `64:ff9b:1::/48`, 6to4
  `2002::/16`, IPv4-translated `::ffff:0:0:0/96`, Teredo inside `2001::/23`), and so are the deprecated site-local
  `fec0::/10` and Azure's WireServer `168.63.129.16` (platform metadata on port 80, public by its range); a `.svc` name
  is refused before any lookup. A cluster whose pod or service range lies outside RFC 1918 (some managed clusters use public-looking
  ranges for services) names it in `RENDER_BLOCKED_ADDRESSES` and in the NetworkPolicy's `except` list: the guard and
  the policy only know the private ranges.
- **Own pages (the one exception).** A stateless render with a valid `ownPageToken` for a host of
  `RENDER_OWN_PAGE_HOSTS` opens that host alone, at the addresses pinned at the start of the render and on the ports of
  its entry (Screenshot › Own pages). Only on a `RENDER_ROLE=stateless` renderer behind the egress proxy (else the start
  stops). Loopback, link-local, metadata and NAT64 addresses stay refused for it too; every session, every other host,
  every render without the token keeps the rules above.
- **DNS rebinding.** Chrome resolves a host again after the guard did. The verdict on a host holds 30 s
  (`VERDICT_TTL_MS`), then the host is resolved again; and the address each answer came from (`remoteIPAddress`,
  `remotePort` of the response) is checked again (`AddressGuard#checkConnectedEndpoint()`): a non-public one blocks the
  host for the rest of the session or render, a document from it is replaced by `about:blank` (a session's
  navigation answers `BLOCKED`, a screenshot fails `BLOCKED`), and the session log shows `blocked` with `layer:
  "answer"`. The request itself has left by then; the port rule and the NetworkPolicy are what keep it from a service.
- **WebSockets** pass no interceptor: CDP Fetch does not pause them, and Patchright's `routeWebSocket` stalls every
  socket of a page without calling its handler (Patchright 1.64.3, Chrome 158: checked), so it is not used. The
  NetworkPolicy (80 / 443, public ranges) fences them; on loopback nothing in the pod accepts a WebSocket upgrade (both
  ports cut every upgrade).
- **Workers and preloading.** A dedicated worker's requests pass both layers; service workers are blocked
  (`serviceWorkers: 'block'` on every context). Two request sources pass no layer at all, so they are switched off:
  shared workers (`--disable-shared-workers`: a shared worker is its own target; pages see no `SharedWorker`) and
  speculation-rules preloading (prefetch and prerender run in the browser process; the image installs the managed
  Chrome policy `lib/chrome-policy.json`, `NetworkPredictionOptions: 2`, at `/etc/opt/chrome/policies/managed/`). A
  renderer started outside the image (a local run) has no such policy. WebRTC sends no UDP outside a proxy
  (`--force-webrtc-ip-handling-policy=disable_non_proxied_udp`).
- **Stateless screenshots** take only `http` and `https` addresses (anything else: 400 at intake). A render has the
  tab's CDP layer, a context route layer (a request of any other page is refused, the first URL of every request
  checked again) and a popup guard (any other page of the context is closed at once).
- **Camoufox** (`RENDER_CAMOUFOX`, off by default): Firefox has no CDP, so a redirect hop and the address of an answer
  are judged only after the request was sent; the Chrome path checks every hop before. A host that wants the
  bot-challenge fallback sets `RENDER_CAMOUFOX=1` and relies on the NetworkPolicy for those hops; its route layer still
  checks every first URL (ports, loopback), refuses other pages' requests, and fails a render whose page or redirect
  went to a private address.
- **Chrome sandbox** (`RENDER_CHROME_SANDBOX`, `0` by default): without the sandbox one renderer exploit reaches every
  session in the pod and the tokens in the renderer's environment (caller, peer and metrics tokens). Most clusters cannot run it (runc with the RuntimeDefault seccomp profile, AppArmor restricting
  unprivileged user namespaces). The way to switch it on: a gVisor RuntimeClass for the pod plus
  `RENDER_CHROME_SANDBOX=1`, tried on a dev deployment first. The pod's seccomp profile matters only where runsc
  applies it inside the sandbox (runsc `--oci-seccomp`): then the browser process shows a filter, RuntimeDefault refuses
  the user namespaces Chrome's sandbox needs, gVisor names no `Seccomp_filters`, and the check reports `mismatch`
  (exit 1); turn `--oci-seccomp` off for the RuntimeClass or use `seccompProfile: Unconfined` (a namespace that
  enforces Pod Security `restricted` refuses Unconfined). Without `--oci-seccomp` RuntimeDefault stays on the host side
  and the sandbox starts: measured on a dev cluster (gVisor, RuntimeDefault, `RENDER_CHROME_SANDBOX=1`): state `on`,
  idle pod 949–953 MiB, no restarts. The namespace links (below) were readable there for every Chrome process; under
  gVisor their values are small counters (`pid:[8]`), so they are only compared for equality, and `/proc/<pid>/status`
  names only `PPid` and `Seccomp`. The B0 spike reads them with a page open (the package's `docs/b0-spike-runbook.md`). With `1` Chrome is launched with `chromiumSandbox: true`
  and without `--no-sandbox` in its own switches (Playwright adds `--no-sandbox` to its default switches by itself
  unless `chromiumSandbox` is `true`; no `ignoreDefaultArgs` is passed); when it cannot start sandboxed the start fails
  with the cause (exit 1), never a silent `--no-sandbox`. Up to 1.0.3 the option was missing: with `1` every Chrome
  process still ran with `--no-sandbox` and `Seccomp: 0` while log, health and metric said on. Site isolation stays
  off with either value: the guard's CDP layer sees a cross-site frame only in the page's own process (with isolation a
  cross-site frame's early redirect hop left before a per-frame interceptor could attach); the sessions and renders are
  separate browser contexts, which never share a renderer process. What stays: inside one session or render the
  frames of all sites share one process, so a compromised or Spectre-type page reads the other frames of that same
  session (only what that session itself holds).
  **The state reported is read from Chrome's processes, never taken from the setting** (`lib/chrome-sandbox-state.mjs`,
  after every launch in `launchChrome()`): the browser process (the pid Patchright's in-process driver holds, else the
  child of node on Playwright's pipe) and its descendants by `PPid` in `/proc/<pid>/status`; a probe context with one
  blank page makes a renderer process to judge, then it is closed. The switches of `/proc/<pid>/cmdline` are read as
  Chrome reads them (`--` or `-`, the name up to `=`: `--no-sandbox=1` is `--no-sandbox`; one list,
  `FORBIDDEN_SANDBOX_SWITCHES`, for the start and the re-read). `on`: every process of the tree was read, no Chrome
  process carries `--no-sandbox` (`--no-zygote-sandbox` does not count) or another switch that moves or drops a
  sandbox (`--renderer-cmd-prefix`, `--no-zygote`, `--single-process`, `--disable-gpu-sandbox`,
  `--utility-cmd-prefix`, `--gpu-launcher`, `--allow-sandbox-debugging`), and every renderer (the zygote's children) runs under
  a seccomp-bpf filter of its own (`Seccomp: 2` with more `Seccomp_filters` than the browser process) AND in pid, net
  and user namespaces other than the browser process's (`/proc/<pid>/ns/*`; a link that cannot be read counts as
  shared). The mount namespace is not judged: under runc the renderers share the browser's (measured), their sandbox
  is a chroot into an empty directory (`/proc/<renderer>/root` is an emptied `fdinfo`; the X socket path is not
  there). `Seccomp: 2` alone
  proves nothing: a container runtime's profile (Docker's default, Kubernetes' RuntimeDefault) puts every process
  of the container under its filter (measured: `--no-sandbox` Chrome under Docker's default profile, every process
  `Seccomp: 2`, `Seccomp_filters: 1`). Without `Seccomp_filters` (kernels before 5.9) a renderer counts only when the
  browser process runs outside any filter (`Seccomp: 0`, as under gVisor, whose host-side filter the container never
  sees). `off`: every Chrome process carries `--no-sandbox` and no renderer has a filter of its own; `mismatch`:
  anything between (also: no renderer found, the browser process not read); `unknown`: no `/proc` (not Linux), no
  browser process, or a process that could not be read. Only a process that exited (ENOENT / ESRCH on its `status` or
  `cmdline`) leaves the check; any other read error (EACCES, …) keeps it in as unreadable, and the check is incomplete:
  `unknown` at the start (the launch fails with `=1`), a violation in the re-read — also for the browser process itself
  (one whose parent cannot be read either counts, since it may be Chrome's).
  **Processes started later** (a renderer per new page, utility processes) are read again every 30 s while the state
  is `on` (`readSandboxViolations()`, `watchChromeSandbox()` in `lib/chrome.mjs`, no probe page): a `--no-sandbox` on
  any Chrome process (or another forbidden switch), a renderer without its own filter in two reads in a row (a renderer
  just forked takes a moment until its filter is on), a process that cannot be read although it did not exit, or a
  `/proc` no longer readable turns the state to `mismatch` (health and metric at once, `/healthz` not ready),
  logs `chrome runs a process without its sandbox` with the reasons and, with `RENDER_CHROME_SANDBOX=1`, kills the
  offending processes (SIGKILL), closes every session (`SESSION_GONE`, cause `sandboxLost`) and ends the process (exit
  1; the orchestrator restarts it). An idle pod has no renderer at all (no page open) and keeps the state `on`: the
  start judged the renderer of its probe page, and each later renderer is read from the next 30 s read on; one without
  its sandbox is acted on in the second read in a row, so up to 60 s after it started. Utility and GPU processes are
  judged by the forbidden switches only: their seccomp policy depends on the sandbox type Chrome gives each service
  (`--service-sandbox-type`, `none` for some), and they run no page content. Not judged by their seccomp state: the zygotes (they run no page) and the GPU process, which Chrome starts from the unsandboxed zygote and which ran with `Seccomp: 0` in
  the measurements (software rendering under Xvfb; Chrome goes on when the GPU sandbox cannot start).
  With `RENDER_CHROME_SANDBOX=1` any state other than `on` ends the start like a launch failure (exit 1, `Chrome
  started without its sandbox although RENDER_CHROME_SANDBOX=1 (state read from its processes: …)`, Chrome closed
  first). The read state is logged (`chrome ready` `sandbox` = the state, `sandboxRequired` = the setting, a warning
  with the reasons while it is not `on`), named in `/healthz` (`chromeSandbox` true only for `on`,
  `chromeSandboxState`, `chromeSandboxRequired`; authenticated callers) and in `/metrics` (`renderer_chrome_sandbox` 1
  only for `on`). Before Chrome runs the state is `null` and the metric 0. A Chrome crash ends the process; the new
  process reads the state of its own Chrome again. Camoufox keeps Firefox's own content sandbox; the setting does not
  change it.
- **Egress proxy** (`RENDER_EGRESS_PROXY_URL`, opt-in in 1.1.0; `egress-proxy/` of the package, image
  `ghcr.io/ddd-framework/ddd-agent-browser-egress-proxy`): every browser context (a session, a render) gets its own
  proxy credential (`v1.<caller class>.<context id>.<expires>` with an HMAC-SHA256 password from a key derived from
  the file of `RENDER_EGRESS_PROXY_KEY_FILE`), Chrome is started with the proxy and `<-loopback>` (so `localhost`, `127.0.0.1`, `[::1]`
  go to the proxy too, which refuses them), and the renderer's own transfers (`/browser/fetch`, assets, logo files)
  leave through the proxy with a credential per caller class (Node's `http.Agent` `proxyEnv`: Node **24.5.0** or later,
  an older one ignores it silently, so the start refuses it; every answer's connection must end at the proxy's address
  and port, else the fetch fails `FETCH_FAILED` with cause `EGRESS_BYPASS` and nothing is read; a renewed credential
  replaces the agents, a running transfer keeps its connection). The proxy resolves every host as an absolute name (no
  search domains), checks every address (no loopback,
  private, link-local or cluster address, `EGRESS_PROXY_BLOCKED_CIDRS`), pins the connect, takes only CONNECT to 443 and
  plain http to 80 (a plain `ws://` is refused; `wss://` works) and answers every refusal alike (403 `egress refused`).
  A closed context's credential is revoked at once (`POST /revocations` on the proxy's control port, every replica the
  headless Service names, not-ready ones included); a revocation that missed a replica is sent again every 30 s until
  one round reaches all or it expired. A replica that starts after the revocation never learns it: there the credential
  stays valid until its expiry (session maximum age + 300 s; it lives only in the closed context's network stack).
  A site's own login challenge is never answered with the proxy credential (the renderer cancels server challenges).
  The start fails unless the self-test passes: a forged credential refused, the context's own accepted, loopback
  refused — in Chrome and in the renderer's own Node fetches (the self-test host reached over the proxy's address,
  `http://127.0.0.1:<port>/` answered by the proxy's 403) — and a credential as long as the longest context's
  (`RENDER_SESSION_MAX_SECONDS` + 300 s, at least 1 h) accepted: a proxy whose `EGRESS_PROXY_MAX_CREDENTIAL_SECONDS`
  is shorter stops the start with that cause (else every session would get 407) (`/healthz` `egressProxy`). With the proxy the guard accepts an answer only from the proxy's address; the
  NetworkPolicy `deploy/k8s/sessions/network-policy-egress-proxy.yaml` lets the pod out only to the proxy, DNS and the
  peers. Camoufox cannot use the per-context proxy: `RENDER_CAMOUFOX=1` together with the proxy stops the start.
- **Chrome's environment** holds only `PATH`, `HOME`, `DISPLAY`, `XAUTHORITY`, `LANG`, `TZ` (`CHROME_ENVIRONMENT_VARIABLES`
  in `lib/chrome.mjs`): no token reaches a Chrome process. Xvfb starts with `env -i` and only `PATH`, `HOME`, `LANG`,
  `TZ` (`docker-entrypoint.sh`). Tokens come from files (`RENDER_TOKENS_<CLASS>_FILE`, `RENDER_PEER_TOKEN_FILE`,
  `RENDER_METRICS_TOKEN_FILE`, `RENDER_EGRESS_PROXY_KEY_FILE`, `RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE`; a variable and
  its file both set stop the start). A token set as a variable still works without the proxy, with a start warning
  naming it: Linux keeps the environment a process started with in `/proc/<pid>/environ` for its whole life, readable
  by every process of the same uid, and deleting it from `process.env` (the renderer does so once read, so no child
  inherits it) does not clear that. With the egress proxy every secret must come as a file (a variable stops the
  start). **Residual risk:** the mounted files (mode 0440) are readable by every process of the renderer's uid,
  Chrome's included: with the sandbox off a renderer exploit can read the proxy's base key and sign a credential for
  any context — the per-context separation holds against pages, not against an exploit. Run the sandbox (gVisor,
  `RENDER_CHROME_SANDBOX=1`) where that matters.
- **X display:** Xvfb takes connections only with the pod's random MIT-MAGIC-COOKIE (`XAUTHORITY` in `/tmp`, mode
  0600, written by `docker-entrypoint.sh` with `xauth`); no `-ac`. A process without the cookie is refused.
- **Tabs and contexts are reserved before they open:** a popup storm or simultaneous `tabs open` never holds more than
  `RENDER_SESSION_MAX_TABS` tabs at any moment; a refused popup is closed. Session and render slots are taken
  synchronously before the context is created.
- **Action timeouts stop the work:** an action over its deadline answers `TIMEOUT` with `tabClosed` (its tab is closed
  without `beforeunload`, which stops the page's scripts) and `tabOpened` (a blank tab when none is left); a second
  timeout within 60 s closes the session (`sessionClosed`, cause `actionTimeout`).
- **Renderer caps:** every renderer runs with a V8 heap cap and a WebAssembly memory cap (`RENDER_RENDERER_HEAP_BYTES`,
  default 2 GiB; `RENDER_RENDERER_WASM_BYTES`, default 1 GiB; one `--js-flags`). A page above them crashes its own
  renderer, never the pod. They do not bound native memory (canvas, buffers) nor the sum over a page's workers.
- **OOM order:** every renderer gets `oom_score_adj` 1000 (checked every 5 s; Chrome sets 300 itself), so the kernel
  ends page processes before Chrome, Xvfb or node. No capability and no host step: raising the value is allowed for a
  process of the same user. `/healthz` `rendererOomScore` (`{policy, state, renderers, errors}`): `applied` after a
  round in which every live renderer got it; `failing` only when the same live renderer failed in two rounds in a row
  (logged once at `warn`: `renderer OOM score not applied: …`; the way back at `info`: `renderer OOM score applied
  again`); `unknown` without `/proc`. A single failed round keeps the previous state, `errors` names what it saw. A
  renderer that exits during a round is no error: ENOENT / ESRCH, and EACCES / EPERM when its `status` is then missing,
  its `State:` is `Z` or `X`, or it is no longer a renderer of the tree (an exiting renderer's `/proc` files show as
  owned by root, so a non-root writer gets EACCES — under runc typically once at start, the start check's probe page
  closing). Under gVisor a pod-wide OOM may still end the whole pod (B0 spike).
- **Downloads directory:** private to the renderer (0700, owned by its uid, checked at start). Playwright keeps one
  browser-wide downloads path, so contexts share it; files are named by Chrome's GUID and bound to their download.
- **Click downloads** are bound to their own download: the file Chrome writes under the download's GUID and that GUID's
  progress events, never a guess by time or address ("Click downloads").
- **`/metrics`** needs `Authorization: Bearer <RENDER_METRICS_TOKEN>`; without the token set only a request from
  inside the pod (loopback: a remote address in `127.0.0.0/8` or `::1`) reads it. Behind a service-mesh sidecar that
  delivers inbound traffic over loopback every caller looks local: set the token there. **`/healthz`** names no caller class to a caller without a valid
  `X-Render-Token` (`sessions`, `caps`, `chromeSandbox`, `chromeSandboxState`, `chromeSandboxRequired`, `egressProxy`
  (`{configured, selfTest}`), `rendererCaps` and `rendererOomScore` only with one).
- **Resources:** the example Deployment sets CPU and memory limits and a `sizeLimit` on `/tmp` (`deploy/k8s/sessions/`),
  so one pod cannot take a node's memory or disk.

## Roles

One image, two deployments, chosen by `RENDER_ROLE`:

| Role | Serves | Why its own deployment |
|---|---|---|
| `stateless` (default) | `POST /webPageRenderer/screenshot` | short jobs, a fresh context each |
| `session` | `POST /browser/session/<action>` | long-lived contexts; a Chrome crash ends the process, and must not end the stateless renders. One pod, or several pods behind one service ("Several session pods") |
| `all` | both | local runs and the integration tests |

A route of the other role answers `404`. The roles `session` and `all` also open the internal peer port
(`RENDER_PEER_PORT`, 8081; "Several session pods"); `stateless` has none and ignores `RENDER_PEER_*`.

## Common contract

| | |
|---|---|
| Port | `PORT` (8080) |
| `GET /healthz` | `200 {"status":"ok","contractVersion":"0.1.0","chromeVersion":"…","role":"session","features":["pageCapture","pageSnapshot","assetList","clickDownloads","logoCandidates","requestCaps","fileFetch"],"limits":{"assetMaxFileBytes":25000000,"captureStoreBytes":96000000,"maxTypedChars":200,"downloadMaxBytes":52428800,"downloadSessionBytes":150000000,"fetchMaxBytes":52428800},"chromeSandbox":false,"chromeSandboxState":"off","chromeSandboxRequired":false,"sessions":{"prod":1},"pod":{"incarnation":"0f1e2d3c4b5a6978"},"caps":{"prod":4},"draining":false,"peerService":null}` once Chrome runs, `503 {"status":"starting",…}` before; no auth. `sessions`, `caps` (they name caller classes), `chromeSandbox`, `chromeSandboxState` (`on` / `off` / `mismatch` / `unknown` as read from Chrome's processes, `null` before Chrome runs: "Security fences") and `chromeSandboxRequired` (the setting) only for a caller with a valid `X-Render-Token`; without one they are left out (with no `RENDER_TOKENS_*` at all every caller counts as `dev` and sees them). `pod`, `caps`, `draining`, `peerService` only in the session roles; with peers also `"peers":{"seen":2,"reachable":2,"checkedAt":"…","drainingPeers":[],"unreachablePeers":[]}` ("Several session pods" › Peer table) and 200 only once the first peer round has ended (whatever it found). It never asks DNS or a peer itself, a lost peer never changes it, and it stays 200 while draining |
| Contract version | the `version` of `package.json`, which the release workflow sets to the release tag. Within one major the contract only grows |
| Features | `features` in `/healthz`: `pageCapture` (the `capture` analysis and the `files` action, role `session` or `all`), `pageSnapshot` (the `pageSnapshot` action), `assetList` (`assets`, `saveAssets`, asset ids in text snapshots), `clickDownloads` (`acceptClickDownloads` of `open`, `downloads[]` of `act` and `navigate`), `logoCandidates` (the `logo` action and the rebuilt logo ranking), `requestCaps` (the per-request caps `maxFileBytes`, `maxBytes`, `maxDownloadBytes` and the session's `limits`), `fileFetch` (`POST /browser/fetch`, every role), `windowValue` (`readWindowValue` and `viewport` of the screenshot route, roles `stateless` and `all`), `ownPageHosts` (`ownPageToken` of the screenshot route; only while `RENDER_OWN_PAGE_HOSTS` and `RENDER_OWN_PAGE_TOKEN_KEY` are set; the hosts are never named). A caller offers a tool only when the renderer names its feature. A session feature this pod cannot serve is left out and named with its reason in `unavailableFeatures` (`{"clickDownloads": "no downloads directory: …"}`) |
| Limits | `limits` in `/healthz` (session roles too): the caps of the deployment (`assetMaxFileBytes`, `captureStoreBytes`, `maxTypedChars`, `downloadMaxBytes`, `downloadSessionBytes`, `uploadMaxBytes`, `uploadSessionBytes`, `uploadMaxFilesPerClick`, `maxTabs`, `maxNavigations`, `maxTransferBytes`, `snapshotMaxChars`, `screenshotMaxBytes`, `screenshotFormats`, `filesPacketBytes`, `screenshotMaxHeight`, `windowValueTimeoutMs`, `windowValueMaxBytes`; "Environment"). A request may ask for less (never more). Features `fileUploads` and `configurableLimits` name this release |
| Auth | header `X-Render-Token`. Every `RENDER_TOKENS_<CLASS>` variable defines a caller class (comma-separated tokens): `RENDER_TOKENS_PROD`, `RENDER_TOKENS_DEV`, or named callers such as `RENDER_TOKENS_ACME_PROD` (class `acme-prod`). Unknown or missing token: `401`. Without any token variable auth is off and every caller is `dev` (local runs only) |
| Limits per class | `RENDER_MAX_PAGES_<CLASS>` parallel screenshots, `RENDER_MAX_SESSIONS_<CLASS>` open sessions, `RENDER_MAX_FETCHES_<CLASS>` parallel transfers of `/browser/fetch`. Defaults 2 / 3 / 4 for a class whose name ends in `prod`, 1 / 1 / 2 otherwise. Full: `429` with `Retry-After` |
| Page outcomes | HTTP 200 `{"status":200,"data":{"reason":"OK"|…}}` |
| Renderer faults | `{"status":<code>,"error":"…"}` with that HTTP status: 400 (invalid field, named), 401, 404, 413 (body over 64 KB), 429, 500, 503 (Chrome not ready), 504 |
| Logs | JSON lines on stdout (`time`, `level`, `message`, fields). Never images, typed text or page content |

## Screenshot (role `stateless`)

`POST /webPageRenderer/screenshot` (also under `/api/batch/webPageRenderer/screenshot`):

```json
{ "url": "https://example.com/", "device": "desktop", "viewportWidth": 1024, "viewportHeight": 1400,
  "fullPage": true, "maxPageHeight": 20000, "format": "png", "quality": 80, "density": 1,
  "waitUntil": "networkidle0", "minWaitSeconds": 2, "domTimeoutSeconds": 30, "javascriptEnabled": true,
  "redirectEnabled": true, "maxRedirectHops": 5, "omitBackground": false, "cookieBanners": "reject",
  "waitForSelector": null, "readWindowValue": "pageMetrics", "readWindowValueTimeoutMs": 10000,
  "readWindowValueMaxBytes": 262144, "ownPageToken": null }
```

```json
{ "status": 200, "data": { "reason": "OK", "content": "<base64>", "format": "png", "finalUrl": "…", "title": "…",
  "statusCode": 200, "width": 1024, "height": 5320, "truncated": false, "engine": "chrome",
  "consent": { "cmp": "usercentrics-api", "action": "REJECTED" },
  "viewport": { "innerWidth": 1024, "innerHeight": 1400, "clientWidth": 1024, "devicePixelRatio": 1 },
  "windowValue": { "name": "pageMetrics", "reason": "OK", "json": "{\"heights\":[1200,3400]}", "bytes": 23, "waitedMs": 310 } } }
```

`maxPageHeight` (1000 to `RENDER_SCREENSHOT_MAX_HEIGHT`, 20,000 by default, a deployment at most 30,000) caps a full
page; a 10,000 px page at density 1 is one capture. `viewport` (feature `windowValue`) is the viewport as the page saw it
at the capture, read in an isolated world the page cannot change: on the `desktop` device `innerWidth` is exactly
`viewportWidth`, `devicePixelRatio` the `density`. On `mobile` the page's viewport meta decides its layout width. The
stateless route renders without scrollbars (CDP `Emulation.setScrollbarsHidden`): a tall page is laid out at the full
`viewportWidth` (`clientWidth` = `innerWidth`), so a window value and the full-page image see the same width and the
image is `viewportWidth` wide (1.3.1 and older: Chrome in Xvfb drew a 15 px scrollbar, the page was measured at
`viewportWidth` − 15 and the image lost 15 px on the right).

**Window value (`readWindowValue`, feature `windowValue`).** The name of ONE window property (an identifier: letters,
digits, `_` and `$`, not starting with a digit, at most 64 characters; no dots, brackets or code; `__proto__`,
`constructor`, `window`, `document` and the other window objects refused: 400). After the page settled (wait condition,
consent, `minWaitSeconds`, lazy scrolling) the renderer waits until `window[<name>]` is defined — at most
`readWindowValueTimeoutMs` (default and ceiling `RENDER_WINDOW_VALUE_TIMEOUT_MS`, 10 s) —, reads it as JSON in the page's
main world and captures the image right after it: value and image are the same load. The page's text is parsed and
written again by the renderer (a page may replace `JSON.stringify`), its size checked in the page and again here
(`readWindowValueMaxBytes`, default and ceiling `RENDER_WINDOW_VALUE_MAX_BYTES`, 256 KiB). The value is the page's data:
logged only by reason and size. `windowValue.reason` (the page `reason` stays `OK` with the image):

| `windowValue.reason` | Meaning |
|---|---|
| `OK` | `json` holds the value (`null` included), `bytes` its UTF-8 size |
| `WINDOW_VALUE_NOT_SET` | still `undefined` when the wait ended (`waitedMs`) |
| `WINDOW_VALUE_TOO_LARGE` | its JSON text is over the cap (`maxBytes`) |
| `WINDOW_VALUE_NOT_SERIALIZABLE` | no JSON: a function, a symbol, a cycle, a BigInt, or a page whose JSON text does not parse |
| `WINDOW_VALUE_TIMEOUT` | the page did not answer an evaluation within 5 s (a blocked main thread) |

**Own pages on non-public hosts (`ownPageToken`, feature `ownPageHosts`).** A host's backend may render its OWN page on
an internal name (a draft preview) that the address guard would refuse. Both sides must agree:

1. the deployment: `RENDER_OWN_PAGE_HOSTS` names the host (exact host names or IP literals, comma-separated, each with an
   optional port: `preview.example.internal` opens 80 and 443, `preview.example.internal:8080` or `[fd00::5]:8443` that
   port alone; a bare IPv6 literal has no port). IP literals are compared in their canonical form (`[FD00:0::05]` is
   `fd00::5`). A wildcard, a path, a scheme, an invalid port, `localhost` or a loopback / link-local / metadata / NAT64
   literal stops the start. A caller never sends a list;
2. the backend: `ownPageToken` is a purpose JWT of mgamadeus/ddd (`JWTPayload`, purpose `agentbrowser.own-page`, HS256,
   claims `url`, `expiresAt`, `jwtPurpose`) whose `url` is exactly the request's `url` (both normalised as a URL), valid
   at most 900 s ahead. The renderer verifies it with `RENDER_OWN_PAGE_TOKEN_KEY` — the purpose's derived key, never
   the backend's signing key — so it can check tokens of this purpose and nothing else. PHP mints one only in
   `BrowserRendererService::renderOwnPage()`, never for a URL of a conversation, a tool argument or a model.

The grant opens that one host: on the ports of its entry (the token URL's port must be one of them, else
`OWN_PAGE_REFUSED`), at the addresses it resolved to when the render started (pinned; an address Chrome connected to
that is not among them, or a later answer naming another, is `BLOCKED`). Loopback, link-local, unspecified and
multicast addresses, cloud metadata (AWS IPv4 and IPv6 `fd00:ec2::254`, Alibaba `100.100.100.200`, Azure
`168.63.129.16`) and NAT64 (`64:ff9b::/96`, `64:ff9b:1::/48`) are never opened; every other name at the same private
address stays refused. The main document never leaves the host (`REDIRECT_BLOCKED`); other hosts of the page's
resources keep the public rule. Chrome only, never Camoufox. Refusals: `OWN_PAGE_REFUSED` with `refusal` (renderer not
configured, token invalid, expired or of another purpose, another URL, a host not listed, a port its entry does not
name, a host resolving to a loopback address), `UNRESOLVABLE` (the host does not resolve).

Chrome starts with `--unsafely-treat-insecure-origin-as-secure` naming the http origin of every entry
(`http://<host>` for port 80, `http://<host>:<port>` for every other port; `ownPageSecureOriginsOf()`). Without it an
own page over plain http is no secure context, and Chrome's Local Network Access check refuses its own stylesheets,
scripts, fonts and pictures on the private host while the page itself answers 200 (renderer 1.3.0, Chrome 159). Every
other page keeps the check. An https own page is a secure context already. The page's own WebSocket (a dev server's
hot reload) still fails; a capture does not need it.

**Where own pages run: a `RENDER_ROLE=stateless` renderer behind the egress proxy, nothing else.** With
`RENDER_OWN_PAGE_HOSTS` set, the start stops when `RENDER_ROLE` is `all` (or `session`) or `RENDER_EGRESS_PROXY_URL` is
unset. The reason: the pod's **NetworkPolicy must allow egress to the host's address and port**, and that rule is the
pod's, not the render's. WebSockets pass no interceptor (CDP Fetch does not pause them, `Network.setBlockedURLs` does not
stop them), and a host that rebinds to the own host's address is checked only after its request has left (above). Behind
the egress proxy every context goes through the proxy, which refuses private addresses; an own-page context bypasses it
for the granted host **on its ports alone** (Chrome's bypass rule `host:port`), so an HTTP request or a WebSocket to
another host, or to another port of the granted host, goes to the proxy and is refused. What remains is the granted
host and port itself: a WebSocket to it at a rebound address is judged by the NetworkPolicy alone (that host is the
backend's own name). A deployment of its own that serves only the backend's own pages keeps conversations' pages off
that pod altogether.

The derived key, from the backend's `APP_SECURITY_JWT_SIGNING_KEY` (mount it as `RENDER_OWN_PAGE_TOKEN_KEY_FILE`). Run it
where the backend's key already is in the environment (the backend's container); the key never appears on a command
line (`openssl dgst -hmac <key>` would put it into the process list and the shell history):

```bash
umask 077
php -r 'echo hash_hmac("sha256", "ddd-jwt-purpose:agentbrowser.own-page", (string)getenv("APP_SECURITY_JWT_SIGNING_KEY")), "\n";' > own-page-token-key
# or: node -e 'process.stdout.write(require("node:crypto").createHmac("sha256", process.env.APP_SECURITY_JWT_SIGNING_KEY).update("ddd-jwt-purpose:agentbrowser.own-page").digest("hex") + "\n")' > own-page-token-key
```

Rotating the backend's signing key changes the derived key: update the Secret with it.

| `reason` | Meaning |
|---|---|
| `OK` | rendered |
| `BLOCKED` | a private address, also after a redirect |
| `UNRESOLVABLE`, `REDIRECT_BLOCKED`, `TOO_MANY_REDIRECTS`, `TIMEOUT`, `FETCH_FAILED`, `SELECTOR_NOT_FOUND`, `NO_CONTENT` | — |
| `UNSUPPORTED_TYPE` | not HTML, or a download |
| `TOO_LARGE` | image over 15 MB or over 20 MB of transfer |
| `BOT_CHALLENGE` | `challengeVendor`: cloudflare, datadome, akamai, perimeterx, imperva, kasada or site |
| `OWN_PAGE_REFUSED` | an `ownPageToken` request the renderer does not open (`refusal` says why) |

Pace: one render per host at a time, at least `RENDER_HOST_GAP_MS` (5000) between two renders of a host; 60 s per
request (90 s with the Camoufox fallback, `RENDER_CAMOUFOX=1`); `RENDER_QUEUE_MAX` (10) waiting per class. `url` must be
`http` or `https` (else 400).

## Sessions (role `session`)

A session is one fresh browser context for one conversation. The renderer creates the `sessionKey`
`<incarnation>.<secret>` (`^[0-9a-f]{16}\.[0-9a-f]{32}$`): the incarnation is drawn at every process start and names
the pod that holds the session, the secret (128 bit random) makes the key unguessable. The session is filed under the
caller class that opened it: a key works only with a token of the same class, so one caller can never address another
caller's session. The renderer never learns who the user is, and never logs a key (at most its incarnation).

**Limits** (each from the environment, see "Environment" › "Limits"): `RENDER_SESSION_MAX_TABS` tabs (6); idle close
after `RENDER_SESSION_IDLE_SECONDS` (300; `max(idle, 900)` while a submission waits for a release); at most
`RENDER_SESSION_MAX_SECONDS` (1800); `RENDER_SESSION_MAX_NAVIGATIONS` navigations (200);
`RENDER_SESSION_MAX_TRANSFER_BYTES` transfer (500 MB); one action at a time per session (up to
`RENDER_SESSION_MAX_QUEUED_ACTIONS`, 3, queued, then `BUSY`); `RENDER_SESSION_NAVIGATION_GAP_MS` (1 s) between two
navigations of a session. Each action has a deadline (`RENDER_DEADLINE_<ACTION>_MS`: navigate 45 s, analyse 60 s,
capture 180 s, files 60 s, pageSnapshot 180 s, upload 30 s, others 40–60 s): `TIMEOUT`.

Every route is `POST /browser/session/<action>` with a JSON body. `sessionKey` is required except for `open` and for
a `navigate` that opens a session. `tab` (`t1`, `t2`, …) defaults to the active tab. Every answer carries `sessionKey`
and `reason`. A closed, expired or foreign key answers `reason: SESSION_GONE` with `cause` (idle, maxAge, closed,
transferLimit, shutdown, unknown, podGone): navigate again. `podGone`: the pod that held the session is gone. A key of
up to 64 characters that does not fit the form is `SESSION_GONE` (`unknown`); no string or a longer one is `400`.
With several pods the session routes have two more faults: `502` (the holding pod closed the connection before
answering, or refused the peer token) and `504` (it did not answer within 240 s).

| Action | Body | Answer `data` |
|---|---|---|
| `open` | `device` (desktop\|mobile), `viewportWidth` (1280, ≤ `RENDER_SESSION_VIEWPORT_MAX_WIDTH`), `viewportHeight` (800, ≤ `RENDER_SESSION_VIEWPORT_MAX_HEIGHT`), `cookieBanners` (reject\|hide\|off), `acceptClickDownloads` (false), `maxDownloadBytes` (≤ `RENDER_DOWNLOAD_MAX_BYTES`), `allowFileUploads` (false) | `limits` (also `maxTypedChars`, `captureStoreBytes`, `assetMaxFileBytes`, `acceptClickDownloads`, `maxDownloadBytes`, `downloadSessionBytes`, `allowFileUploads`, `uploadMaxBytes`, `uploadSessionBytes`, `uploadMaxFilesPerClick`, `snapshotMaxChars`), `tabs` |
| `navigate` | `url`, `tab`, `newTab`; without `sessionKey` also the `open` fields | `tab`, `finalUrl`, `statusCode`, `title`, `redirects[]`, `consent {cmp, action}`, `snapshot {mode: outline, text, nextCursor}`; a new session also `limits` |
| `snapshot` | `mode` (outline\|interactive\|text), `ref` (subtree), `find` (text filter, ≤ 100), `cursor`, `maxChars` (500–`RENDER_SNAPSHOT_MAX_CHARS` 60,000, default `RENDER_SNAPSHOT_DEFAULT_CHARS` 6,000) | `mode`, `text`, `nextCursor` (null at the end), `shown`, `total`, `items` (interactive) |
| `act` | `action` (click\|type\|select\|press\|scroll), `ref`, `text` (type, ≤ `RENDER_MAX_TYPED_CHARS`, 200), `submit` (type: Enter after), `values` (select: values or labels the page offers), `key` (press), `direction` (scroll: up\|down\|top\|bottom), `releaseToken`, `uploadIds` (click: the files for a file chooser, File uploads), `expectDownload` (click: wait for the download to start, Click downloads › A click that should download) | `url`, `title`, `navigated`, `changed` (new lines of the snapshot, ≤ 1,500 characters; for scroll the elements now in view), `newTabs[]`, `dialogs[]`, `released[]`, `releaseUsed`, `downloads[]` (Click downloads), `fileChoosers[]` (File uploads), `overlay` (click: `{kind: iframe\|layer, tag, id}` when the click made a layer appear that covers ≥ 85 % of the viewport at its centre: an iframe, a fixed element, an open dialog or an `aria-modal` element, e.g. an ad interstitial; left out otherwise), `frameUrls[]` (the http(s) addresses of the frames the action loaded, at most 5; left out without one), `downloadWait` (click with `expectDownload`), and `submissions[]` with `CONSENT_REQUIRED` |
| `upload` | `name`, `mimeType` (first part), `uploadId`, `offset` (later parts), `content` (base64, ≤ 45,000 bytes per call), `final` (true) | `uploadId` (`u1`), `name`, `size`, `complete`; `UPLOADS_OFF`, `TOO_LARGE`, `UPLOAD_OFFSET`, `UPLOAD_UNKNOWN` |
| `screenshot` | `target` (viewport\|element\|fullPage), `ref`, `fromY`, `height` (≤ 20,000), `format` (png\|jpeg), `quality` | `content` (base64), `format`, `width`, `height`, `fromY`, `truncated`, `pageHeight` |
| `tabs` | `action` (list\|open\|select\|close), `tab`, `url` (open) | `tabs[{tab, url, title, active}]` |
| `analyse` | `name` (design\|inspect\|assets\|capture), `ref`, `properties` (inspect), `kinds` (assets), `parts` and `images` (capture), `maxFileBytes` (assets, capture: one file at most, ≤ `RENDER_ASSET_MAX_FILE_BYTES`) | see below |
| `pageSnapshot` | `maxBytes` (≤ `RENDER_CAPTURE_STORE_BYTES`) | see "Page snapshot" |
| `assets` | `kinds` (image\|background\|svg\|icon\|stylesheet\|font\|media\|document\|data), `cursor`, `limit` (50, ≤ 200) | see "Assets" |
| `saveAssets` | `ids[]` (`a<n>`, ≤ 20) or `ref`, `form` (source\|svg\|png), `maxFileBytes` | see "Assets" |
| `logo` | `ref` (narrows the search), `candidate` (1–5: save that one), `maxFileBytes` | see "Logo" |
| `files` | `captureId`, `fileIds[]` (≤ 5,000) | `files[{fileId, size, content (base64)}]` of at most 8 MB (one larger file goes alone), `remaining[]` for the next call, `missing[]` (not held); `CAPTURE_GONE` after a newer capture of the same kind, the delivery of a download, or the close |
| `log` | `since` (event number) | `events[{seq, time, type, …}]`, `nextSeq`, `navigations`, `transferBytes` |
| `close` | — | `reason: CLOSED` |

**Reasons:** `OK`, `SESSION_GONE`, `STALE_REF` (the ref is not in the tab's latest snapshot, or the page changed since:
take a snapshot), `BLOCKED`, `UNRESOLVABLE`, `TOO_MANY_REDIRECTS`, `TIMEOUT`, `FETCH_FAILED`, `BOT_CHALLENGE`
(`challengeVendor`), `CONSENT_REQUIRED`, `FIELD_REFUSED`, `NOT_A_FIELD`, `INVALID_OPTION`, `RELEASE_INVALID`,
`ACTION_FAILED`, `ACTION_TIMEOUT`, `TAB_LIMIT`, `NO_SUCH_TAB`, `LIMIT_REACHED`, `OUT_OF_RANGE`, `NO_PAGE`,
`UNSUPPORTED_FRAME`, `BUSY`.

### Snapshots

The tree is Playwright's AI snapshot (`ariaSnapshotJSON({mode: 'ai'})`: roles, names, refs such as `e12` or `f3e12`,
iframes included). It is never handed out whole:

- `outline`: page title and URL, totals (links, buttons, fields, headings, hidden text left out), landmarks with their
  counts, headings H1–H3 with refs.
- `interactive`: links, buttons and fields with refs, state, values, options and link targets; the ones in the
  viewport first.
- `text`: the region (`ref`, else `main`, else the page) as markdown.

Hidden text never appears; the outline counts it.

### Submissions and release

Text the model typed leaves the browser only with the operator's yes:

- every non-GET navigation in any frame (a form post) is **aborted**;
- every other request whose URL or body carries typed text is aborted, except a GET to the page's own site (a search
  box and its suggestions). A script request (fetch, XHR, beacon) that carries typed text to **another site** is
  dropped (`kind: dropped`, no release token);
- the action answers `CONSENT_REQUIRED` with `submissions[{kind, method, target (origin + path), url, resourceType,
  frame, fields[{name, value, typed}], typed[], releaseToken, expiresAt}]`;
- after the operator's yes the caller repeats the same action with `releaseToken`. Exactly one request with the same
  method, origin, path, field names and typed values passes, once. The token is valid for 15 minutes and only within
  its session;
- matching typed text is best effort (a page can encode it), so the caller's check of where a typed text came from is
  the control. Typed texts under 3 characters are not matched.

**Fields refused for typing:** password fields, `autocomplete` cc-*/current-password/new-password/one-time-code,
fields named or labelled like a password, PIN, TAN, card number, CVC or IBAN, and any field inside a payment
provider's frame: `FIELD_REFUSED`. File choosers, dialogs (dismissed) and permissions are refused and logged; downloads
are refused unless the session was opened with `acceptClickDownloads` ("Click downloads"), and a refusal is named in
the answer.

### Analyses (fixed scripts, no code from the caller)

`analyse` runs on the tab's current page. All three only read; `:hover` is forced over CDP and undone at once.

- **`design`** (optional `ref`: a subtree) → `tokens` (the JSON a host stores as `design-tokens.json`) and `summary`
  (markdown, ≤ 5,000 characters):
  - `palette`: hex by role, `primary`, `accent`, `text`, `textMuted`, `surface`, `background`, `border`, `link`
    (area-weighted from a grid of points over the first two viewports; buttons, links, borders and text weigh in
    for brand colours); `paletteDetails` (area shares, further colours); `chart` (series colours);
  - `contrast[]`: WCAG ratio and grade for text, primary button and the most used text pairs;
  - `typography.h1|h2|h3|body|button`: `family`, `stack`, `category`, `fallback` (a free font), the font Chrome really
    rendered, size, weight, line height, letter spacing, transform, colour, `fontFiles` (from `@font-face`);
  - `fonts[]`, `scales.radius|shadow|spacing` (value and count, most frequent first);
  - `components.primaryButton|secondaryButton` (with `hover`), `card`, `navigation`;
  - `logo {file: "logo.png", svgFile: "logo.svg"|null, onDarkFile: "logo-on-dark.svg"|null, logoBackground,
    backgroundRadius, lightDrawing, type, url, width, height, alt, linksToStartPage, declaredAs}`: the file names are those
    `assets` (kind `logo`) delivers. `logoBackground` is the surface the logo sits on in the page (a wrapper's
    background, e.g. a pill); `onDarkFile` exists when the drawing itself is light; `declaredAs` (`schema.org`,
    `og:logo` or null) when the picture is the one the site declares as its logo, `source` (the place of the logo
    ranking); `logo` is null unless the best candidate is an element and clearly ahead; `logoCandidates[{candidate,
    source, type, url, width, height, score, confidence}]`, `logoDecision` (clear, unsure, none); `icons`, `ogImage`,
    `jsonLdLogo`, `ogLogo`;
  - `customProperties`: `:root` custom properties resolved, with how often stylesheets read them (top 40);
  - `source {url, title, fetchedAt, viewport}`.
- **`inspect`** (`ref`, optional `properties`) → `element`, `styles` (computed, defaults left out), `box`, `rules[]`
  (`property`, `value`, `selector`, `stylesheet`, `line`, `declared`, `variable`, `variableValue`, `inheritedFrom`,
  `important`) from `CSS.getMatchedStylesForNode`, and `summary`. Main frame only (`UNSUPPORTED_FRAME`).
- **`assets`** (`kinds`: stylesheets, logo, screenshots, fonts; default the first three) → `files[{kind, name,
  mimeType, sourceUrl, size, content (base64), …}]`, `skipped[]`, and for fonts a licence `note`. Bytes come from what
  the page already loaded (the tab's network buffer, stylesheet texts over CSS), otherwise from a guarded fetch (every
  hop checked, the connect pinned to the checked public address, `RENDER_ASSET_MAX_FILE_BYTES` (25 MB) or the request's
  `maxFileBytes` per file, 60 MB per call). The logo is exported as it is seen: `logo.svg` is
  self-contained (computed fill, stroke, opacity and fonts written per element, so `currentColor`, `var()` and classes
  are resolved; hidden elements dropped; the surface of a wrapper as `<rect rx>` behind the drawing; scripts, handlers
  and external references removed); `logo-on-dark.svg` is the light drawing without its surface; `logo.png` is drawn on
  a transparent canvas at 2× (RGBA, rounded corners transparent, no page pixels around it). The logo is the best
  candidate of the logo ranking ("Logo" below) when it is clearly ahead; otherwise `skipped` `UNSURE` with the
  candidates. Beside `logo.png` only the same logo: `logo.svg` when an `<img>` logo is
  served as SVG, `logo-original.<ext>`: the very file `logo.png` was rendered from (the logo element's served
  picture, which `logo.png` draws at twice its size on the page), kept in its served format and size only when it is
  larger: `logo.png` was drawn from it (not the element screenshot fallback), a PNG, GIF, JPEG or WebP by its bytes, a
  still picture (never an animated GIF, PNG or WebP), at most 2 MB (2,000,000 bytes), more than twice as wide as the
  logo on the page, same aspect ratio within 4 %. A declared picture or icon as the best candidate (from the page's network buffer, else
  through the guarded fetch) becomes `logo.<ext>` with `declared`, if it is an SVG or a still picture of at most 2 MB
  (else the next candidate is decided); no candidate: `skipped` `NOT_FOUND`. Other names: `stylesheet-NN-<name>.css`, `screenshot-viewport.png`, `screenshot-page.jpg` (up to 8,000 px),
  `font-<name>`. The caller determines types from the bytes; the renderer's `mimeType` is a hint.
- **`capture`** (`parts`: text, html, images, screenshots, logo, stylesheets, fonts, media, all; default the first
  four; `images`: content (default) or all) → the page as files for a download, answered **without bytes**: scrolls
  once for lazy pictures, then `captureId`, `page {url, statusCode, title, language, canonical, description,
  headings[{level, text}], openGraph, jsonLdTypes[], links[{url, text, internal, rel}], wordCount}`, `files[{fileId,
  role, name, mimeType (hint), sourceUrl, size, sha256, width, height, renderedWidth, renderedHeight, alt, usedAs[],
  held}]`, `skipped[{role, name, reason}]`, `heldBytes`.
  - Roles: `image` (img: the largest `srcset` candidate; in a `picture` the img's own source), `background` (computed
    CSS backgrounds), `poster`, `socialPreview` (og/twitter image), `icon`, `logo` (the `assets` logo export),
    `stylesheet` (linked and inline), `font`, `media` (video, audio), `script` and `other` (only with `all`),
    `screenshot` (`screenshot-viewport.png`, `screenshot-page-NN.jpg` in parts of 2,000 px), `html` (`page.html` the
    serialised DOM for text and html, `source.html` the document as served, html only).
  - `content` pictures have a rendered shorter edge of at least 64 px; `all` takes every picture, also the other
    candidates of a `picture`. A URL found in several places is one file with every use in `usedAs`.
  - `held`: the session holds the bytes (from the tab's network buffer, data: URLs, or made here) in a store of
    `RENDER_CAPTURE_STORE_BYTES` per session; the caller takes them with `files`. A file that is not held is fetched
    by its `sourceUrl` with `POST /browser/fetch`. A made file that does not fit is `skipped` (`CAPTURE_STORE_FULL`).
    One capture per session: the next one replaces it, the close drops it.

### Capture store

Every action that makes files for the caller answers **without bytes**: `captureId` plus `files[{fileId, …, held}]`;
the caller takes the bytes with `files`. One store of `RENDER_CAPTURE_STORE_BYTES` (96,000,000) per session holds every
capture together. Kinds: `page` (`analyse capture`, `pageSnapshot`: a new one replaces the last), `save` (`saveAssets`,
`logo`: a new one replaces the last), `download` (one per click download, released once `files` delivered it).

### Page snapshot (`pageSnapshot`)

The whole rendered page as the files of one folder (`lib/analysis/page-snapshot.mjs`, pure parts in
`lib/analysis/snapshot-select.mjs`). Scrolls once for lazy pictures, then:

| Path | Content |
|---|---|
| `index.html` | the rendered DOM; references to stored files rewritten to local relative paths (`src`, `srcset`, `href`, `poster`, `style`, `<style>`), all others absolute; inert: a `Content-Security-Policy` meta without scripts, every `<script>` `type="text/plain"` (the original in `data-snapshot-type`), every `on…` attribute renamed `data-snapshot-on…`, `javascript:` links `#`, no `<base>`, no refresh |
| `screenshot.png` | the full page (above 16,000 px: `screenshot-01.png`, … ; at most `RENDER_CAPTURE_MAX_SCREENSHOT_HEIGHT`) |
| `css/`, `img/`, `fonts/`, `js/`, `data/`, `media/`, `html/`, `other/` | every body of the tab's network buffer under its file name (`-2`, `-3` for a second file of the same name); stylesheets with their references rewritten (`rewritten: true`); the served document as `source.html` |
| `svg/svg-NNN.svg` | every inline SVG (top level), sanitized |
| `manifest.json` | `{manifestVersion: 1, page {url, title, statusCode}, viewport, capturedAt, capBytes, storedBytes, files[{path, url, mime, size, status, role, usedBy[{selector, as, ref, assetId}], sha256}], skipped[{…, skipped: "cap"\|"notBuffered"}], notes[]}` |

The cap is `min(maxBytes, the store's free bytes)`. Within it the files are stored in this order: DOM, screenshot,
stylesheets, pictures (images and SVGs), fonts, scripts and data, everything else (stable page order within a role).
What does not fit is `skipped` with reason `cap`, a body the buffer no longer holds `notBuffered`; both are listed in
the answer and in the manifest, nothing is cut silently. No request leaves the renderer. Answer:

```json
{ "reason": "OK", "tab": "t1", "url": "…", "captureId": "c4", "page": { "url": "…", "title": "…", "statusCode": 200 },
  "files": [{ "fileId": "f1", "path": "index.html", "role": "dom", "mimeType": "text/html", "size": 48211, "sha256": "…",
              "sourceUrl": "…", "status": 200, "held": true }],
  "skipped": [{ "path": "js/app.js", "role": "script", "sourceUrl": "…", "mimeType": "text/javascript", "size": 812345,
                "status": 200, "reason": "cap" }],
  "heldBytes": 9123456, "capBytes": 96000000 }
```

Roles: `dom`, `screenshot`, `stylesheet`, `image`, `svg`, `font`, `script`, `data`, `html`, `media`, `other`,
`manifest`. Deadline 180 s.

### Assets (`assets`, `saveAssets`)

`assets` lists the page's assets one by one (`lib/analysis/asset-list.mjs`), kinds in this order: `image` (img, input
image, video poster), `background` (computed `background-image` of every element and of `::before` / `::after`),
`svg` (inline, top level), `icon`, `stylesheet`, `font`, `media`, `document` (linked PDF and office files, and loaded
ones), `data` (fetch / XHR). One entry per file or inline SVG:

```json
{ "reason": "OK", "assets": [{ "id": "a3", "kind": "image", "region": "main", "url": "https://…/photo-1600.png",
  "mime": "image/png", "size": 48211, "status": 200, "width": 400, "height": 200, "naturalWidth": 1600,
  "naturalHeight": 800, "alt": "Foto", "selector": "html > body > …", "pseudo": null, "ref": "e14", "buffered": true,
  "uses": 1, "largestUrl": "…" }],
  "total": 23, "nextCursor": 20, "counts": { "image": 4, "background": 2, "svg": 1, "icon": 1, "stylesheet": 1, "font": 1, "media": 0, "document": 1, "data": 1 } }
```

`region`: header, nav, footer, aside, main, top (first 200 px), page; null for files without an element. `size`: the
decoded body as the page loaded it (null when unknown), `buffered`: the tab's network buffer holds it (a save as
`source` needs it). Ids (`a<n>`) live per tab and page and are reset by a navigation; a text snapshot names the id of
each picture (`![alt] [asset=a3]`), so a picture seen in the snapshot is saved without a list.

`saveAssets` (`ids[]` or `ref`; `form`):

| Form | Bytes |
|---|---|
| `source` | the served bytes: for a picture the largest `srcset` candidate (also of the `<source>` elements of its `<picture>`) that the page loaded, else the one it shows (`largestNotLoaded`); a background's file; any listed file; an inline SVG's markup. SVG bytes sanitized |
| `svg` | self-contained: an inline SVG with its computed fill, stroke, opacity and fonts written in (as the logo export); a served SVG file sanitized; else `NO_SVG` |
| `png` | the element as painted (transparent where the page shows through); a file without an element: `NOT_AN_ELEMENT` |

A ref on an element without a picture of its own (a link around a logo) stands for its first img or svg. Bytes only
from the network buffer or made here: a file the page did not load is `NOT_BUFFERED` (fetch it by its address through
the guarded fetch instead). Answer:

```json
{ "reason": "OK", "captureId": "c5", "files": [{ "fileId": "f1", "assetId": "a3", "ref": null, "form": "source",
  "name": "a3-photo-1600.png", "mimeType": "image/png", "sourceUrl": "…", "selector": "…", "size": 48211, "sha256": "…",
  "width": 1600, "height": 800, "held": true }],
  "skipped": [{ "assetId": "a9", "ref": null, "form": "source", "reason": "NOT_BUFFERED", "message": "…" }] }
```

Skip reasons: `NOT_FOUND` (unknown id, page changed), `STALE_REF`, `NOT_BUFFERED`, `NO_SOURCE`, `NO_SVG`,
`NOT_AN_ELEMENT`, `NOT_VISIBLE`, `TOO_LARGE` (over `maxFileBytes`), `CAPTURE_STORE_FULL`, `ACTION_FAILED`, `MOVED`
(a picture place whose live file differs from the listed one, and the listed file could not be fetched).

### Pictures with their text (`pictures`, `markPictures`; feature `pictureContext`)

`pictures` (`{kinds?: image|background|svg, minSize?: 0–2000 (default 48), ref?}`) lists every picture of the tab's
page with the text that belongs to it, one entry per place in page order: `a5`, the same file in another place
`a5#2` (an id never stands for two records), copies of a carousel with the same text one entry with `uses`. Before it
reads, the page is scrolled through (lazy pictures; a second slower pass while placeholders remain); a page that grew
on the way is named (`notRead.pageGrew`). The reader (`lib/analysis/picture-context.mjs`, fixed script, no code from
the caller) walks open shadow roots and never reads frames (counted). Per picture:

- **card**: from the picture upwards while the parent holds no second picture and is no landmark (`main`, `header`,
  `footer`, `nav`, `section`, `form`); the text is cut at 600 characters;
- **stack**: pictures on each other inside one card (overlap over 0.6, comparable size, no slider), at most 3; the one
  visible at rest leads, the others are `layerIds`; a fade slider is never merged;
- **context**: caption (`figcaption`), heading, text, price (a struck one as `was`), mail and phone (also from
  `mailto:`/`tel:`), text the card hides (`hidden`, ≤ 80 characters), link (http(s) only), the section heading;
  without text in the card the text before or after (geometry, row order for group rows; `after` stops at headings);
  a short marker (①, 1, A) is looked up in a legend list;
- **via** (`card`, `caption`, `legend`, `before`, `after`, `order`, `hidden`, `alt`, `file`) and **weak** (the pairing
  may be wrong);
- `noPictureCards`: siblings like the pictured cards without a picture (a person without a photo).

Not listed but counted (`notRead`): below `minSize` (the larger of shown and natural size), in a closed or hidden part
(`collapsed`), frames, beyond the list cap (`notListed`), a covering layer (`coveredBy`). Budget
`RENDER_PICTURES_BUDGET_MS` (45,000), deadline `RENDER_DEADLINE_PICTURES_MS` (60,000).

`markPictures` (`{ids: 1–60, picture: sheet|crop|page}`, after a `pictures` list of the same page, else `NOT_LISTED`)
draws one JPEG in a blank page of its own (never in the site's page, every route of it aborted):

- `sheet`: a tile per id from the file the tab loaded (network buffer, else the element as painted), id on each, 640 px
  wide, at most 48 tiles;
- `crop`: each id's card as the page paints it (cut 400 px below the picture, at most 900 px), two columns, at most 12;
- `page`: the page area of the ids (at most 6,000 px), viewport by viewport at half scale, a frame and the id on each;
  each viewport waits up to 1.5 s for its pictures to stand (loaded, fully opaque, boxes still); fixed bars are hidden
  from the second viewport on; scroll and bars are restored after. A covering layer skips it (`skipped: covered`).

Answer `{picture, marked[], notMarked[{id, why}], unknown[]}`. `screenshot` takes `marks` (picture ids or refs): the
viewport or the `fullPage` part at 640 px with the same frames. `saveAssets` takes place ids and checks the live
address of the place against the listed file.

### Logo (`logo`)

The logo ranking (`lib/analysis/logo-candidates-page.mjs` reads the facts in the page, `lib/analysis/logo-select.mjs`
`rankLogoCandidates()` ranks them; the `assets` logo export, the `logo` part of a capture and `design` use the same
ranking):

1. **home link**: an img, inline svg or CSS background (computed from any stylesheet, also `::before` / `::after`) in a
   link to the start page that sits in a `nav`, `[role=navigation]` or the top 200 px — not "the first `<header>`"
   (a hero can be one); next to it an element in the nav or the top 200 px whose own words name a logo or brand;
2. **declared**: the schema.org `Organization.logo` and `og:logo`, each a candidate of its own (an element that shows
   the declared file gains instead); then a **footer** logo;
3. the largest **apple-touch-icon**;
4. the largest **favicon**.

Words match whole words only (`logo`, `brand`: "marketing" does not). Penalties always apply, a logo word never waives
them: a generic icon (the word `icon`, e.g. `icon-ai.gif`) and a GIF lose. Each candidate has a `confidence` (0–1:
its share of the top candidates, lowered for weak places). The decision is `clear` when the best has at least 50
points and leads the next by 15; otherwise `unsure` (or `none`). Only a `clear` best is stored without a choice: the
`assets` export and the `logo` part of a capture then skip `{kind: "logo", reason: "UNSURE", candidates[]}` instead of
storing a guess.

`logo` without `candidate`: the top 5 and a contact sheet `logo-candidates.png` (a tile per candidate with number,
confidence and place); with `candidate` (1–5, the number of the list): that candidate's files (`logo.svg`, `logo.png`,
`logo-on-dark.svg`, `logo-original.<ext>`, or a declared picture as `logo.<ext>`, as `assets` names them). `ref`
narrows the search to that element's subtree (also for `design`). Answer:

```json
{ "reason": "OK", "candidates": [{ "candidate": 1, "key": "html > body > nav:nth-child(1) > a:nth-child(1) > div:nth-child(1)",
  "source": "homeLink", "type": "background", "url": "https://…/logo.svg", "selector": "html > body > …", "pseudo": null,
  "width": 210, "height": 35, "alt": "Logo", "score": 116, "confidence": 1, "declaredAs": null,
  "reasons": ["homeLink", "own logo word", "logo size"] }],
  "decision": "clear", "margin": 71, "chosen": null, "captureId": "c6",
  "files": [{ "fileId": "f1", "name": "logo-candidates.png", "mimeType": "image/png", "size": 9120, "sha256": "…", "held": true, "preview": true }],
  "skipped": [] }
```

`chosen` (with `candidate`) is that candidate as listed; a caller compares its `key` with the one it showed (the page
may have changed). `source`: homeLink, topLogo, declared, footer, appleTouchIcon, favicon; `type`: img, svg,
background, declared, icon.

### Click downloads

Off by default: the context denies downloads, and the answer of the `act` (or `navigate`) that started one names it:
`downloads[{tab, state: "refused", reason: "CLICK_DOWNLOADS_OFF", message, url, suggestedFilename}]`. With
`acceptClickDownloads: true` on `open` (or a `navigate` that opens) a download goes to a temporary file in the
renderer's downloads directory (`RENDER_DOWNLOADS_DIR`, else a fresh private directory below the temp directory).
The cap is the cap per download (`maxDownloadBytes`, ≤ `RENDER_DOWNLOAD_MAX_BYTES`, 50 MiB), or what the session may
still download (`RENDER_DOWNLOAD_SESSION_BYTES`, 150 MB) when that is less (`SESSION_DOWNLOAD_LIMIT`). A size known in
advance is refused before the body:

- every document response of a session with click downloads on is paused at its headers (`Fetch` at the response
  stage); one the browser would download (`Content-Disposition: attachment`, or a type it does not show:
  `application/octet-stream`, an archive, an office file) whose `Content-Length` (or `Content-Range` total) is over
  the cap is failed there and reported as refused, with `via: "headers"` and the announced `size`: not a byte reaches
  the downloads directory. A PDF, a picture or a page the browser shows goes on (a click with `expectDownload` takes
  such a file with the guarded fetch, which refuses an announced size over the cap before its body too);
- a download whose total Chrome announces (`Page.downloadProgress` `totalBytes`) over the cap is cancelled at that
  event.

Only document responses (main frame and frames) are paused at the response stage, never a subresource, a media range
request, a WebSocket or an EventSource; a redirect, a 304, an error status or a response the browser shows goes on
unchanged. A handler that throws never leaves a request paused: a request stage is failed (the address guard fails
closed), a response stage goes on (the size watch below still caps the download); the log has `paused request not
handled` with the stage.

A size known only while the body arrives (chunked, no `Content-Length`) is watched: the file on disk every 20 ms and
at every progress event of Chrome (its bytes received); over the cap it is cancelled. On disk it can outgrow the cap by
what arrives between two looks and the cancel, tens of milliseconds of the link's rate: the integration suite measures
a chunked stream at 50 MB/s against a 5 MiB cap and requires a peak within 2 MiB over it (measured: about 1.2 MB); at
loopback speed (GB/s) the same cancel let 5 to 20 MB more through. The watch is bound to its own download: Chrome
names the file by the download's GUID in the downloads directory, the browser library keeps that path, and the watch
reads exactly that file and that GUID's progress events — never a file or an event of another download, also not of
another session in the pod. It fails closed: without that path, or without a downloads directory, a download is
refused (`SIZE_UNWATCHABLE`) before a byte is kept (there is no fallback that guesses the file by time), and a renderer without
a usable downloads directory leaves `clickDownloads` out of `features` in `/healthz` and names why in
`unavailableFeatures.clickDownloads`. Every hop of a download passes the address guard as every request does: a
navigation (a button, a link with `download`) through the tab's guard, a new window's first request is refused at the
context and loaded again in its guarded tab, so a redirect into a private address never leaves the browser; the final
URL is checked once more. Then the file is read into the capture store (kind `download`) and the temporary file
deleted; never opened, never executed. The click waits up to 30 s for it (deadline of `act`: 45 s):

```json
"downloads": [{ "tab": "t1", "state": "stored", "captureId": "c7", "fileId": "f1", "name": "preisliste.pdf",
  "size": 48211, "sha256": "…", "url": "https://…/preisliste.pdf", "suggestedFilename": "preisliste.pdf" }]
```

Refusal reasons: `CLICK_DOWNLOADS_OFF`, `BLOCKED`, `UNRESOLVABLE`, `TLS_INVALID` (a click-navigated file the guarded
fetch takes, from a server whose certificate does not verify), `TOO_LARGE`, `SESSION_DOWNLOAD_LIMIT`,
`CAPTURE_STORE_FULL`, `TIMEOUT`, `FAILED`, `SIZE_UNWATCHABLE`; each with a `message`. `name` and `suggestedFilename` come from the site:
the caller sanitises the name and takes the type from the bytes.

Every click download leaves one line `click download` in the renderer log: `host` (the host of its address only, never
its path or query), `totalBytes` (announced, else null), `receivedBytes` (what arrived before the end; 0 for a
refusal at the headers, null when the guarded fetch cut a file without naming its size), `outcome` (`STORED`,
`TOO_LARGE`, `CANCELLED` with its `reason` for every other refusal such as `TIMEOUT`, `BLOCKED` or
`SESSION_DOWNLOAD_LIMIT`, `FAILED`, `SIZE_UNWATCHABLE`), `via` (`headers`, `navigation`) and `durationMs`:

```json
{"level":"info","message":"click download","callerClass":"prod","host":"files.example","totalBytes":104857600,"receivedBytes":0,"outcome":"TOO_LARGE","via":"headers","durationMs":3}
```

#### A click that should download (`expectDownload`)

A download button often leads to a waiting page ("Downloading…, please wait", often in an iframe) whose script starts
the real download seconds later, and a link to a PDF opens Chrome's PDF viewer instead of a download (Chrome runs
headed in Xvfb, where the viewer is on). A click with `expectDownload: true` therefore, once the page settled and no
download started yet, waits up to `RENDER_CLICK_DOWNLOAD_WAIT_MS` (15,000; never past the `act` deadline less 10 s for
the rest of the answer), polling every 250 ms, for either

- a download event: from the tab, any of its frames or a popup it opened (taken as above), or
- a navigation of the click (main frame or a frame, every tab) whose response is a file and no page:
  `Content-Disposition: attachment` (taken only when the browser did not download it itself within 2 s) or a
  successful answer whose type is no HTML (a PDF the viewer shows); in a frame other than the main frame a picture,
  plain text, a script, a style, JSON or XML counts only as an attachment (an ad frame's tracking pixel is no
  download). That file becomes the download by the guarded
  fetch (the address guard on every hop, at most 5 redirects, no cookies; not from the tab's network buffer, which
  holds the viewer's own document for a PDF; at most `RENDER_DOWNLOAD_WAIT_MS` and never past the `act` deadline less
  5 s, else `TIMEOUT`) under the same caps (`maxDownloadBytes`, what the session may still
  download, the capture store), fail closed; refused with `CLICK_DOWNLOADS_OFF` when the session has click downloads
  off, `FAILED` when the site answers the fetch with an error (a file only a signed-in browser gets). The stored
  entry carries `via: "navigation"`.

The wait stops early only when the tab is closed. The answer names it:

```json
"downloadWait": { "state": "none", "waitedMs": 15000, "waitingPage": true, "fileUrl": "https://…/price.pdf" }
```

`state`: `download` (a download started), `fileResponse` (a navigation answered a file), `none` (nothing within the
wait). With `none`: `waitingPage` (the click navigated or loaded a frame) and `fileUrl` (null unless known: an address
of the click's navigations that names a file by its extension, else a meta refresh or a link to a file in the frames
the click loaded; page text). A click without `expectDownload` neither waits nor fetches.

While a main-frame navigation of the click (its tab or a popup) has not answered yet — a slow server, a file the
server builds before its first byte — the wait goes on past `RENDER_CLICK_DOWNLOAD_WAIT_MS` up to the `act` deadline
less 10 s: a download that begins then is still this click's (stored or refused in `downloads[]`). Such a click does
not wait for its navigation to commit either (`noWaitAfter`; a download never commits, and a server slower than the
element timeout turned the click into `ACTION_TIMEOUT`). When nothing came, `none` adds what the click's navigation
did:

```json
"downloadWait": { "state": "none", "waitedMs": 35000, "waitingPage": false, "fileUrl": null,
  "pendingUrl": "https://files.example.net/export.bin" }
```

`pendingUrl`: the address that had not answered (a download it starts later is reported in `downloads[]` of the next
`act` or `navigate`); else `failedUrl` with Chrome's `failure` (`net::ERR_ABORTED`, `net::ERR_BLOCKED_BY_CLIENT`)
for a request that failed and was not repeated (a popup's first request, aborted and loaded again in its guarded tab,
does not count). Page text.

Every download a page starts is reported, refused ones included (`TOO_LARGE` when it was refused at its headers or
the size watch cancelled it, with its `url`): in the answer of the action that caused it, a download that began after
that answer in the next `act` or `navigate`. A download to another host (a direct link, a redirect, a link into a new
window) reaches the same listener; the integration suite covers all three with a 100 MiB `application/octet-stream`
that announces its `Content-Length` (refused at the headers, 0 bytes on disk), and the same file chunked (cancelled
while it arrives, measured on disk).

#### Referer of fetched files

Where the renderer fetches a file itself — the click-navigated file above, a picture of the logo export, an asset of
the design analysis, `POST /browser/fetch` with `referer` — it sends the page that showed or linked the file as
`Referer`, exactly as Chrome does under its default policy `strict-origin-when-cross-origin` (`lib/referer.mjs`): on
the page's own origin the page's address without fragment, to another host only the page's origin
(`https://www.example.com/`), from an https page to an http file none, never user info. A site's hotlink check that
lets a real visitor through lets the fetch through too, and no more of the address leaves than Chrome would let leave.
The click-navigated file takes the Referer Chrome sent with the navigation, else the page the click was on. A popup's
first request is aborted until its tab is guarded; its guarded repeat sends the Referer Chrome had sent. Every
redirect hop computes the Referer again for its own address (`headersForHop()` in `lib/fetch.mjs`), as Chrome does: a
same-origin file that redirects to a CDN sends the CDN only the origin, a redirect from https to http none. Never
cookies.

Why no Chrome preference (`plugins.always_open_pdf_externally`): it lives in the profile's `Preferences` file, which a
non-persistent launch cannot set without a persistent profile per session, and it would turn every PDF a session only
reads (`navigate` to a PDF) into a download. Taking the navigated file only for a click that asked for a download
keeps both.

### File uploads

Off by default. With `allowFileUploads: true` on `open` (or a `navigate` that opens) the caller hands files in parts
of at most 45,000 bytes (`upload`: inside the 64 KB JSON body), each upload at most `RENDER_UPLOAD_MAX_BYTES`
(10 MiB), all of a session `RENDER_UPLOAD_SESSION_BYTES` (50 MiB). A later `act click` with `uploadIds` (at most
`RENDER_UPLOAD_MAX_FILES_PER_CLICK`, 5) fills the file chooser the click opens with those files (only the first for a
single-file field); the page never chooses a file itself. The names of chosen files count as typed text: a request
that carries one needs the operator's release (a form post answers `CONSENT_REQUIRED` as for typed text). That release
does not hold the file back: a page script can read a chosen file as soon as it is chosen (through the input's
file list) and send it without a form, in any request the guard lets through, and the typed-text match of a request
body does not see raw file bytes. So the operator's consent to an upload covers the target site (the page's host), not
only one request. The click's
answer names what happened: `fileChoosers[{state: "filled", files[{name, size}]}]`, `{state: "refused", reason:
"UPLOADS_OFF"|"NO_FILES"|"CHOOSER_FAILED", message}`, or `{state: "none"}` when the click opened no chooser. Without
`allowFileUploads` a chooser is refused (`UPLOADS_OFF`) and logged (`fileUploadRefused`), as before.

## File fetch (`POST /browser/fetch`, every role)

Body `url` (http/https), `offset` (bytes already received, default 0), optional `maxBytes` (the cap of the whole
file; PHP sends `AI.Browser.downloads.maxDownloadBytes`, the cap of a click download), `userAgent`, `referer` (the
page that showed or linked the file; sent as Chrome would send it: › Click downloads › Referer of fetched files). The
same guarded fetch as the analyses (every hop checked, the connect pinned to the checked public addresses, at most 5
redirects), as a **stream with a cap on the whole file**: `200 application/octet-stream` with the headers
`X-Fetch-Reason: OK`, `X-Fetch-Final-Url`, `X-Fetch-Status`, `X-Fetch-Content-Type` (what the server claimed),
`X-Fetch-Offset`, `X-Fetch-Total-Size` (when the server named it), `X-Fetch-Max-Bytes` (the cap in force). `offset`
asks the server for the rest (`Range`); a server that answers the whole file has its first `offset` bytes skipped by
the renderer, so the stream always starts at `offset`. A transfer without progress for `RENDER_FETCH_IDLE_TIMEOUT_MS`
is cut off (the caller continues at its offset). Every other outcome is the usual JSON
`{"status":200,"data":{"reason":"BLOCKED"|"UNRESOLVABLE"|"HTTP_ERROR"|"OUT_OF_RANGE"|"TIMEOUT"|"TOO_MANY_REDIRECTS"|
"FETCH_FAILED"|"TLS_INVALID"|"TOO_LARGE", url, finalUrl, statusCode}}`.

**TLS.** Every hop verifies the server's certificate against the system's trust store, like a browser (since 0.10.6;
before, certificates were not checked). A server whose certificate is expired, self-signed, has an incomplete chain or
names another host is refused `TLS_INVALID` with its `cause` (`tls CERT_HAS_EXPIRED …`, `CERTIFICATE_ERROR_CODES` and
`isCertificateError()` in `lib/fetch.mjs`); there is no switch and no fetch without the check. The same holds for the
guarded fetch of a click-navigated file (inline PDF), logo pictures and assets. Pages the browser itself loads (renders,
sessions, and a click download Chrome takes) are not covered: their browser contexts run with `ignoreHTTPSErrors`.

**Byte cap.** The cap is the request's `maxBytes`, at most `RENDER_FETCH_MAX_BYTES` (50 MiB; it holds also when a
caller sends none), counted for the whole file (an `offset` counts as received). Fail closed:

- a file whose size is announced over the cap (`Content-Length`, or the total of a `Content-Range`) is the JSON outcome
  `TOO_LARGE` with `maxBytes`, `totalSize` and `message` (`the file is larger than the cap per download`, the sentence
  of a click download over its cap) before a byte of its body is read; an `offset` past the cap is `TOO_LARGE` at once;
- a file without an announced size streams up to the cap; the first byte over it aborts the source connection, and the
  answer ends after the bytes up to the cap **without the end of its chunked body** (the connection is closed): a
  client never reads it as complete. PHP reads a cut stream that reached `X-Fetch-Max-Bytes` as `TOO_LARGE` and never
  writes more than its own cap either (so a renderer before 0.10.4, which streams without a cap, is stopped there).

One refused file is fetched once: `TOO_LARGE` fails the file at once (no retry, no second transfer by the worker).

**Addresses and families.** The guard resolves every address of the host (A and AAAA) and refuses the host when one is
not public; the connect gets all of them, **IPv4 first**, and tries the next checked address when one cannot be
reached (`ENETUNREACH`, `EHOSTUNREACH`, `ECONNREFUSED`, no answer within 250 ms: Node's `autoSelectFamily`). A pod
without an IPv6 route therefore reaches a host with A and AAAA records over IPv4.

**User-Agent.** The request's `userAgent`, else `Mozilla/5.0 (compatible; ddd-agent-browser-renderer/<version>)`.
Some file servers cut the connection right after they read a browser's User-Agent from a client whose TLS handshake is
no browser's (and also when none is sent): a request that loses its connection in the http phase before any answer
(`ECONNRESET`) is asked once more under the renderer's own name (log field `userAgentRepeated`). The same holds for
the guarded fetch of a click-navigated file, logo pictures and assets.

**Cause of a failure.** `FETCH_FAILED`, `TIMEOUT` and `TLS_INVALID` carry `cause`
`{"phase":"dns"|"connect"|"tls"|"http","code":"ENETUNREACH","family":"IPv6","address":"2001:db8::1","tried":2}`
(`tried` only when several addresses were tried; for a connect that failed on every address, the last one). The log
line `fetch` names it (`"cause":"connect ENETUNREACH IPv6 [2001:db8::1]"`), a click download refused `FAILED` carries
it as `cause` and in its `message` (`the renderer could not fetch the file the click opened (connect ENETUNREACH IPv6
[2001:db8::1])`); PHP shows it after the reason (`BrowserFetchFailureCause`). Only error codes and IP addresses, no
text of the site.

## Environment

| Variable | Default | |
|---|---|---|
| `RENDER_ROLE` | `stateless` | `stateless`, `session` or `all` |
| `RENDER_TOKENS_<CLASS>` | — | caller tokens of a class |
| `RENDER_TOKENS_<CLASS>_FILE` | — | the same from a file (one token per line or comma-separated); with the variable too: the start stops. `RENDER_PEER_TOKEN_FILE`, `RENDER_METRICS_TOKEN_FILE` likewise |
| `RENDER_EGRESS_PROXY_URL` | — | the egress proxy (`http://<service>:3128`); set: every context and the renderer's own transfers go through it ("Security fences"). The four `RENDER_EGRESS_PROXY_*` come together; one missing stops the start |
| `RENDER_EGRESS_PROXY_KEY_FILE` | — | the file of the base key shared with the proxy (at least 32 bytes, read byte for byte as the proxy reads it: only a trailing line break dropped); the variable `RENDER_EGRESS_PROXY_KEY` itself stops the start |
| `RENDER_EGRESS_PROXY_CONTROL_URL` | — | the proxy's control port (`http://<headless service>:3129`): revocations go to every address it resolves to |
| `RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE` | — | the file of the control token shared with the proxy (at least 16 bytes, read like the key); the variable itself stops the start |
| `RENDER_RENDERER_HEAP_BYTES` | 2,147,483,648 | V8 heap cap of every renderer (at least 256 MiB); an invalid value stops the start |
| `RENDER_RENDERER_WASM_BYTES` | 1,073,741,824 | one WebAssembly memory of a renderer (at least 16 MiB); an invalid value stops the start |
| `RENDER_MAX_PAGES_<CLASS>` / `RENDER_MAX_SESSIONS_<CLASS>` | 2 / 3 (`…prod`), 1 / 1 | per class |
| `RENDER_QUEUE_MAX` | 10 | waiting screenshots per class |
| `RENDER_HOST_GAP_MS` | 5000 | gap between two screenshots of one host |
| `RENDER_CHROME_SANDBOX` | `0` | `1` runs Chrome with its sandbox (`chromiumSandbox: true`; only under gVisor or with user namespaces; a Chrome that cannot start sandboxed, or whose processes run without it, ends the start, never a fallback); `0` adds `--no-sandbox`. Any other value stops the start. The older `RENDER_CHROME_NO_SANDBOX=0` still means `1` while `RENDER_CHROME_SANDBOX` is unset ("Security fences") |
| `RENDER_CAMOUFOX` | `0` | `1` switches the Camoufox fallback after a bot challenge on (stateless role; its redirect hops are judged only after they were sent, "Security fences"). Any other value stops the start |
| `RENDER_METRICS_TOKEN` | — | the token `GET /metrics` needs as `Authorization: Bearer …`; unset: only a request from inside the pod (loopback) |
| `RENDER_BLOCKED_ADDRESSES` | — | further IPs/CIDRs the guard refuses (the cluster's own public addresses) |
| `RENDER_OWN_PAGE_HOSTS` | — | the non-public hosts of the backend's own pages (exact names or IP literals, each with an optional port: `host` = 80 and 443, `host:port` / `[ipv6]:port` = that port alone; comma-separated, no wildcards; Screenshot › Own pages). Needs `RENDER_OWN_PAGE_TOKEN_KEY`, `RENDER_ROLE=stateless` and `RENDER_EGRESS_PROXY_URL`; otherwise the start stops |
| `RENDER_OWN_PAGE_TOKEN_KEY_FILE` | — | the file of the own-page token's derived key (64 hex characters; Screenshot › Own pages); the variable `RENDER_OWN_PAGE_TOKEN_KEY` works too (warned; refused with the egress proxy, like every secret) |
| `RENDER_WINDOW_VALUE_TIMEOUT_MS` | 10,000 | the longest wait for a `readWindowValue` (at most 30,000); a request may ask for less |
| `RENDER_WINDOW_VALUE_MAX_BYTES` | 262,144 | the largest JSON text of a `readWindowValue` (at most 1 MiB); a request may ask for less |
| `RENDER_MAX_FETCHES_<CLASS>` | 4 (`…prod`), 2 | parallel transfers of `/browser/fetch` per class |
| `RENDER_CAPTURE_STORE_BYTES` | 96,000,000 | bytes a session's captures hold together for `files` (page capture, snapshot, saves, downloads); `pageSnapshot` `maxBytes` may ask for less |
| `RENDER_ASSET_MAX_FILE_BYTES` | 25,000,000 | one file of the `assets` export, the logo, a saved asset and the guarded plain fetch; `maxFileBytes` of a request may ask for less |
| `RENDER_MAX_TYPED_CHARS` | 200 | one text `act type` takes; named in the session's `limits` (`maxTypedChars`) |
| `RENDER_DOWNLOAD_MAX_BYTES` | 52,428,800 | one click download; `maxDownloadBytes` of `open` may ask for less |
| `RENDER_DOWNLOAD_SESSION_BYTES` | 150,000,000 | every click download of one session together |
| `RENDER_DOWNLOADS_DIR` | a fresh private directory below the temp directory | where Chrome writes click downloads (the size watch's fallback looks there); not writable: click downloads are refused (`unavailableFeatures`) |
| `RENDER_CAPTURE_MAX_SCREENSHOT_HEIGHT` | 200,000 | page height the screenshot parts of a capture cover |
| `RENDER_FETCH_IDLE_TIMEOUT_MS` | 30,000 | a transfer without progress for this long is cut off |
| `RENDER_FETCH_MAX_BYTES` | 52,428,800 | the whole file of one `POST /browser/fetch` (also without `maxBytes`); a request's `maxBytes` may ask for less (File fetch › Byte cap); named in `/healthz` `limits` (`fetchMaxBytes`) |
| `RENDER_SESSION_IDLE_SECONDS` | 300 | idle close of a session (at least 30); with a waiting release `max(idle, 900)` |
| `RENDER_SESSION_MAX_SECONDS` | 1800 | maximum age of a session (at least the idle time); a bad value stops the start |
| `RENDER_PEER_SERVICE` | — | peer mode: the DNS name of the **headless** Service of the session pods (never the ClusterIP Service) |
| `RENDER_PEER_PORT` | 8081 | the internal peer port (roles `session`, `all`); must differ from `PORT`; `0` picks a free port (tests) |
| `RENDER_PEER_TOKEN` | — | **required in peer mode** (the start fails without it): the secret on the peer port (`X-Render-Peer-Token`), the same on every pod; surrounding white space is trimmed |
| `RENDER_DRAIN_TIMEOUT_SECONDS` | 600 | peer mode only: how long a pod drains after SIGTERM |

**Limits** (lib/settings.mjs; an unset, empty or invalid value keeps the default; `/healthz` `limits` and the
session's `limits` name the values in force). New defaults in 0.10.0: tabs 6 (was 3), navigations 200 (was 60),
transfer 500 MB (was 200 MB), snapshot 60,000 characters (was 20,000).

| Variable | Default | |
|---|---|---|
| `RENDER_SESSION_MAX_TABS` | 6 | tabs of one session |
| `RENDER_SESSION_MAX_NAVIGATIONS` | 200 | navigations of one session (`LIMIT_REACHED`) |
| `RENDER_SESSION_MAX_TRANSFER_BYTES` | 500,000,000 | bytes one session may load (closed with `transferLimit`) |
| `RENDER_SESSION_MAX_REDIRECT_HOPS` | 5 | redirect hops of one navigation |
| `RENDER_SESSION_MAX_QUEUED_ACTIONS` | 3 | actions waiting per session before `BUSY` |
| `RENDER_SESSION_MAX_EVENTS` | 1000 | events a session's log keeps |
| `RENDER_SESSION_NAVIGATION_GAP_MS` | 1000 | gap between two navigations of a session |
| `RENDER_SESSION_RELEASE_TTL_SECONDS` | 900 | how long a release token of a submission holds |
| `RENDER_SESSION_DIALOGS` | `dismiss` | `dismiss` or `accept` JavaScript dialogs (a submission a dialog starts still needs the release) |
| `RENDER_SESSION_PERMISSIONS` | — | permissions granted to every session, comma-separated from `geolocation`, `notifications`, `clipboard-read`, `clipboard-write` |
| `RENDER_SESSION_VIEWPORT_MAX_WIDTH` / `_HEIGHT` | 1920 / 2000 | the session viewport a caller may ask for |
| `RENDER_SNAPSHOT_MAX_CHARS` | 60,000 | the longest snapshot page a caller may ask for (`maxChars`) |
| `RENDER_SNAPSHOT_DEFAULT_CHARS` | 6000 | a snapshot page without `maxChars` |
| `RENDER_SCREENSHOT_MAX_BYTES` | 15,000,000 | one screenshot (session and stateless; `TOO_LARGE`) |
| `RENDER_SCREENSHOT_MAX_HEIGHT` | 20,000 | one session screenshot's height and a stateless page's `maxPageHeight`; a larger value is cut to 30,000 (memory: a 1920 px page that tall is ~230 MB of pixels) |
| `RENDER_SCREENSHOT_FORMATS` | `png,jpeg` | the formats a screenshot may have (the first is the default) |
| `RENDER_PAGE_MAX_TRANSFER_BYTES` | 20,000,000 | what one stateless page may load |
| `RENDER_PAGE_VIEWPORT_MAX_WIDTH` / `_HEIGHT` | 1920 / 8000 | the stateless viewport a caller may ask for |
| `RENDER_PAGE_MAX_DENSITY` | 3 | the stateless pixel density a caller may ask for |
| `RENDER_SELECT_MAX_VALUES` | 20 | values of one `act select` |
| `RENDER_INSPECT_MAX_PROPERTIES` | 40 | properties of one `analyse inspect` |
| `RENDER_FILES_MAX_IDS` | 5000 | file ids of one `files` call |
| `RENDER_FILES_PACKET_BYTES` | 8,000,000 | bytes one `files` answer carries (the rest named) |
| `RENDER_SAVE_ASSETS_MAX_IDS` | 20 | ids of one `saveAssets` |
| `RENDER_ASSET_EXPORT_MAX_STYLESHEETS` / `_FONT_FILES` / `_BYTES` | 30 / 12 / 60,000,000 | the `analyse assets` export |
| `RENDER_LOGO_MAX_ORIGINAL_BYTES` / `RENDER_LOGO_MAX_DECLARED_BYTES` | 2,000,000 / 2,000,000 | a logo's served original and a declared logo |
| `RENDER_UPLOAD_MAX_BYTES` | 10,485,760 | one file for a file chooser (File uploads) |
| `RENDER_UPLOAD_SESSION_BYTES` | 52,428,800 | every upload of one session together |
| `RENDER_UPLOAD_MAX_FILES_PER_CLICK` | 5 | files one click may choose |
| `RENDER_DOWNLOAD_WAIT_MS` | 30,000 | how long a click waits for its download |
| `RENDER_CLICK_DOWNLOAD_WAIT_MS` | 15,000 | how long a click with `expectDownload` waits for its download to start (a waiting page), capped by the `act` deadline less 10 s |
| `RENDER_ELEMENT_ACTION_TIMEOUT_MS` | 10,000 | one click, fill, select or key press on an element |
| `RENDER_CONSENT_BUDGET_MS` | 4000 | the cookie banner after a navigation |
| `RENDER_NETWORK_IDLE_MS` | 500 | quiet network that counts as idle (stateless) |
| `RENDER_DEADLINE_<ACTION>_MS` | navigate 45,000, analyse 60,000, tabs 45,000, screenshot 40,000, files 60,000, act 45,000, page snapshot 180,000, assets 60,000, save assets 60,000, logo 60,000, upload 30,000, pictures 60,000, mark pictures 60,000 | the deadline of a session action (`RENDER_DEADLINE_PAGE_SNAPSHOT_MS`, `RENDER_DEADLINE_SAVE_ASSETS_MS`, …) |
| `RENDER_DEADLINE_CAPTURE_MS` | 180,000 | `analyse capture` |
| `RENDER_PICTURES_BUDGET_MS` | 45,000 | the read budget of `pictures` (scroll, lazy pictures, context); what is not read in it is counted |
| `RENDER_FALLBACK_EXTRA_MS` | 30,000 | extra time of a stateless screenshot for the fallback engine |
| `RENDER_FETCH_TIMEOUT_MS` / `RENDER_FETCH_MAX_REDIRECTS` | 20,000 / 5 | the guarded fetch of one asset or logo file |

Fixed, no setting: the address guard on every request and hop, http(s) only, no typing into password, PIN, TAN, IBAN
or card fields or payment frames, cookie banners declined, foreign bytes stored and never executed, the decoder
limits, service workers blocked (their requests would pass neither guard layer), the 64 KB JSON request body.

| Variable | Default | |
|---|---|---|
| `RENDER_TEST_FIXTURE_HOSTS` | — | tests only: host names under `.test` that pass the guard |
| `RENDER_TEST_FAKE_SESSIONS` | — | tests only, never in production: `1` serves stand-in sessions without Chrome (`test/fixtures/fake-sessions.mjs`) |
| `RENDER_TEST_FAKE_CHROME_START_MS` | 0 | tests only, with `RENDER_TEST_FAKE_SESSIONS`: the stand-in is ready only after this long (a signal during the start) |

## Several session pods

The session role scales over N pods behind one Service without an external store: a session stays in the pod that
opened it, and its key names that pod. Example manifests: `deploy/k8s/sessions/` (Kustomize, with its own README and
the acceptance run).

- **Peer mode** = `RENDER_PEER_SERVICE` is set: the DNS name of the headless Service of the session pods (`clusterIP:
  None`, `publishNotReadyAddresses: true`). Always the headless one, never the ClusterIP Service: through the ClusterIP
  a pod could reach itself with a rewritten source address. Without it the pod is a single pod (empty peer table).
- **Two listeners:** the public port (`PORT`) as before plus routing; the internal port (`RENDER_PEER_PORT`, also on a
  single pod) with the session routes for this pod's sessions only (never forwarded: no loop), `GET /peer/state` and
  `GET /metrics`. The owner checks `X-Render-Token` on the internal port too (class separation stays), so every pod
  needs the same caller tokens (a pod with other tokens answers a forwarded request with 401, which the forwarding pod
  answers as `502`). In peer mode `RENDER_PEER_TOKEN` is required: the session routes and `/peer/state` on the internal
  port need `X-Render-Peer-Token` (`/metrics` does not; it needs `RENDER_METRICS_TOKEN` as a Bearer token, or a request
  from inside the pod while that is unset). Every answer of the internal port
  carries the header `X-Render-Incarnation` (the answering pod).
- **Peer table:** incarnation → address, filled only from an address that names exactly that incarnation under
  `/peer/state`, or from the socket address of an incoming peer query (`X-Render-Peer: <incarnation>`). A live entry is
  never overwritten; it falls when its address stops answering or names another incarnation. At most 64 entries: with
  more than 65 pods the sessions of pods that found no place in a table answer `podGone` there. Rounds: one at the
  start (before readiness, at most about 2 s), then every 10 s over the Service's addresses
  (`dns.lookup(…, {all: true})`) and the table's. Peers named by another pod's `/peer/state` are asked before they are
  entered. An unknown incarnation triggers one shared rediscovery, at most one per second: a request inside that gap
  waits for the rest of it (up to about 1 s) and then the round, so a session of a pod that has just started is not
  reported gone; still unknown → `SESSION_GONE (podGone)`. `/healthz` shows the last round (`createPeers().stats()`):
  `peers.seen` the addresses it asked, `reachable` those that answered validly (draining ones included), `checkedAt`,
  `drainingPeers` `[{incarnation, address, ended}]` the peers whose `/peer/state` said `draining` or `closing`
  (`isDrainingState()`; `ended: true` = that address refuses connections since it said so: a pod that ended after its
  drain; held for at most `ENDED_DRAINING_ROUNDS` (3) rounds and only while connections are refused — any other failure
  there, such as `HTTP_401` or a bad state of a new pod on the reused address, is unreachable at once),
  `unreachablePeers` `[{incarnation, address, code}]` every other address that did not answer validly (`incarnation`
  null when the table never knew it). A draining peer is never unreachable: a deploy check counts only
  `unreachablePeers`, and leaves draining peers out of both its numbers (`reaches r of s live peers`). A pod that ended
  without this pod ever seeing it drain (it ended within one round, 10 s) is unreachable for that round.
- **Routing on the public port:** token (401 before any peer activity), then only `sessionKey` decides: own
  incarnation → local; another known incarnation → forwarded to that pod's internal port (a new connection each, fresh
  headers: `Content-Type`, `Content-Length`, `X-Render-Token`, `X-Render-Peer-Token`; the answer streamed through with
  status, `Content-Type`, `Content-Length`, `Retry-After`); a key that does not fit → `SESSION_GONE (unknown)`. The
  target is only ever an address from the table and the configured port: nothing of the caller flows into it.
  `GET /healthz`, `POST /browser/fetch` and the screenshot route are never forwarded.
- **Forwarding faults:** connect refused or timed out (2 s, one retry) → `SESSION_GONE (podGone)`, the entry falls;
  the holder is in its shutdown phase (its answer `SESSION_GONE (podGone)` carries `X-Render-Closing: 1`,
  `lib/peer/forward.mjs` `CLOSING_HEADER`, `isAnswerOfAClosingPod()`) → `SESSION_GONE (podGone)`, the entry falls (until
  the next round finds it again, then as a draining peer that is no placement candidate);
  the holder answers with another incarnation (a reused address) → `podGone`; connected but 240 s without a byte → `504`;
  closed before the answer headers → `502`; a peer that refuses the peer token → `502`; a caller that hangs up ends the
  upstream request.
- **Placement of a create** (`open`, `navigate` without key): local when the class has room and the pod does not drain;
  otherwise, after a fresh round, the ready, non-draining peers with room, most room first (ties at random), one after
  another (`429`, `503`, `401`, unreachable, or a connection that breaks before the answer headers → next; a candidate
  that stays silent for 240 s → `504`, metric result `timeout`). At most one round, then `429` `all sessions of this
  caller are open on every pod; close one or retry later` with `Retry-After: 60`. A create on the internal port is never
  passed on: full or draining → `429`.
- **Drain (peer mode**, `lib/peer/drain.mjs`, `createDrain()`**):** the first SIGTERM drains: both listeners stay open, open sessions keep working (also through
  other pods), idle close goes on, a public create is placed elsewhere, an internal one answers `429`. The pod closes
  when no session is open and no request runs, or after `RENDER_DRAIN_TIMEOUT_SECONDS` (600); a second signal closes at
  once. `/healthz` stays 200 with `draining: true` (a liveness probe must not kill a draining pod). A single pod closes
  at once on SIGTERM. **Shutdown phase** (after the drain or a second signal, while sessions and Chrome close): the
  public port closes, the internal port stays open until the exit: `GET /peer/state` (`"draining":true,
  "closing":true,"ready":false`), so its peers name it draining, not unreachable; `/metrics`; a session route answers
  `SESSION_GONE (podGone)` with `X-Render-Closing: 1` (its sessions are gone; as before, when the closed port answered
  `podGone`), a create `429`. A peer token or caller token check still comes first.
- **Signal during the start:** a SIGTERM or SIGINT before the pod is ready ends it at once with exit code 0 (nothing to
  drain): before node runs the entrypoint's trap stops Xvfb and exits; in node `lib/early-signals.mjs` (`takeOverSignals()`;
  preloaded with `--import`, the first import of `server.mjs` too) holds the signal until the server takes over, which
  then opens no further listener, takes no session and never reports ready on `/healthz`. Only a signal in the first
  few milliseconds of node's boot is lost (node is PID 1 and has no handler yet).
- **`GET /peer/state`** (internal): `{"incarnation","ready","draining","closing","open":{"<class>":2},"cap":{"<class>":4},
  "peers":[{"incarnation","address"}]}`; `closing` (since 0.9.5) is true only in the shutdown phase, which also sets `draining`.
  A peer of an older image sends no `closing`: it counts as not closing.
- **`GET /metrics`** (internal, Prometheus text, no session key as a label; `Authorization: Bearer
  <RENDER_METRICS_TOKEN>`, without the token set only from loopback, else `401`): `renderer_sessions_open{class}`,
  `renderer_sessions_cap{class}`, `renderer_session_forwards_total{result}`, `renderer_session_placements_total{result}`,
  `renderer_session_refusals_total{code}`, `renderer_peers_seen`, `renderer_peers_reachable`, `renderer_draining`,
  `renderer_chrome_sandbox` (1 only while the state read from Chrome's processes is `on`; `lib/metrics.mjs`, `createMetrics()`, access `lib/endpoint-access.mjs`). Prometheus: the
  scrape job sets `authorization: {type: Bearer, credentials_file: …}` (a ServiceMonitor: `authorization.credentials`
  from the Secret key `metrics`); the labels name caller classes and the session load, nothing else. Results of the forwards: `ok`, `podGone`, `timeout`, `broken`, `brokenBody`, `aborted`,
  `peerTokenRefused`; of the placements: `placed`, `full`, `timeout`, `aborted`. The counters with a fixed set of labels
  show 0 from the start (`count(name, labels, 0)` declares them), so alerts and `rate()` work on a fresh pod.
- **Logs:** the line `session action` names `forwardedTo` or `placedOn` (an incarnation); `peer unreachable` with the
  error code is the signature of a missing NetworkPolicy rule on the peer port.

**Host duties:**

- `RENDER_PEER_TOKEN` is set (required in peer mode), and in addition only renderer pods reach the internal port (a
  NetworkPolicy); never route the peer port from outside. A new peer token is a replacement of all pods, never a rolling
  update: old and new pods refuse each other (`502`, `podGone`).
- Every pod has the same caller tokens (`RENDER_TOKENS_*`); otherwise a forwarded request answers `502`.
- `RENDER_METRICS_TOKEN` is set (Secret key `metrics`) and the scrape job sends it.
- `/healthz` needs no token (it leaves out the caller classes without one) and, in peer mode, lists peer addresses and incarnations (`peers.drainingPeers`,
  `peers.unreachablePeers`): keep it inside the cluster (probes, the deploy check from inside) or behind the gateway's
  auth; never expose it publicly.
- `RENDER_PEER_SERVICE` names the headless Service; more than one pod without it is a misconfiguration (a request on the
  wrong pod answers `SESSION_GONE (podGone)`).
- The cap `RENDER_MAX_SESSIONS_<CLASS>` holds per pod and class: the capacity is N × cap. Without `RENDER_TOKENS_*` the
  only class is `dev`.
- A `preStop` hook sleeps 5 s before the SIGTERM, so the pod has left the Service's endpoints on every node before it
  drains; without it a request can still be routed to a pod that is just leaving (seen as a transport error while
  scaling down). `terminationGracePeriodSeconds` ≥ `RENDER_DRAIN_TIMEOUT_SECONDS` + 30 + the preStop time (the example:
  600 + 30 + 5 = 635; the grace period starts with the hook). A rolling update runs up to 2N pods for a while (old ones
  draining, new ones serving); who cannot carry that runs the same image as a StatefulSet or with a shorter drain.
- Pod-to-pod traffic keeps the source address (no `hostNetwork`, no source NAT between pods): the self-registration on
  `/peer/state` depends on it.
- The first rollout with this version replaces the old deployment: every open session ends (the key form changed).

## Image and runtime

- Base `node:24-bookworm-slim` pinned by digest (Node 24.5.0 or later: `engines`; the egress proxy needs it); Chrome stable from Google's APT repository (amd64 and arm64; the
  version is in `/app/chrome-version.txt` and in `/healthz`); Xvfb; fonts Liberation, DejaVu, Noto including emoji and
  CJK; Camoufox fetched at build into `/opt/camoufox`; Fanboy's Cookie List of the build day.
- No downloads at runtime. The image build runs the unit tests.
- uid/gid 1000, read-only root filesystem (everything writes to `/tmp` and `/dev/shm`), `TZ=Europe/Berlin`, locale
  `de_DE.UTF-8`, Chrome with `--no-sandbox` under runc (`RENDER_CHROME_SANDBOX=1` under gVisor: "Security fences").
- Resources (examples; measure with the own load): a session pod requests 1 CPU / 4 GiB and is limited to 2 CPU /
  6 GiB (`deploy/k8s/sessions/deployment.yaml`, `/tmp` `sizeLimit` 2 GiB, `/dev/shm` 1 GiB, which counts against the
  memory limit); a stateless pod about 3 CPU / 4.6 GiB as its limit (requests 1.5 CPU / 3 GiB), `/tmp` `sizeLimit`
  1 GiB, `/dev/shm` 1 GiB.
- Memory under gVisor: an idle session pod uses about 920–950 MiB under gVisor against about 330 MiB under runc (measured
  on a dev cluster with `RENDER_CHROME_SANDBOX=1`; gVisor's own kernel and page cache count against the pod). Plan
  requests and limits for that base before the sessions: a limit sized from runc measurements ends a gVisor pod
  earlier (OOMKilled, its sessions answer `podGone`).
- A Chrome crash ends the process (exit 1); the orchestrator restarts it. Open sessions are lost and answer
  `SESSION_GONE` (a new process has a new incarnation: through another pod `podGone`).
- Signals: `docker-entrypoint.sh` is PID 1 until it `exec`s node; a SIGTERM / SIGINT while it waits for the display
  stops Xvfb and ends the container with 0. Then node handles them (`lib/early-signals.mjs` from its first milliseconds):
  a single pod closes at once, a peer pod drains, a pod that is still starting ends at once with 0. The stateless role
  closes at once as well; in a Deployment it takes the same short `preStop` sleep (endpoints first, then the signal).

## Run and test locally

```bash
docker build -t ddd-browser-renderer:test renderer
docker run --rm -p 18080:8080 --shm-size=1g -e RENDER_ROLE=all ddd-browser-renderer:test   # auth off
curl -s localhost:18080/healthz
curl -s localhost:18080/browser/session/navigate -d '{"url":"https://example.com/"}' | jq '.data | {reason, sessionKey, snapshot}'

cd renderer && npm ci && npm test            # unit tests (no browser)
npm run test:local                            # the picture reader, window values, innerWidth, a page with a scrollbar, a 10,000 px page and own pages in a local Chrome (no image; own pages need a LAN address)
npm run test:integration                      # the image against fixture pages (Docker)
RENDER_IMAGE=ddd-browser-renderer:test node --test --test-concurrency=1 test/integration/peers.test.mjs   # three pods in one Docker network
docker build -t ddd-browser-hardening-proxy:local ../egress-proxy
docker tag ddd-browser-renderer:test ddd-browser-hardening-renderer:local
npm run test:container                        # the hardening with real Chrome under runc behind the egress proxy
```

`test/container/run.sh` starts the egress proxy and a session pod with `RENDER_CHROME_SANDBOX=1` on a Docker network of
its own (names with the prefix `ddd-browser-hardening`, removed at the end), runs `hardening.container.test.mjs` as
uid 1000 (sandbox state and the `--renderer-cmd-prefix` / `--no-sandbox` mutations, loopback literals and the
`<-loopback>` mutation, the context credential on page, fetch, worker and WebSocket requests, revocation, a site's 401,
popups, an endless action, the caps, the OOM score, the X cookie) and `root.container.test.mjs` as root with
`CAP_SYS_PTRACE` (Chrome's and Xvfb's environments, the renderers' namespaces and roots: a root's link must be
readable, and the X socket counts as absent only on ENOENT, or on ESRCH below a root that is the fdinfo directory of an
exited task — Chrome's chroot; any other error fails the proof). Chrome's sandbox under runc needs user
namespaces, so the renderer runs with `seccomp=unconfined`.

**B0 spike (gVisor, a dev cluster).** What gVisor changes (the sandbox under the pod's profile, namespace links,
per-context proxy auth for every request kind, `<-loopback>`, the caps and the native memory per renderer, OOM, focus
emulation, a per-context download directory, pod memory) only the cluster can show: `test/cluster/b0-spike.mjs` runs
inside a session pod and prints one JSON report; the steps and the go / no-go per item are in the package's
`docs/b0-spike-runbook.md`.

The unit tests (`test/*.test.mjs`) need no browser, no network beyond localhost and no fixed port; the image build runs
them. `test/integration/` and `test/cluster/` never run in the build. The cluster acceptance
(`test/cluster/acceptance.mjs`, in the image under `/app/test/cluster/`) runs against a deployed Service in phases:
`deploy/k8s/sessions/README.md` › "Acceptance".

Measurement over typical pages and bot-protected ones: `node measure/measure.mjs --endpoint=http://localhost:18080`.

## Licences

Patchright, Playwright, Lighthouse: Apache-2.0. `@duckduckgo/autoconsent`, Ghostery adblocker, Camoufox: MPL-2.0,
used unmodified. Fanboy's Cookie List: GPL-3.0 / CC BY-SA 3.0 (data). Google Chrome: proprietary.
