# Knowledge check 1.0.3

Version: 1.0.3
Since: v1.0.2

## Changelog entries

- **Ports and loopback:** the address guard refuses every port other than 80 and 443 (what the NetworkPolicy lets out) for navigations, subresources and redirect hops, on the tab's CDP layer and in the context route layer, and every loopback, link-local and private address in any spelling (`127.1`, `2130706433`, `[::127.0.0.1]` newly covered by `::/96`). A NetworkPolicy never applies to loopback inside the pod, and it let 8081 reach the peer pods. — Taught by: `renderer/README.md` › "Security fences" (Ports and loopback); `lib/guard.mjs` header; `ddd-module-agent-browser-specialist` SKILL troubleshooting row "a page on a port other than 80 / 443 … answers `BLOCKED`"; network-policy.yaml comment
- **DNS rebinding:** the verdict on a host holds 30 s, then it is resolved again; the address each answer came from is checked again (`AddressGuard#checkConnectedEndpoint()`): from a non-public address the host is blocked for the session or render, a document from it is replaced by `about:blank`, a navigation answers `BLOCKED`, a screenshot fails `BLOCKED`. WebSockets pass no interceptor (CDP Fetch does not pause them; Patchright's `routeWebSocket` stalls every socket without calling its handler, so it is not used): the NetworkPolicy fences them, and both renderer ports now cut every WebSocket upgrade. — Taught by: `renderer/README.md` › "Security fences" (DNS rebinding, WebSockets: the residual "the request itself has left by then" is stated); `lib/guard.mjs` header (three layers); SKILL troubleshooting row (port / rebound host)
- **`/metrics`** (peer port) needs `Authorization: Bearer <RENDER_METRICS_TOKEN>`; without the variable only a request from inside the pod (loopback) reads it. **`/healthz`** leaves out `sessions` and `caps` (caller class names) for a caller without a valid `X-Render-Token`; the deploy check reads none of them. — Taught by: `renderer/README.md` › "Security fences" (`/metrics`, incl. the loopback rule and the service-mesh caveat); README › Environment (`RENDER_METRICS_TOKEN`) and › metrics; `deploy/k8s/sessions/README.md` and `deployment.yaml`; SKILL host checklist and troubleshooting row "the metrics scrape answers `401`"
- **Camoufox fallback off by default** (`RENDER_CAMOUFOX=1` switches it on; any value other than `1` / `0` stops the start): Firefox has no CDP, so its redirect hops and answer addresses are judged only after the request was sent — the checks could not move before the request. Bot-challenged screenshots now answer `BOT_CHALLENGE` without a second try unless the host opts in. Its route layer now refuses other pages' requests and checks the server address too. — Taught by: `renderer/README.md` › "Security fences" (Camoufox); README › Environment (`RENDER_CAMOUFOX`) and › Screenshot pace; SKILL troubleshooting row "`BOT_CHALLENGE` without a second try"
- **Click downloads:** the size watch is bound to its own download (the GUID Chrome names the file and its progress by); the fallback that claimed the first new file of the downloads directory by time is gone. Without the path the browser library keeps, a download is refused `SIZE_UNWATCHABLE`. — Taught by: `renderer/README.md` › "Security fences" (Click downloads) and README › "Click downloads"; `lib/session/downloads.mjs` header; SKILL troubleshooting row `SIZE_UNWATCHABLE`
- **Stateless screenshots:** `url` must be `http` or `https` (else 400); a render gets a context route layer (requests of any other page refused, every first URL checked again) and a popup guard (other pages closed at once). — Taught by: `renderer/README.md` › "Security fences" (Stateless screenshots); README › Screenshot (`url` http/https)
- **Chrome sandbox as a setting:** `RENDER_CHROME_SANDBOX` `0` (default, today's behaviour) or `1`. Without the sandbox one renderer exploit reaches every session in the pod; with `1` Chrome starts without `--no-sandbox`, and a Chrome that cannot start sandboxed ends the start with the cause — never a silent fallback. Site isolation stays off with either value (the guard's per-page CDP layer would miss a cross-site frame's early redirect hops; sessions are separate browser contexts either way). The state is logged at the start (a warning while off), in `/healthz` `chromeSandbox` (authenticated) and in `renderer_chrome_sandbox`. The older `RENDER_CHROME_NO_SANDBOX=0` still means on. Camoufox keeps Firefox's own content sandbox. — Taught by: `renderer/README.md` › "Security fences" (Chrome sandbox, incl. the residual of site isolation off and the tokens an unsandboxed exploit reaches); README › Environment (`RENDER_CHROME_SANDBOX`); `deployment.yaml` comments; `lib/chrome-arguments.mjs`; SKILL host checklist and troubleshooting row "did not start with its sandbox"
- **Shared workers and speculation-rules preloading off:** both send requests no guard layer sees (a shared worker is its own target; prefetch and prerender run in the browser process) — measured: a page reached loopback on any port through either. Chrome starts with `--disable-shared-workers` (pages see no `SharedWorker`), and the image installs the managed Chrome policy `renderer/lib/chrome-policy.json` (`NetworkPredictionOptions: 2`) at `/etc/opt/chrome/policies/managed/`. The guard also refuses the IPv6 prefixes that embed any IPv4 address (`64:ff9b:1::/48`, `2002::/16`, besides `64:ff9b::/96`). — Taught by: `renderer/README.md` › "Security fences" (Workers and preloading; Ports and loopback for the IPv6 prefixes); Dockerfile comment; `lib/chrome-arguments.mjs`; SKILL troubleshooting row "a site that needs `SharedWorker` fails"
- **Resources:** the example session Deployment sets requests 1 CPU / 4 GiB, limits 2 CPU / 6 GiB and a `/tmp` `sizeLimit` of 2 GiB; the README names about 3 CPU / 4.6 GiB for a stateless pod. — Taught by: `renderer/README.md` › "Security fences" (Resources); `deploy/k8s/sessions/deployment.yaml` and its README; SKILL host checklist

## New symbols

None: no public symbol is new since v1.0.2.

## Knowledge pass (a fresh session, not the one that built the change)

- Status: `adb9e22` since v1.0.2 reviewed against the code, `## Unreleased` and README › "Security fences" by a session
  that did not build it, with an adversarial security review (guard probes in a scratch script; a real Chrome 158
  session through the production `BrowserSession` and flags against a loopback "victim" server; a Linux Chrome
  container for the policy). Three defects fixed with tests in `a338c65` (`fix(security): …`); no blocking finding left.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist`: host
  checklist names the security settings; troubleshooting rows for `BLOCKED` ports / rebound hosts, `BOT_CHALLENGE`
  without Camoufox, metrics `401`, sandbox crash-loop, `SIZE_UNWATCHABLE`, `SharedWorker` / preloading off; the
  `description` now names "security" (1,020 characters, no `#`).
- References and READMEs updated: `renderer/README.md` › "Security fences" (new section), Environment
  (`RENDER_CHROME_SANDBOX`, `RENDER_CAMOUFOX`, `RENDER_METRICS_TOKEN`), Click downloads, Screenshot;
  `renderer/deploy/k8s/sessions/` README, `deployment.yaml`, `network-policy.yaml`; CHANGELOG deploy steps 1–7.
- Stale knowledge removed: the guard header no longer says rebinding is left to the NetworkPolicy; the downloads
  header no longer describes the directory fallback (`findDownloadFileInDirectory()` removed, no reference left);
  deploy README no longer says `/metrics` needs no token; `RENDER_CHROME_NO_SANDBOX` is documented as the older switch
  only. No package links to the changed lines (the renderer is the module's own private npm package; no PHP changed:
  `BrowserRendererContract` and the deploy check read only the public `/healthz` fields).
- Adversarial review (the prompts a–g):
  - (a) Guard spellings, all `BLOCKED`: `127.1`, `2130706433`, `0x7f.0.0.1`, `0177.0.0.1`, `0`, `0.0.0.0`, `[::]`,
    `[::1]`, `[::ffff:127.0.0.1]` (serialised `::ffff:7f00:1`, caught by the `::ffff:` rule), `[::127.0.0.1]`,
    `[::ffff:0:7f00:1]`, `localhost.`, `ⓛocalhost` (IDNA maps it), `foo.localhost.`, `fc00::/7`, `fe80::`, RFC 1918,
    `100.64/10`, `169.254.169.254`, `64:ff9b::/96`, ports `:8081` (also `:080` normalises to 80, allowed). Private
    ranges are refused by the guard and by the policy. Defect fixed: `64:ff9b:1::/48` (local-use NAT64) and
    `2002::/16` (6to4) were PUBLIC. In Chrome (fixture page, victim on 127.0.0.1:random): img, fetch, redirect hop,
    `data:` / `blob:` / `srcdoc` frames, dedicated workers (blob and URL), service worker (blocked), `sendBeacon`,
    `EventSource`, `<link rel=prefetch>`, popup, `target=_blank` form: none reached the victim. **Defects found:** a
    SharedWorker's `fetch()` and speculation-rules `prefetch` / `prerender` reached the victim (no layer sees them).
    Fixed: `--disable-shared-workers` (verified: no hit, `SharedWorker` undefined) and the managed policy
    `NetworkPredictionOptions: 2` in the image (verified in a Linux Chrome container with `launch()` + `newContext()`:
    no hit; without the policy both hit). Feature flags (`Prerender2`, `SpeculationRules` …) did not stop them.
  - (b) Rebinding recheck: reads `remoteIPAddress` after the answer; the request did reach the address. The residual is
    stated honestly ("The request itself has left by then; the port rule and the NetworkPolicy are what keep it from a
    service"). With the port rule a rebound request reaches only :80 / :443 on loopback (nothing listens) or the
    network (policy: public ranges only). Rest: a non-RFC 1918 pod or service range passes both — now documented
    (`RENDER_BLOCKED_ADDRESSES` + policy `except`).
  - (c) WebSockets: confirmed unguarded in Chrome (page and dedicated worker reached loopback:any port with an
    upgrade). The NetworkPolicy cannot fence loopback; it denies egress to service and pod ranges except 8081 to the
    session pods. Both renderer ports drop every upgrade (`server.on('upgrade', … destroy())`); no test covered it —
    added (fails without the cut). No other listener in the pod (Chrome via pipe, no DevTools port).
  - (d) `/metrics` without a token: `isLoopbackAddress(request.socket.remoteAddress)`. A page in the pod's Chrome
    cannot reach it: fetch / subresources are refused by the guard (loopback, port 8081), WebSocket upgrades are cut,
    and the two unguarded sources above are now off. Documented caveat: a mesh sidecar delivers inbound traffic over
    loopback (set the token there).
  - (e) Download ownership: the watch reads `temporaryPathOf()` (Playwright's artifact path = downloads dir + GUID) and
    `DownloadProgressBook.watch(guid)` only; no time- or address-based claim is left; without the path the download is
    refused.
  - (f) Site isolation off with the sandbox on: correct — a renderer process belongs to one browser context, never
    shared across contexts. Added as residual: inside one session all sites share a process; an unsandboxed exploit
    also reaches the tokens in the renderer's environment.
  - (g) Breaking deploy changes, all in the CHANGELOG deploy steps: metrics `401` (step 1), example Deployment needs
    the Secret key `metrics` (step 7, added), resource limits (2), Camoufox off (3; a value like `true` now stops the
    start, added), sandbox (4), ports (5), own image needs the policy file (6, added).
  - Low, not changed: `AddressGuard#classifyWebSocketUrl()` is used by tests only (no production caller, since
    WebSockets pass no interceptor) — dead code that may suggest a fence that is not there.
- Renderer tests: 157 pass. The entrypoint signal tests (`entrypoint.test.mjs`, SIGINT / SIGTERM while waiting for
  the display) are timing-flaky on unmodified v1.0.2 as well (one failure in four runs there, one or two per run on
  `adb9e22`, none in the last full run); the entrypoint is not part of the diff. No PHP changed: PHP suite not run.
- `ddd-standards`: `/metrics` uses a static Bearer token compared with `timingSafeEqual` over digests (the Prometheus
  scrape convention, a secret from the Secret store), no own signed link or HMAC format.
- Gate: `ddd-knowledge-check release --since v1.0.2` green (0 new symbols, 628 symbols and 3 links checked, 0
  findings) with every version field at 1.0.3 (`composer.json`, `web/package.json`, `web/i18n-keys.json`,
  `renderer/package.json`, `renderer/package-lock.json` lines 3 and 9, `newTag` in the sessions `kustomization.yaml`,
  `BrowserRendererContract::CONTRACT_VERSION`, the SKILL `metadata.version`; no other field), restored afterwards.
  `knowledge-check.json` gained a consistency exception for `SharedWorker` (the browser's Web API).

## Trigger questions

| Question | Skill picked |
|---|---|
| "After the browser renderer update our Prometheus scrape of port 8081 answers 401 — what changed?" | `ddd-module-agent-browser-specialist` (troubleshooting "metrics scrape answers `401`" → README › "Security fences") |
| "A browser session page on `:8080` or a host that later resolves to 10.x answers `BLOCKED` — bug?" | `ddd-module-agent-browser-specialist` (troubleshooting row, Security fences: ports and rebinding) |
| "Screenshots of a Cloudflare-protected site stopped retrying in Firefox and answer `BOT_CHALLENGE`." | `ddd-module-agent-browser-specialist` (Camoufox off unless `RENDER_CAMOUFOX=1`) |
| "Can we run the renderer's Chrome with its sandbox, and why does the pod crash-loop with `did not start with its sandbox`?" | `ddd-module-agent-browser-specialist` (host checklist, `RENDER_CHROME_SANDBOX`, gVisor) |
| "We build our own renderer image — anything security-relevant to copy?" | `ddd-module-agent-browser-specialist` (SharedWorker / preloading row → `lib/chrome-policy.json`) |
