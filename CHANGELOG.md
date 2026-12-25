# Changelog

## 1.3.2 (2026-12-25)

- **fix(renderer, screenshots): a tall page is captured at the full `viewportWidth` on the stateless route.** Chrome
  runs headed in Xvfb and drew a classic 15 px scrollbar: the page was laid out at `viewportWidth` − 15 for
  `clientWidth` and the window value, the full-page capture laid it out again without the scrollbar and cut the image
  to the narrower document (a 390 px render gave a 375 px PNG, 15 px of content missing on the right). The stateless
  route now hides scrollbars (`Emulation.setScrollbarsHidden`): `clientWidth` = `innerWidth` = `viewportWidth`, the
  value and the image see the same layout, the PNG is `viewportWidth` × density wide. Sessions keep their scrollbars.
  Renderer image only. Host step: deploy the renderer image of this release on the stateless deployment.

## 1.3.1 (2026-12-25)

- **fix(renderer, own pages): an own page over http on a private host loads its own stylesheets, scripts, fonts and
  pictures.** On 1.3.0 such a render answered `OK` with status 200, but Chrome's Local Network Access check refused every
  subresource of the page's own origin (the page is no secure context, its resources lie in a more private address
  space), so the image showed the bare page. Chrome now starts with `--unsafely-treat-insecure-origin-as-secure` for
  the http origins of `RENDER_OWN_PAGE_HOSTS` (`ownPageSecureOriginsOf()`); every other page keeps the check. Renderer
  image only: no PHP change, no setting. Host step: deploy the renderer image of this release on the own-page
  deployment.

## 1.3.0 (2026-12-23)

- **feat(renderer, pages): a window value and the image of one load, and the backend's own pages on non-public hosts.**
  A host's backend renders its own draft preview, reads a measurement the page writes into a window property and gets
  the full-page image of the same load. Additive: no field changes meaning, an older renderer ignores the new fields.
  - Renderer, stateless route: `readWindowValue` (ONE property name: an identifier of at most 64 characters, no dots,
    brackets or code; reserved names refused, 400), `readWindowValueTimeoutMs`, `readWindowValueMaxBytes` (never above
    `RENDER_WINDOW_VALUE_TIMEOUT_MS`, 10 s, ceiling 30 s, and `RENDER_WINDOW_VALUE_MAX_BYTES`, 256 KiB, ceiling 1 MiB).
    The answer carries `windowValue {name, reason, json, bytes, waitedMs}` — reasons `OK`, `WINDOW_VALUE_NOT_SET`,
    `WINDOW_VALUE_TOO_LARGE`, `WINDOW_VALUE_NOT_SERIALIZABLE`, `WINDOW_VALUE_TIMEOUT`; the image comes either way — and
    `viewport {innerWidth, innerHeight, clientWidth, devicePixelRatio}` of the capture (desktop: `innerWidth` is exactly
    the requested width, tested at 1440 and 390 px; density 1 = 1x). `RENDER_SCREENSHOT_MAX_HEIGHT` is capped at 30,000;
    a 10,000 px page fits the default 20,000. `/healthz` features `windowValue` and, while configured, `ownPageHosts`;
    `limits` name `screenshotMaxHeight`, `windowValueTimeoutMs`, `windowValueMaxBytes`.
  - Renderer, own pages: `ownPageToken` opens ONE non-public host when the deployment's `RENDER_OWN_PAGE_HOSTS` names
    it and the token (a `JWTPayload` purpose token `agentbrowser.own-page` of the backend, claim `url` = the request
    URL, ≤ 900 s) verifies with `RENDER_OWN_PAGE_TOKEN_KEY(_FILE)`, the purpose's derived key. The host's addresses are
    pinned at the start of the render (loopback, link-local, metadata — AWS IPv6 `fd00:ec2::254`, Alibaba
    `100.100.100.200` included — and NAT64 never), the main document stays on the host (`REDIRECT_BLOCKED`), Chrome
    only. Refusal `OWN_PAGE_REFUSED` with `refusal`. Entries carry an optional port (`host` = 80 and 443, `host:port` /
    `[ipv6]:port` = that port alone; the token URL's port must match); IP literals compare in their canonical form.
    Own pages run only on `RENDER_ROLE=stateless` behind the egress proxy: with the role `all` / `session` or without
    `RENDER_EGRESS_PROXY_URL` the start stops. The own-page context bypasses the proxy for the granted host on its
    ports alone (Chrome bypass `host:port`), so HTTP and WebSockets to any other host or port go to the proxy, which
    refuses private addresses.
  - PHP: `BrowserRendererService::renderOwnPage(BrowserOwnPageRenderRequest)` → `BrowserPageScreenshot` with
    `windowValueJson`, `windowValueReason`, `viewportInnerWidth`, `devicePixelRatio`, `getWindowValue()`; never cached.
    Setting `AI.Browser.renderer.backendAllowedPrivateHosts` (default `[]`, exact hosts with an optional port, the same
    forms as `RENDER_OWN_PAGE_HOSTS`, `BACKEND_ALLOWED_PRIVATE_HOST_DEFAULT_PORTS`) honoured only there;
    `ownPageTimeoutSeconds` (90). `getStatelessFeatures()` / `hasStatelessFeature()`; `ArgusBrowserPageScreenshot`
    sends `maxPageHeight`, `readWindowValue…` and `ownPageToken` only when set. Contract constants
    `FEATURE_WINDOW_VALUE`, `FEATURE_OWN_PAGE_HOSTS`, the `REASON_WINDOW_VALUE_*` and `REASON_OWN_PAGE_REFUSED`,
    `OWN_PAGE_TOKEN_PURPOSE`, `isValidWindowValueName()`; `BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE`.
    Sessions, page tools, downloads and every URL of a conversation, a tool or a model keep refusing these hosts.
  - **Host steps (only to use own pages):** list the hosts in `AI.Browser.renderer.backendAllowedPrivateHosts` and in
    the stateless renderer's `RENDER_OWN_PAGE_HOSTS` (with the port when it is not 80 / 443); run that renderer with
    `RENDER_ROLE=stateless` and the egress proxy; mount the derived key (renderer/README.md › "Screenshot" › Own pages:
    HMAC-SHA256 of `ddd-jwt-purpose:agentbrowser.own-page` keyed with `APP_SECURITY_JWT_SIGNING_KEY`, computed from the
    environment, never with the key on a command line) as `RENDER_OWN_PAGE_TOKEN_KEY_FILE`; allow the renderer pods'
    egress to the host's address and port in the NetworkPolicy. Deploy the renderer image first, then the PHP release.
    No schema change.

## 1.2.2

- **fix(release): the renderer contract version names the release.** `BrowserRendererContract::CONTRACT_VERSION` still said 1.1.2, so the release checks of 1.2.0 and 1.2.1 refused to publish the npm package and the images (both stand on Packagist only, with contract 1.1.2: they work against renderer 1.1.2). 1.2.2 carries both changes (known hosts of an agent space, the screenshot reminder) with npm package and images. **Hosts:** take 1.2.2 with renderer image 1.2.2.

## 1.2.1

- **fix(pages), behaviour change: `getWebPageAsScreenshot` no longer refuses the next part by default.** While the
  picture budget held less than two parts, a part opened before the model wrote about the previous one was refused
  ("Nothing was rendered: describe part 1 of … first") and blocked the agent. The guard is now the setting
  `AI.Browser.screenshots.requireDescriptionBeforeNextPart` (`config/app/AI/Browser/screenshots.php`), default
  `false`: the part is rendered and its answer ends with a short reminder to describe the earlier part
  (`BrowserPageScreenshotPartsOfTheCurrentTurn::buildDescribeEarlierPartHintText()`; read through
  `BrowserAgentPagesService::isDescriptionRequiredBeforeNextPart()`). The skill `Agent.Web.Pages` no longer says the
  part is refused.
  - **Host step (optional):** to keep the old refusal, add `config/app/AI/Browser/screenshots.php` to the application
    with `'requireDescriptionBeforeNextPart' => true` (or set it in a stage file). No schema change.

## 1.2.0

- **feat(origins): known hosts of an agent space, and bare hosts in tool results.** Saving or opening the business's
  own website asked the operator although it is the space's website and earlier results named it: a result counted
  only when it showed the address in full with the same spelling (`https://example.com`), so a bare `example.com` or
  `www.example.com` in a profile or a page text never made the start page known, and the tool results of a delegated
  sub-agent were not read at all (only its answer).
  - Host hook `BrowserOriginRulesService::findKnownHostsOfAgentSpace(AgentSpace $agentSpace): array` (default none):
    every address of a host it returns runs without the question (default port only).
  - The bare start page of a host a tool result names (`example.com`, `www.example.com`) runs, like one an operator
    message names; a full address a result showed counts with or without `www.`.
  - The tool results of the conversation's delegation children count (`MAX_DELEGATION_LEVELS_READ` 3,
    `MAX_DELEGATION_CHILDREN_READ` 50, under the caller's read rights); a sub-agent's answer (`delegate`,
    `check_delegations`, `message_sub_agent`) is a model's text: its full addresses count as before, a host it merely
    names does not.
  - **Host step (optional):** to name the known hosts of an agent space, add a same-path subclass of
    `DDD\Domain\AI\Services\Browser\BrowserOriginRulesService` in the application and override
    `findKnownHostsOfAgentSpace()` to return the space's website and listing addresses from the application's own
    records (hosts or URLs, e.g. `['https://www.example.com/', 'listings.example.org']`). Return only hosts the space
    itself controls, never a shared platform (a marketplace, a social network, a review or map platform): a known host
    lifts the guard against data sent in an address's path or query for every page of it. Without it nothing changes
    but the two result rules above. No schema change.

## 1.1.2

- **fix(rights), security: who reads every browser row is ddd-agents' reader of every agent row.** The row rights of
  `DBBrowserSession`, `DBBrowserSessionEvent`, `DBBrowserDownload`, `DBBrowserDownloadPage` and
  `DBBrowserDownloadFile` (read, and through them update and delete) let every account with an admin role
  (`roles->isAdmin()`: any role flagged as admin, e.g. a partner's or reseller's own admin role) read the rows of every
  account. They now ask `BrowserAccessService::isAccountReaderOfAllBrowserRows()`: beside ddd-agents its
  `AgentAccountRightsService::isAccountReaderOfAllAgentRows()` (a host's override of that predicate now covers the
  browser rows), without ddd-agents `Account::isAdminWithAccessToAllResources()` (SUPERADMIN, or ADMIN); any other
  account reads only its own rows. The admin screens (sessions, downloads) read under these rights. **Host check:** an
  account that reads every agent row reads every browser row, and no other account does; a scoped admin that read
  other accounts' browser sessions or downloads before now sees its own only. No schema change, no new requirement
  (the predicate exists in every ddd-agents the browser allows).

## 1.1.1

- **fix(renderer): a renderer that exits while its OOM score is set is no error.** Under runc a non-root renderer got
  `EACCES` on the `oom_score_adj` of a renderer that was exiting (its `/proc` files show as owned by root), typically
  the start check's probe page, and logged `renderer OOM score not applied` at `error` once at start. EACCES / EPERM now
  count as gone when the process's `status` is missing, its `State:` is `Z` or `X`, or it is no longer a renderer of
  the tree. `/healthz` `rendererOomScore.state` turns `failing` only when the same live renderer failed in two rounds
  in a row (5 s apart); a single failed round keeps the state and fills `errors`. The change to `failing` is logged at
  `warn` (was `error`). No host step.

## 1.1.0

**Hardening of the renderer (1.1.0 of the multi-tenant plan).** The wire stays compatible; every new fence below is
on by default except the egress proxy (opt-in) and the multi-tenant start checks (a later release).

**Host steps:**

- **Tokens as files (recommended; required with the egress proxy):** mount the Secret and set
  `RENDER_TOKENS_<CLASS>_FILE`, `RENDER_PEER_TOKEN_FILE`, `RENDER_METRICS_TOKEN_FILE` instead of the variables
  (`deploy/k8s/sessions/deployment.yaml`). A variable and its file for the same token stop the start. A secret set as a
  variable stays readable in `/proc/<pid>/environ` of the renderer for its whole life (deleting it from `process.env`
  does not clear that): the start logs a warning naming each such variable, and with `RENDER_EGRESS_PROXY_URL` set it
  refuses to start. The base `deploy/k8s/sessions/deployment.yaml` now does this itself: it sets the three `_FILE`
  variables and mounts the Secret `browser-renderer-tokens` with the keys `prod`, `peer` and `metrics` (mode 0440,
  `fsGroup` 1000). An overlay that still adds `RENDER_TOKENS_PROD`, `RENDER_PEER_TOKEN` or `RENDER_METRICS_TOKEN`
  (a `secretKeyRef` patch) must drop it, else the variable and its file are both set and the start stops; a further
  caller class goes into the Secret and gets its own `RENDER_TOKENS_<CLASS>_FILE` and volume item.
- **Renderer caps:** every renderer now runs with a V8 heap cap of 2 GiB and a WebAssembly memory cap of 1 GiB
  (`RENDER_RENDERER_HEAP_BYTES`, `RENDER_RENDERER_WASM_BYTES`; an invalid value stops the start). A page above them
  crashes its own renderer (its tab or render fails) instead of the pod; lower them for small pods.
- **X display cookie:** the image writes a random MIT-MAGIC-COOKIE and starts Xvfb with `-auth` (no `-ac`); an own
  image that replaces `docker-entrypoint.sh` needs `xauth` and the same step.
- **Egress proxy (opt-in):** deploy `egress-proxy/deploy/k8s/` (image
  `ghcr.io/ddd-framework/ddd-agent-browser-egress-proxy:<version>`, Secret `browser-egress-proxy-keys` with `key`
  (≥ 32 bytes) and `control-token` (≥ 16 bytes), `EGRESS_PROXY_BLOCKED_CIDRS` = the cluster's pod and service ranges
  and the ingress addresses), set the four `RENDER_EGRESS_PROXY_*` on the session pods (key and control token as
  files) and replace `network-policy.yaml` by `network-policy-egress-proxy.yaml`. Through the proxy a plain `ws://`
  socket is refused (`wss://` works), and `RENDER_CAMOUFOX=1` stops the start (Camoufox cannot use a per-context
  proxy). The start fails unless the proxy's self-test passes. Start aborts to expect:
  - the renderer: Node older than **24.5.0** (the image's Node 24 is newer; an own image must be too: `engines`
    `>=24.5.0`); `RENDER_EGRESS_PROXY_KEY` or `RENDER_EGRESS_PROXY_CONTROL_TOKEN` (or any caller, peer or metrics
    token) set as a variable instead of `_FILE`; the self-test of the renderer's own fetches failing (they must reach
    the proxy's self-test host over the proxy's address, and loopback must get the proxy's 403); a proxy whose
    `EGRESS_PROXY_MAX_CREDENTIAL_SECONDS` is shorter than the session's maximum age (`RENDER_SESSION_MAX_SECONDS`)
    + 300 s (the self-test's credential is that long: a 407 names the mismatch);
  - the proxy: a pod address or `KUBERNETES_SERVICE_HOST` outside every blocked range: name the pod and Service CIDRs
    in `EGRESS_PROXY_BLOCKED_CIDRS` when they are not RFC 1918 / 100.64/10 (an IPv6 pod network always).
  - The headless control Service now publishes not-ready replicas (`publishNotReadyAddresses: true`): re-apply it.
- **New blocked ranges** in the proxy, the renderer's guard and both NetworkPolicies: `168.63.129.16/32` (Azure
  WireServer), and in the proxy and guard also `fec0::/10`, `2001::/23` (Teredo and the IETF protocol block),
  `::ffff:0:0:0/96` (IPv4-translated); `.svc` names are refused before any lookup, and the proxy resolves every host as
  an absolute name (no search domains). A host's own NetworkPolicy copy takes the same `except` entries.
- **`RENDER_CHROME_SANDBOX=1` under gVisor:** the check now also needs every renderer in pid, net and user namespaces
  of its own, read from `/proc/<pid>/ns/*`. On a gVisor dev cluster with 1.0.4 the links were readable for every
  Chrome process (their values are small counters such as `pid:[8]`, compared only for equality) and the state was
  `on`; try the release on a dev deployment first and read `/healthz` `chromeSandboxState`; run the B0 spike there
  (`docs/b0-spike-runbook.md`) before production. A pod that reports `mismatch` or `unknown` with a namespace or
  read reason goes back to `RENDER_CHROME_SANDBOX=0`.
- **Memory:** an idle gVisor pod measured 949–953 MiB; plan the limits for that base.

**Changes:**

- **feat(security): renderer sandbox check with namespaces and forbidden switches.** `on` needs no `--no-sandbox`,
  `--renderer-cmd-prefix`, `--no-zygote` or `--single-process` on any Chrome process, and every renderer under its own
  seccomp filter AND in pid, net and user namespaces other than the browser's (an unreadable link counts as shared).
  With `=1`, a violation found by the 30 s re-read kills the offending processes, closes every session (cause
  `sandboxLost`) and ends the process. `isReady` requires the state `on` while the sandbox is required.
- **fix(renderer): a process that cannot be read is no exit** (also in 1.0.4). Only ENOENT / ESRCH remove a process
  from the check; any other read error (an unreadable `status` or `cmdline`, the browser process included) makes the
  start check `unknown` (never `on`) and is a violation of the 30 s re-read. Before, an unreadable renderer without
  its sandbox dropped out of the check and the state stayed `on`.
- **fix(renderer): one normalised switch list** for the start check and the re-read: switches are read as Chrome
  reads them (`--no-sandbox=1`, `-no-sandbox` count; a utility process with one was judged `on` before), and
  `--disable-gpu-sandbox`, `--utility-cmd-prefix`, `--gpu-launcher`, `--allow-sandbox-debugging` are forbidden too.
- **feat(egress): browser-egress-proxy** (`egress-proxy/`, Go, standard library only): per-context credentials
  (`v1.<tenant>.<contextId>.<expiresAt>`, HMAC-SHA256 from a derived key), one credential per client connection,
  upstream pools per context, every resolved address checked and the connect pinned, CONNECT only to 443 and plain
  http only to 80, uniform refusals (`403 egress refused` on a timing quantum, `429` for budgets), revocation over the
  control port, a self-test host, metrics per tenant. Image built by the release workflow; CI runs `go vet` and
  `go test -race`.
- **feat(egress): the renderer through the proxy.** Each session and render context gets its own credential (revoked
  on close), Chrome runs with the proxy and `<-loopback>`, the renderer's own transfers use a credential per caller
  class (`http.Agent` with `proxyEnv`), server login challenges are never answered with the proxy credential, the
  guard accepts answers only from the proxy's address, and the start runs the self-test (`/healthz` `egressProxy`).
- **fix(egress):** the renderer's own fetches check that their connection ended at the proxy's address and port
  (else `FETCH_FAILED`, cause `EGRESS_BYPASS`, nothing read), and the start self-test covers that Node path too (a
  Node that ignores `proxyEnv` connected around the proxy without an error); a renewed fetch credential replaces the
  agents instead of destroying them (running downloads were cut about every 55 minutes); revocations that did not
  reach every replica are sent again every 30 s until they did or expired. In the proxy: plain http to an IPv6
  literal dials `[addr]:80` (its last group was read as the port), a connection closed for a second credential leaves
  the revocation registry, the new ranges and the start check of the cluster addresses (above). The renderer reads the
  shared key and control token byte for byte as the proxy does (only a trailing CR / LF dropped; before, it decoded
  them as UTF-8 and trimmed blanks, so a binary key or a trailing blank gave the two sides different keys and every
  credential a 407).
- **feat(limits):** tabs and contexts are reserved synchronously before they open (a popup storm never exceeds
  `RENDER_SESSION_MAX_TABS`; refused popups are closed); an action over its deadline closes its tab (`tabClosed`,
  `tabOpened`) and a second timeout within 60 s closes the session (`sessionClosed`, cause `actionTimeout`); renderer
  heap and Wasm caps; renderers get `oom_score_adj` 1000 (`/healthz` `rendererOomScore`); the downloads directory is
  checked 0700 and owned by the renderer (Playwright keeps one browser-wide downloads path, so there is no directory
  per context).
- **feat(security):** Chrome's environment holds only `PATH`, `HOME`, `DISPLAY`, `XAUTHORITY`, `LANG`, `TZ`; Xvfb
  starts with `env -i` and only `PATH`, `HOME`, `LANG`, `TZ`; secrets from files, and every secret variable dropped
  from `process.env` once read (no child inherits it; `/proc/<pid>/environ` of the renderer keeps what it started
  with); Xvfb with an xauth cookie.
- **Residual risks (documented):** the mounted secret files (0440) are readable by every process of the renderer's
  uid, Chrome's included: with the sandbox off (the default) a renderer exploit can read the proxy's base key and sign
  credentials for any context, so the per-context separation holds against pages, not against an exploit. A proxy
  replica that starts after a revocation never learns it: the credential stays valid there until its expiry (it lives
  only in the closed context's network stack).
- **test:** container suite with real Chrome under runc behind the proxy (`npm run test:container`; the X socket check
  first proves the renderer's root readable and counts only ENOENT as absent; Xvfb's environment is checked), the B0 spike
  script for a gVisor dev cluster (`test/cluster/b0-spike.mjs`, `docs/b0-spike-runbook.md`), CI jobs for the renderer
  unit tests and the proxy.
- **docs:** the 1.0.4 text on gVisor and `--oci-seccomp` now states the condition instead of a version claim (below).

## 1.0.4

**fix(security): the Chrome sandbox is really on with `RENDER_CHROME_SANDBOX=1`, and health and metric report the
processes.** With 1.0.3, `RENDER_CHROME_SANDBOX=1` did not sandbox Chrome: the renderer left `--no-sandbox` out of
its own switches but launched without `chromiumSandbox: true`, so Playwright added `--no-sandbox` itself, and the main
process, the zygote and the utility children ran with `--no-sandbox` and `Seccomp: 0`, while the log, `/healthz`
`chromeSandbox` and `renderer_chrome_sandbox` said on (they reported the setting). The wire stays compatible.

**Host step before the upgrade, for every host that sets `RENDER_CHROME_SANDBOX=1` (or the older
`RENDER_CHROME_NO_SANDBOX=0`):** with 1.0.3 the setting changed nothing; with 1.0.4 it is enforced, and a pod whose
Chrome cannot run sandboxed now ends its start (exit 1) and crash-loops. Hosts on the default `0` change nothing.
Before rolling 1.0.4 out with `1`, run it on a dev deployment and check `/healthz` `chromeSandboxState` is `on`; if not,
set `RENDER_CHROME_SANDBOX=0` until the runtime allows the sandbox. Under gVisor the pod's seccomp profile matters
only where runsc applies it inside the sandbox (runsc `--oci-seccomp`): then Kubernetes' RuntimeDefault refuses the
user namespaces Chrome's sandbox needs, gVisor names no `Seccomp_filters`, and Chrome's own filter cannot be told apart
from the profile's (state `mismatch`, the reason names this); turn `--oci-seccomp` off or give the gVisor pod
`seccompProfile: Unconfined` (renderer/README.md › "Security fences", `deploy/k8s/sessions/deployment.yaml`). (Text
corrected in 1.1.0: it first claimed `--oci-seccomp` is on by default in current runsc releases; a dev cluster under
gVisor with RuntimeDefault started with the sandbox `on`.)

- **Launch:** the one Chrome launch (`launchChrome()`, shared by the stateless and the session roles) passes
  `chromiumSandbox` from the setting (`chromeLaunchOptions()`), no `ignoreDefaultArgs`; the local test harness too.
- **The state is read from the processes** after every launch (`lib/chrome-sandbox-state.mjs`): the browser process and
  its descendants in `/proc`; `on` only with no `--no-sandbox` on any Chrome process and every renderer under a
  seccomp-bpf filter of its own (`Seccomp: 2` with more `Seccomp_filters` than the browser process: under a container
  runtime's seccomp profile every process shows `Seccomp: 2`), else `off`, `mismatch` or `unknown`. With
  `RENDER_CHROME_SANDBOX=1` any state other than `on` ends the start (exit 1) with the reasons, like a launch failure.
- **Processes started later** are read again every 30 s while the state is `on`: a `--no-sandbox`, a renderer without
  its own filter in two reads in a row or an unreadable `/proc` turns the state to `mismatch`, logs
  `chrome runs a process without its sandbox` and, with `RENDER_CHROME_SANDBOX=1`, ends the process (exit 1).
- **Reported:** `/healthz` `chromeSandbox` is true only for `on`, new `chromeSandboxState` and `chromeSandboxRequired`
  (authenticated callers only); `renderer_chrome_sandbox` is 1 only for `on`; the log names the state read
  (`chrome ready` `sandbox`, `sandboxRequired`), the `listening` line names the setting as `chromeSandboxRequired`.
- **Memory under gVisor:** an idle session pod uses about 920 MiB under gVisor against about 330 MiB under runc; plan
  the limits for that (renderer/README.md › "Image and runtime", `deploy/k8s/sessions/deployment.yaml`).

## 1.0.3

**Security fix of the renderer** (one renderer serves every account of a host, so each item crossed accounts). The
wire stays compatible: the PHP client is unchanged, a renderer of this release serves the PHP of 1.0.x and the other
way round (renderer/README.md › "Security fences").

- **Ports and loopback:** the address guard refuses every port other than 80 and 443 (what the NetworkPolicy lets
  out) for navigations, subresources and redirect hops, on the tab's CDP layer and in the context route layer, and
  every loopback, link-local and private address in any spelling (`127.1`, `2130706433`, `[::127.0.0.1]` newly
  covered by `::/96`). A NetworkPolicy never applies to loopback inside the pod, and it let 8081 reach the peer pods.
- **DNS rebinding:** the verdict on a host holds 30 s, then it is resolved again; the address each answer came from
  is checked again (`AddressGuard#checkConnectedEndpoint()`): from a non-public address the host is blocked for the
  session or render, a document from it is replaced by `about:blank`, a navigation answers `BLOCKED`, a screenshot
  fails `BLOCKED`. WebSockets pass no interceptor (CDP Fetch does not pause them; Patchright's `routeWebSocket` stalls
  every socket without calling its handler, so it is not used): the NetworkPolicy fences them, and both renderer ports
  now cut every WebSocket upgrade.
- **`/metrics`** (peer port) needs `Authorization: Bearer <RENDER_METRICS_TOKEN>`; without the variable only a request
  from inside the pod (loopback) reads it. **`/healthz`** leaves out `sessions` and `caps` (caller class names) for a
  caller without a valid `X-Render-Token`; the deploy check reads none of them.
- **Camoufox fallback off by default** (`RENDER_CAMOUFOX=1` switches it on; any value other than `1` / `0` stops the
  start): Firefox has no CDP, so its redirect hops and answer addresses are judged only after the request was sent —
  the checks could not move before the request. Bot-challenged screenshots now answer `BOT_CHALLENGE` without a second
  try unless the host opts in. Its route layer now refuses other pages' requests and checks the server address too.
- **Click downloads:** the size watch is bound to its own download (the GUID Chrome names the file and its progress
  by); the fallback that claimed the first new file of the downloads directory by time is gone. Without the path the
  browser library keeps, a download is refused `SIZE_UNWATCHABLE`.
- **Stateless screenshots:** `url` must be `http` or `https` (else 400); a render gets a context route layer (requests
  of any other page refused, every first URL checked again) and a popup guard (other pages closed at once).
- **Chrome sandbox as a setting:** `RENDER_CHROME_SANDBOX` `0` (default, today's behaviour) or `1`. Without the sandbox
  one renderer exploit reaches every session in the pod; with `1` Chrome starts without `--no-sandbox`, and a Chrome
  that cannot start sandboxed ends the start with the cause — never a silent fallback. Site isolation stays off with
  either value (the guard's per-page CDP layer would miss a cross-site frame's early redirect hops; sessions are
  separate browser contexts either way). The state is logged at the start (a warning while off), in `/healthz`
  `chromeSandbox` (authenticated) and in `renderer_chrome_sandbox`. The older `RENDER_CHROME_NO_SANDBOX=0` still means
  on. Camoufox keeps Firefox's own content sandbox.
- **Shared workers and speculation-rules preloading off:** both send requests no guard layer sees (a shared worker is
  its own target; prefetch and prerender run in the browser process) — measured: a page reached loopback on any port
  through either. Chrome starts with `--disable-shared-workers` (pages see no `SharedWorker`), and the image installs
  the managed Chrome policy `renderer/lib/chrome-policy.json` (`NetworkPredictionOptions: 2`) at
  `/etc/opt/chrome/policies/managed/`. The guard also refuses the IPv6 prefixes that embed any IPv4 address
  (`64:ff9b:1::/48`, `2002::/16`, besides `64:ff9b::/96`).
- **Resources:** the example session Deployment sets requests 1 CPU / 4 GiB, limits 2 CPU / 6 GiB and a `/tmp`
  `sizeLimit` of 2 GiB; the README names about 3 CPU / 4.6 GiB for a stateless pod.

Deploy steps:

1. Add the key `metrics` to the Secret `browser-renderer-tokens` (a random token) — the example Deployment reads it as
   `RENDER_METRICS_TOKEN` — and give the scrape job `authorization: {type: Bearer, credentials: …}`; without the token
   the scrape answers `401`. `/healthz` probes need nothing.
2. Set `resources` and the `/tmp` `sizeLimit` (the example values, measured against the own load); `/dev/shm` counts
   against the memory limit.
3. Camoufox: nothing to do to keep it off. A host that wants the bot-challenge fallback sets `RENDER_CAMOUFOX=1` on the
   stateless deployment and accepts that its redirect hops are judged only after they were sent. A value other than
   `1` / `0` (before: anything but `0` meant on, e.g. `true`) now stops the start: remove it or set `1`.
4. Chrome sandbox: nothing to do to keep today's behaviour. To switch it on, run the pods under gVisor
   (`runtimeClassName`) with `RENDER_CHROME_SANDBOX=1`, on a dev deployment first; a pod that cannot start sandboxed
   crash-loops with the cause in its log.
5. Pages on other ports than 80 / 443 now answer `BLOCKED` (the NetworkPolicy refused them already in the example
   deployment).
6. A host that builds its own renderer image copies `renderer/lib/chrome-policy.json` to
   `/etc/opt/chrome/policies/managed/` as the Dockerfile does; without it speculation rules reach loopback. A cluster
   whose pod or service range lies outside RFC 1918 adds it to `RENDER_BLOCKED_ADDRESSES` and the NetworkPolicy's
   `except` list.
7. The example Deployment reads the Secret key `metrics` without `optional`: a host that applies it without adding the
   key gets pods that do not start (`CreateContainerConfigError`).

## 1.0.2

- `browserListPictures`: a line named by hover text (`via hidden`) now shows the picture's alt as well (before, only
  lines `via` alt, file or none did), so the rule "sure only when the list shows the same name as visible text or alt"
  can be met; same one-line folding and 80-character cap. When the hover text or the file name names the same person
  as the alt, the line carries `alt confirms` after `via` (`AgentWebPicturesMCPPackage::ALT_CONFIRMS_MARKER`,
  `isNameConfirmedByAlt()`): case, diacritics (Latin, Greek and Cyrillic accents only) and separators ignored, the
  words of the name one after the other within one part of the alt (only an initial may stand between them, so
  `Jane Smith meets John Doe` confirms no `Jane Doe`); conservative (an alt with `and`, `&`, `with` … confirms nothing, a one-word name must be the whole first
  part). `LIST_GUIDANCE` and the skill `Agent.Web.Downloads`: such a pairing counts as sure and the answer says the
  name is confirmed by the alt text, in the conversation's language; a sheet still confirms no name.

## 1.0.1

- `browserListPictures`: a name only from hover text or only from a file name counts as sure only when the list shows
  the same name as visible text or alt of that picture; otherwise it stays unsure and every answer about it says where
  the name comes from. An unchecked `?` line stays unsure, and a sheet or crop confirms no such name
  (`AgentWebPicturesMCPPackage::LIST_GUIDANCE`, skill `Agent.Web.Downloads`). A picture without any text carries its
  file name as the field `file name:` (like `hidden:` for hover text) instead of only in the tail; an inline `data:`
  picture has none and keeps `inline` in the tail.
- Saved files: a stored picture whose type differs from its address's extension (a CDN serving WebP for a `.jpg`
  address) names it in its line: `saved as WebP (.webp; the address says .jpg)`; a `saveWebFile` file, which keeps its
  address's name, reads `saved as WebP, named .jpg (the address says .jpg)`. The skill `Agent.Web.Downloads` says
  to keep the delivered format unless the owner asked for a format, and to convert in one step in the shell, never by
  fetching again.

## 1.0.0

**BREAKING: major release 1.0.0.** The env variables the package reads have new names; old names are not read beside
them (no alias, no fallback). The renames ship in `renames.json` (kind `envVar`); `vendor/bin/ddd-renames` finds and
rewrites them in an application. Requires mgamadeus/ddd 4.0, mgamadeus/ddd-argus 2.0 and, for the agent tools,
mgamadeus/ddd-agents 1.0.

| Old | New |
|---|---|
| `AGENT_BROWSER_RENDERER_ENDPOINT` | `AI_BROWSER_RENDERER_URL` |
| `AGENT_BROWSER_RENDERER_SESSION_ENDPOINT` | `AI_BROWSER_RENDERER_SESSION_URL` |
| `AGENT_BROWSER_RENDERER_TOKEN` | `AI_BROWSER_RENDERER_TOKEN` |
| `AGENT_BROWSER_RENDERER_EXTRA_HEADERS` | `AI_BROWSER_RENDERER_EXTRA_HEADERS` |

The renderer image needs no change: a 1.x release accepts a renderer of contract 0.x from
`MINIMUM_CONTRACT_VERSION` on as well as its own 1.x image (`BrowserRendererContract::isCompatibleContractVersion()`: a
major from the minimum's up to the own, a newer major refused).

The config keys that name them (`endpointEnv`, `sessionEndpointEnv`, `tokenEnv`, `extraHeadersEnv` of
`AI.Browser.renderer`) keep their names; their defaults are the new names. A host that names its own variables there
keeps them.

Host steps:

1. Take Core 4.0 first (its changelog and `references/ddd-4.0-migration.md`), with ddd-argus 2.0 and ddd-agents 1.0.
2. Rename the variables in `.env`, `.env.local`, CI and container values and the secret-manager entries after the
   table; `vendor/bin/ddd-renames` lists every hit in the repository, `--apply` writes them; the cluster and the secret
   manager are renamed by hand.
3. The renderer service keeps its own variables (`RENDER_*`, `RENDER_TOKENS_<CLASS>`); its image needs no change for
   the rename. The application's PHP side and its env move together.

## 0.13.0

Renderer and PHP: a new renderer image is needed (feature `pictureContext`). PHP offers the new tool only when the
renderer names the feature; a place id, `marks` or a picture list against an older renderer is refused with
"renderer too old" before any call.

- feat(agents): `browserListPictures` (package `AgentWebPicturesMCPPackage`, `agent.web.downloads.pictures`, bind it
  to `Agent.Web.Downloads`): the pictures of the session's page with the text that belongs to each, for work that
  saves pictures under a record's name (team photos, products, gallery captions).
  - One line per place: `a5`, the same file in another place `a5#2`, copies of a carousel one line `3×`; size,
    heading, `caption:`, text, price and `was` (struck price), `legend:` (a marker ① resolved in its legend),
    `before:`/`after:` for a bare picture, `hidden:` (hover text, ≤ 80 characters, unconfirmed), `stack with` (other
    layers of a hover swap), file name; with `details` link, mail and phone. Lines grouped by section heading; `no
    picture` lines for cards like the others without a picture. All page text in one untrusted passage.
  - `via` per line (card, caption, legend, before, after, order, hidden, alt, file) and `?` when the pairing may be
    wrong; the header counts what was not read (below `minSize`, hidden or collapsed parts, iframes, a page that grew
    while loading, a covering layer).
  - `kinds` image|background|svg (default image, background), `match` (PCRE in PHP over path, alt, region and the
    picture's text and id/class words; the renderer never runs a pattern of the model), `regions`, `ref`, `minSize`
    (default 48, the larger of shown and natural size), `limit` (30, at most 60), `cursor`, `urls` name|relative|full|none.
  - `picture` none (default) | sheet | crop | page with `ids` (default the shown lines): a second renderer call draws
    one JPEG with the id on each picture, handed to the model in pieces of 1,500 px; never for a model that sees no
    images (`AIConversation::findEffectiveModelHasVision()`).
  - Outcome `web.picturesListed` (`BrowserDownloadOutcomesService::buildOutcomeOfPictureList()`).
- feat(agents): `browserSaveAssets` takes place ids of `browserListPictures` (`a5#2`) and `names`, a list parallel to
  `ids`: each file is named after the record (`jane-doe.jpg`, no id prefix), a second file of the same name gets `-2`.
  The renderer checks the place's live address against the listed file; a swapped picture is saved from the listed
  file (buffer, else a guarded fetch, largest srcset first), else skipped `MOVED`.
- feat(agents): `browserScreenshot` `marks`: picture ids or refs framed and labelled, 640 px wide (viewport or a
  fullPagePart).
- Shared filter DTO `PageAssetsFilterRequestDto` (`browserListAssets` and `browserListPictures`);
  `BrowserPageAssetsFilter` reads a picture's context; `BrowserPageAsset` carries `context`
  (`BrowserPageAssetContext`), `via`, `isWeak`, `layers`, `layerIds`, `isOffScreen`, `uses`, `top`, `attributeWords`;
  `BrowserSessionAnswer::$pagePictures` (`BrowserPagePictures`, its cards without a picture as the set
  `BrowserPageAssetContexts`), `$markedPicture` (`BrowserMarkedPicture`); the lines of a list as
  `BrowserPictureLines` of `BrowserPictureLine` (a picture or a card);
  `$markedIds`, `$unmarkedIds`; `BrowserAgentSessionsService::hasRendererFeature()`; contract constants
  `SESSION_ACTION_PICTURES`, `SESSION_ACTION_MARK_PICTURES`, `FEATURE_PICTURE_CONTEXT`, `PICTURE_KINDS`,
  `PICTURE_MODES`, `PICTURE_ID_PATTERN`, `MAX_MARKED_PICTURES`, `REASON_NOT_LISTED`, `SKIP_REASON_MOVED`.
- Renderer: actions `pictures` and `markPictures` (deadlines `RENDER_DEADLINE_PICTURES_MS`,
  `RENDER_DEADLINE_MARK_PICTURES_MS`, 60 s; read budget `RENDER_PICTURES_BUDGET_MS`, 45 s), `screenshot` `marks`,
  `saveAssets` place ids with the address check; the lazy-load scroll finds a scrolling body or wrapper and scrolls
  without smooth scrolling. Drawing happens in a blank page of its own. `npm run test:local` runs the reader against
  generic fixture pages in a local Chrome.
- feat(evals): `checkEvalPicturePageDrift` (package `BrowserEvalHarnessMCPPackage`, `agent.web.evalHarness`, bound to
  no skill): the drift check of an evaluation case over a live page for ddd-agents' `drift` block. It lists the page's
  pictures in a session of its own (kinds and `minSize` as `browserListPictures`) and answers
  `{drifted, detail, pictureCount, contentHash}`: drifted when the number of places or the content hash (sha256 of the
  sorted distinct file names, 16 hex characters, `buildContentHash()`) differs from the gold's. Refuses a call that is
  no harness call. Reaches the harness through `BrowserEvalHarnessPackagesProviderService` (ddd-agents'
  `AgentEvalHarnessPackagesProvider`, registered only beside a ddd-agents that has it:
  `AgentBrowserModule::EVAL_HARNESS_PACKAGES_PROVIDER_CLASS`) while the renderer names `pictureContext`.
- Skills: `Agent.Web.Downloads` names `browserListPictures` (check `?` lines with a sheet, hover text is unconfirmed,
  save with `names`); `Agent.Web.Browser` names it and the screenshot `marks`.

## 0.12.0

PHP only (the renderer is unchanged).

- feat(agents): `browserListAssets` answers a small list instead of a long one; the answer is re-sent with every later
  model call, so its size counts on every step after it.
  - `match`: a case-insensitive regex over the address path with its file name (also of the largest `srcset`
    candidate), the alt text and the region; plain text when it does not compile; a pattern with `|` or `\` that does
    not compile is refused with the compiler's message. `regions`: header, nav, footer, aside, main, top, page
    (`BrowserRendererContract::ASSET_REGIONS`). Both are applied in PHP (`BrowserPageAssetsFilter`) over every renderer
    page of the asked kinds (at most 5 pages of 200, 30 s), paged over the matches with the same `cursor`; the default
    `limit` with a filter is 20 (else 50 as before). The header keeps the page's totals per kind.
  - `urls`: `relative` (default) shows an address on the page's own origin as its path and cuts queries over 16 and
    paths over 90 characters (the file name stays); `full` as before; `none` ids only. A data URI shows its type only,
    never its payload. An asset that is not buffered keeps its whole address (it is saved with `saveWebFile`).
  - Leaner lines: id, kind, region, natural size (else the shown one), short type (`png`, `svg`, `jpg`, `webp`, …; none
    for an inline SVG), alt text (one line, 60 characters), `not buffered`, address. Bytes, the shown size beside the
    natural one and the snapshot ref are left out (the id saves the asset).
  - The asset lines sit in ONE untrusted passage instead of one per alt text: addresses are screened as well.
  - `BrowserRendererContract::MAX_ASSET_PAGE_SIZE` (200) names the renderer's page maximum; `AgentWebAssetsMCPPackage::buildAssetListText()`
    and `buildAssetLine()` take the address mode (default `full`) and the filter note.
  - The guidance beside the list is shorter: save by id, never by a shown path; not buffered → `saveWebFile`.
  - Skill `Agent.Web.Downloads`: always narrow the list; for a logo `kinds: [image, svg, icon]` with `match: "logo"`,
    then `"logo|<name>"`; `regions` only to narrow a long answer (icons have no region).
- An address with a backslash or a control character is shown whole in `urls: relative` (PHP and a browser could
  read its host differently).

## 0.11.0

PHP only (the renderer is unchanged since 0.10.6; its image tag follows the version).

- **Breaking (hosts):** the ddd-agents floor is now 0.46.0 (Composer `conflict` `<0.46.0`, before `<0.16.0`): the web
  tools report their outcomes through ddd-agents 0.46. A host updates ddd-agents in the same step.
- feat(agents): the conversation view of ddd-agents sees what the browser tools did and
  stored. Needs ddd-agents 0.46.0 (`ToolCallOutcome`, `AgentToolCallProvenance::reportOutcome()` /
  `startPhase()`, the tagged `AgentConversationFilesRecorder`); the model's text of every tool is unchanged.
  - Outcomes (`BrowserDownloadOutcomesService`, through `reportOutcome()`): `web.pageSaved`, `web.siteSaved`,
    `web.filesSaved`, `web.assetsSaved`, `web.snapshotSaved`, `web.logoSaved` / `web.logoCandidatesListed`,
    `web.clickDownloadSaved`, `web.assetsExported`, `web.assetsListed`, `web.downloadChecked`: target URL, counts
    `files` / `pages` / `assets` / `candidates`, one issue per page or file not stored (`NOT_FOUND`, `BLOCKED`,
    `TOO_LARGE`, `TIMEOUT`, `REFUSED`, `NOT_SAVED`; addresses as host and path), the note `web.redirected`
    (`target`) when the first page ended elsewhere, `web.runsInBackground` (`job`) for a detached job, the stored
    files with drive node, and the attempt key `logo@<host>` on a logo search (`browserFindLogo`, `browserExportAssets`
    with `logo`). Status DONE / PARTIAL / NOTHING / FAILED / STOPPED from the job.
  - Phases for the live strip: `capture` (window, followed by `backgroundJob`) around the page and site run in the
    call, `download` around the file run of `saveWebFile`.
  - Stored files go into the conversation's file list once each
    (`BrowserDownloadConversationFilesService`, `BrowserDownloadFileOrigins::$isRecordedInConversation`, JSON, no
    DDL): at the end of the call under the call (`BrowserDownloadsService::recordFilesOfCall()`), after each worker
    slice of a detached job under its background job (before the job may end); `browserExportAssets` records its files
    under the call. A status check (`getWebDownload`) records nothing. Fail-open. Before the host ran ddd-agents'
    additive DDL of the file changes the files are recorded without source address, background job and role.
  - `AgentWebSavesMCPPackage::buildDownloadResponse()` takes the optional `$callProvenance`, `$toolName`,
    `$browserDownloadsService` and `$recordsFilesOfCall`; `BrowserDownloadsService::buildOutcomeOfDownload()` is new.

## 0.10.10

- feat(logo): a choice the operator makes later is saved with `saveWebFile` and the candidate's address from the list
  when the browser session has ended (`AgentWebLogoMCPPackage::LATER_CHOICE_GUIDANCE`, `Agent.Web.Downloads`): no new
  navigation and ranking. A number the operator chose needs no `viewImages` before the answer.

## 0.10.9

- feat(logo): `browserFindLogo` `saveIfClear: true` (bulk tasks): a clear best candidate
  is saved by the same call, without storing or showing the contact sheet; otherwise the list as before. Clear:
  the renderer's `clear` (score ≥ 50, ≥ 15 points ahead, no generic icon or GIF) or the site's header logo
  (`homeLink`/`topLogo`) as SVG with confidence ≥ 0.5 (`BrowserLogoCandidates::findDirectSaveCandidate()`). The renderer
  still builds the sheet for the ranking (skipping it needs a renderer change). `Agent.Web.Downloads`: bulk web work
  in the agent's own turn, never in sub-agents; a clear logo is taken without `viewImages`; doubts named in the
  summary; own intermediate files deleted once nothing depends on them.

## 0.10.8

PHP only (renderer unchanged; the image 0.10.8 equals 0.10.6).

- feat(storage): beside ddd-agents with the storage port, the web download folder states its place for
  `describeStorage` (`BrowserStorageFactsProviderService`: `<web root>/<domain>/` from `AI.Browser.downloads.rootFolder`,
  living as the own drive keeps that folder, `lifetimeFromDrivePath`), and every download answer's platform note names
  the folder and its lifetime (`BrowserDownloadAnswersService::buildStoredUnderLine()`: `Stored under .agent/web/acme.de/:
  lives 30 days after its last change, …`; nothing beside an older ddd-agents).
- docs(skill): `Agent.Web.Downloads` names where files land and how long they stay, and the route for work over many
  items (one logo or file per item with `browserFindLogo` / `browserListAssets` + `browserSaveAssets`, never a page or a
  site for it; what must stay into its record or a lasting folder; `describeStorage` first when offered).

## 0.10.7

PHP only (renderer unchanged; the image 0.10.7 equals 0.10.6). Keep at least one consumer of the agent_browser_downloads transport running.

- fix(downloads): `saveWebPage` and `saveWebSite` no longer hold the tool call for a page capture. Before, the call
  worked on its job itself for the detach window and a capture started inside it ran to its end (PHP waits up to
  `BrowserRendererService::CAPTURE_TIMEOUT_SECONDS`, 190 s) before the rest became a background job: one call held a
  turn up to ~220 s. Now a page or site job by address whose call ddd-agents would move to the background
  (`BrowserDownloadBackgroundJobsService::mayRunJobOfCallInWorker()`: `decideAdmission(…, detachesRunningCall: true)`,
  which writes nothing) runs in the worker from the start: the call queues the first worker run at once
  (`BrowserDownloadMessage::$toolCallWindowEndsAt`) and reads the row every 500 ms
  (`BrowserDownloadsService::runJobInWorkerWithinWindow()`, `WINDOW_POLL_MILLISECONDS`). Ended in the window: the
  answer carries the result in the step, no background job, no notification. Still running at the window's end: the
  call starts the background job (`detachDownloadRunningInWorker()`, the worker run is not queued twice); a job the
  worker ended between the call's last read and that start is ended at once and stamped reported as the call's result
  (`endBackgroundJobAnsweredByTheCall()`: `claimEndOfJob()`, the outcome, `stampJobReported(TOOL_RESULT)`); an end the
  worker claimed first keeps its notification. A worker run inside the window (plus
  `BrowserDownloadsService::TOOL_CALL_WINDOW_GRACE_SECONDS`, 30 s) starts no background job of its own and hands the
  mark to its next run; after it a run without a job starts one as before, so a call that died in its window still
  gets its job reported. A run that cannot be queued stops the job (`NOT_QUEUED_REASON`, resumable) and the failure
  goes on. Unchanged: a file job (its transfer keeps to the window), a save of the browser session's page (the turn
  must not move the session while it is captured) and a call ddd-agents refuses (a sub-agent, a synchronous drive, an
  evaluation, too many jobs) work on the job in the call as before. Uses only ddd-agents APIs present since 0.16.0.
  A subclass overriding `BrowserDownloadsService::runJob()`, `queueJob()` or `runWorkerSlice()` adds the new optional
  last parameter `?int $toolCallWindowEndsAt = null`.
  The run of a call is the protected `AgentWebSavesMCPPackage::runJobOfCall()`, which answers the value object
  `BrowserDownloadCallRun` (`$browserDownload` as stored after the run, `$agentBackgroundJob` or null).

## 0.10.6

Renderer image and PHP: deploy the renderer image of this release first, then the PHP.

- fix(renderer): the guarded fetch verifies TLS certificates. `fetchFile` / `saveWebFile`, the guarded fetch of a
  click-navigated file (inline PDF), logo pictures and assets connected with `rejectUnauthorized: false` and so
  accepted any certificate. Every hop now verifies the server's certificate like a browser; a server whose certificate
  is expired, self-signed, has an incomplete chain or names another host is refused `TLS_INVALID` with its cause
  (`tls CERT_HAS_EXPIRED …`; renderer `CERTIFICATE_ERROR_CODES`, `isCertificateError()`). No switch and no fallback
  without the check. PHP: `BrowserRendererContract::REASON_TLS_INVALID` with its tool sentence; a click download names
  it as refusal reason `TLS_INVALID`.

## 0.10.5

Renderer image only (PHP unchanged): deploy the renderer image of this release.

- fix(renderer): a click download announced over the cap is refused before its body. A click with `download: true` on
  a link to a 100 MB `application/octet-stream` of another host was refused `TOO_LARGE` correctly, but only after
  about 43 MB had reached the renderer's downloads directory (the size watch looked at the file every 200 ms). Now,
  with click downloads on, every document response is paused at its headers (`Fetch` at the response stage): one the
  browser would download (attachment, or a type it does not show) whose `Content-Length` (or `Content-Range` total) is
  over the cap is failed there and reported as refused (`TOO_LARGE` or `SESSION_DOWNLOAD_LIMIT`, `via: "headers"`,
  `size` = the announced size); not a byte reaches the disk. A total Chrome announces later (`Page.downloadProgress`)
  cancels the download at that event.
- fix(renderer): a download without an announced size is watched on disk every 20 ms (was 200 ms) and at every
  progress event of Chrome, and cancelled over the cap; the integration suite measures the on-disk peak of a chunked
  stream at 50 MB/s against a 5 MiB cap (within 2 MiB over the cap; measured about 1.2 MB) and at loopback speed.
- feat(renderer): one renderer log line `click download` per click download: `host` (no path, no query),
  `totalBytes`, `receivedBytes`, `outcome` (`STORED`, `TOO_LARGE`, `CANCELLED` with its `reason`, `FAILED`,
  `SIZE_UNWATCHABLE`), `via`, `durationMs` (`clickDownloadLogFields()`).
- fix(renderer): a paused request whose handler throws is never left paused and never ends the process (an unhandled
  rejection would take every session of the pod with it): a request at its request stage is then failed (the address
  guard fails closed), a document response paused at its headers goes on (the size watch of the download still caps
  it); log line `paused request not handled` with the stage (`settlePausedRequest()`).

## 0.10.4

Renderer image first (as always): the byte cap of `POST /browser/fetch`, the IPv4-first connect, the repeat under the
renderer's own User-Agent and the failure cause need the renderer image of this release. PHP caps on its side too, so
an older renderer is stopped at the cap (after it streamed up to it).

- fix(renderer): a click on a large file of a public speed-test host ended `FETCH_FAILED` with 0 bytes in about 300 ms.
  Root cause: the file server cuts the connection (TCP reset right after the request, before any answer) when a
  client whose TLS handshake is no browser's sends a browser's User-Agent, and also when it sends none; a plain Node
  fetch passed because it names itself (`node`). Not the address family: Node's connect already tries every address
  (`autoSelectFamily`). Now a hop whose connection is cut in the http phase before any answer (`ECONNRESET`) is asked
  once more under the renderer's own name `Mozilla/5.0 (compatible; ddd-agent-browser-renderer/<version>)`, which is
  also the User-Agent of a fetch that names none (`RENDERER_USER_AGENT`, log field `userAgentRepeated`). For every
  guarded fetch: the click-navigated file, `/browser/fetch`, logo pictures, assets.
- fix(renderer): the guarded connect is explicit about address families: every address of the host is checked (one
  private address refuses the host, as before), the connect gets all of them IPv4 first
  (`orderAddressesForConnect()`, `createPublicOnlyLookup()`) with `autoSelectFamily`, so a pod without an IPv6 route
  reaches a host with A and AAAA records over IPv4 and the next checked address is tried on `ENETUNREACH`,
  `EHOSTUNREACH`, `ECONNREFUSED` or a connect without answer.
- feat(renderer): `FETCH_FAILED` and `TIMEOUT` name their cause `{phase: dns|connect|tls|http, code, family, address,
  tried}` in the JSON outcome of `/browser/fetch`, the log line `fetch`, and a refused click download (`cause`, and
  in `message`: `the renderer could not fetch the file the click opened (connect ENETUNREACH IPv6 [2001:db8::1])`).
  PHP shows it after the reason (`BrowserFetchFailureCause`, `BrowserFetchedFile::$cause`,
  `BrowserFetchedFile::describeFailure()`).
- fix: `/browser/fetch` had no byte cap: a 100 MB file was streamed whole although `maxDownloadBytes` is 50 MiB, and
  twice (the tool call fetched it inside its window, could not store it before the window ended and handed it to the
  worker, which starts again at offset 0 because it does not share the tool call's disk; only the drive refused it).
  Now the request carries `maxBytes` (`fetchToFile()` sends `AI.Browser.downloads.maxDownloadBytes`, new optional
  parameter `$maxBytes`), capped by the renderer's `RENDER_FETCH_MAX_BYTES` (default 50 MiB, also without `maxBytes`;
  `/healthz` `limits.fetchMaxBytes`): a size announced over the cap is `TOO_LARGE` before the body is read, a stream
  without a size is cut at the cap (never as a complete answer; `X-Fetch-Max-Bytes` names the cap), and PHP never
  writes more than the cap (`BrowserFetchStreamWriter::$isOverCap`); a stream without an announced size that reaches
  the cap is `TOO_LARGE` even when it ends cleanly (a proxy may close the renderer's cut answer as complete). `TOO_LARGE` fails the file at once with the
  sentence of a click download over its cap (`TOO_LARGE (the file is larger than the cap per download)`), so there is
  no second transfer.

  **Behaviour change for hosts:** `saveWebFile` and the files of page and site jobs were unlimited ("any size"); each
  file is now capped at `AI.Browser.downloads.maxDownloadBytes` (50 MiB). A host that saves larger files raises that
  setting and the renderer's `RENDER_FETCH_MAX_BYTES` together. The tool description of `saveWebFile` changed (a host's
  surface snapshot shows it).

## 0.10.3

Renderer image first (as always): the Referer rule, the longer wait of a click download and `pendingUrl` /
`failedUrl` need the renderer image of this release; an older renderer ignores them and answers as before.

- fix: `saveWebFile` sends the browser session's page as Referer for an address that page showed or linked (a `ref`,
  the page's own host, or a session result that showed it in full): a site with hotlink protection answered 403.
  Decision: PHP passes the page's address without fragment; the renderer sends it as Chrome does under its default
  policy `strict-origin-when-cross-origin` (full address on the same origin, only the origin to another host, none
  from https to http; `renderer/lib/referer.mjs`), so a check that lets a real visitor through lets the fetch through
  and no more of the address leaves than Chrome would let leave. Never cookies. The same rule for the renderer's own
  fetches: the click-navigated file (the Referer Chrome sent, else the page the click was on), logo pictures, assets,
  a popup's guarded repeat of its first request; every redirect hop computes the Referer again for its own address
  (a same-origin file that redirects to another host sends that host only the origin). `BrowserAgentSessionsService::findRefererPageUrlOfShownUrl()`,
  `BrowserDownloadParameters::$refererPageUrl` / `$refererSourceUrls`. — reference `web-downloads.md` › Referer of a
  saved file, `renderer/README.md` › Referer of fetched files
- fix: a click with `download: true` that ended on Google's ad vignette (`#google_vignette`) adds that the page can be
  opened again without the fragment (`browserNavigate` to the address, as page text;
  `BrowserAgentAnswersService::GOOGLE_VIGNETTE_TEXT`). Nothing clicks into an ad frame.
- fix: no refused or cancelled download is silent. Findings: the renderer's listener sees downloads to another host
  (direct link, redirect, new window) and reports one the size watch cancelled as `TOO_LARGE` with its address (new
  integration fixture: a 100 MiB `application/octet-stream` with `Content-Length` on another host, all three paths).
  A click stayed silent when the file's server answered after the 15 s wait: the click's answer had no download, and
  the download that began later came with the next action, whose answer PHP dropped unless it was a click. Now the
  renderer waits on while a main-frame navigation of the click has not answered (up to the `act` deadline less 10 s),
  the click does not wait for its navigation to commit (a slow file server turned it into `ACTION_TIMEOUT`), and
  `downloadWait` names `pendingUrl` (not answered) or `failedUrl` with `failure` (`BrowserClickDownloadWait`,
  `BrowserAgentAnswersService::PENDING_CLICK_NAVIGATION_TEXT`, `FAILED_CLICK_NAVIGATION_TEXT`); `browserNavigate`,
  `browserPressKey`, `browserType`, `browserSelectOption` and `browserScroll` name every download of their answer
  (`AgentWebBrowserMCPPackage::appendDownloadsNotSaved()`, `buildRefusedDownloadLine()`, `buildHeldDownloadLine()`). —
  reference `web-tooling.md` › Click downloads
- fix: a download whose background job ddd-agents refused states the refusal reason as a fact. A synchronous console
  chat (`app:ai-agent:chat`) has no worker run claim, ddd-agents refuses the detach with `SYNCHRONOUS_DRIVE`, and the
  answer said "the conversation refused another background job". The stored reason now carries the code
  (`not moved to the background: [SYNCHRONOUS_DRIVE] …`), the result says "background jobs are not available in this
  conversation" — one fact per refusal reason (`BrowserDownloadBackgroundJobsService::REFUSAL_FACTS`,
  `findRefusalCodeOfReason()`); a reason stored before keeps the general fact `REFUSED_REASON`. — reference
  `web-downloads.md` › Background jobs of ddd-agents
- fix: `getWebDownload` `resume` (and the admin resume) of a job with nothing left — its only file failed, or every
  file is stored or failed — ends it DONE at once with its failures named, instead of a background job answering
  "running · files 1 of 1, 1 failed" (`BrowserDownloadsService::hasOpenWork()`, `finishJobWithoutOpenWork()`); after a
  started background job the answer reads the stored row (a worker may have ended it meanwhile).

## 0.10.2

Renderer image first (as always): the wait for a late download, the PDF of a click navigation and `frameUrls` need
the renderer image of this release; an older renderer ignores `expectDownload` and answers as before.

- fix(renderer): a click with `download: true` waits for a download that starts late. A download button that led to
  a waiting page ("Downloading…, please wait", in an iframe) whose script starts the download seconds later answered
  at once with no download and no hint. `act` takes `expectDownload` (sent by `browserClick` with `download: true`,
  `BrowserSessionRequest::$expectDownload`): once the click settled without a download, the renderer waits up to
  `RENDER_CLICK_DOWNLOAD_WAIT_MS` (new, 15,000; capped by the `act` deadline less 10 s), polling every 250 ms, for a
  download event (the tab, its frames, a popup) or a navigation of the click whose response is a file
  (`Content-Disposition: attachment`, or no HTML). The answer names `downloadWait {state, waitedMs, waitingPage,
  fileUrl}` (`BrowserSessionAnswer::$clickDownloadWait`, `BrowserClickDownloadWait`).
- fix(renderer): a click with `download: true` that navigates to a PDF stores the PDF. Chrome runs headed and showed
  the PDF in its viewer: the answer said "navigated to …file.pdf" and nothing was downloaded. The file a click's
  navigation answered becomes the download by the guarded fetch (address guard on every hop, no cookies; the tab's
  network buffer holds the viewer's document, not the file), under the download caps, fail closed
  (`via: "navigation"`). No Chrome preference
  (`plugins.always_open_pdf_externally`): it needs a persistent profile per session and would turn every PDF a session
  only reads into a download. In a frame other than the main frame a picture, plain text, a script, a style, JSON or
  XML counts only as an attachment (an ad frame's tracking pixel ended the wait as a bogus download), and the fetch
  ends before the `act` deadline (at most `RENDER_DOWNLOAD_WAIT_MS`, never past the deadline less 5 s; `TIMEOUT`
  instead of an `act` answer lost to the deadline).
- feat: when nothing came within the wait, the answer says "No download started yet: the page shows a waiting page;
  the download may start later." and, when the page names the file (an address of the click's navigations, a meta
  refresh or a file link in the frames it loaded), "The file's address appears to be <address> — save it with
  saveWebFile." (the address as page text; `BrowserAgentAnswersService::NO_DOWNLOAD_YET_WAITING_PAGE_TEXT`,
  `NO_DOWNLOAD_WITHIN_WAIT_TEXT`, `FILE_ADDRESS_OF_WAITING_PAGE_TEXT`).
- feat(renderer): `act` names the frames an action loaded (`frameUrls[]`, at most 5, http(s) only;
  `BrowserSessionAnswer::$frameUrls`); the click answer shows them as `Frames loaded: …` in the untrusted marks.
- fix: an address a result showed in full counts as shown for the known-address rule. ddd-agents stores a tool result
  as the JSON of its MCP response, where an address is JSON-escaped (`https:\/\/…`) and followed by `\n`: neither the
  full-address rule nor the named-host rule of 0.10.1 matched, so `saveWebFile` on exactly the address a click answer
  named as its navigation target, on the host the operator named, still asked the operator. The results are read as
  the model saw them (`BrowserAgentSessionsService::readShownTextsOfToolResult()`: the text parts and the structured
  content, beside the stored text). The 0.10.1 protections stay: same host as named (`www.` or not), same port, no
  host for an address with a backslash, user info or a control character.

## 0.10.1

Renderer image first (as always): the overlay of a click needs the renderer image of this release; without it the
answer still names a fragment-only change of the address.

- feat(renderer): the `act` answer of a click names a layer the click made appear over the whole viewport: `overlay
  {kind: iframe|layer, tag, id}` (an iframe such as an ad interstitial, a fixed element, an open dialog or an
  `aria-modal` element covering ≥ 85 % of the viewport at its centre; left out otherwise).
- fix: a click with `download: true` that started no download but opened an overlay says so. The answer said "the link
  opened a page" after a click that ended on `…#google_vignette`; now: "No download started: the page opened an
  overlay (…). Close it (e.g. browserPressKey Escape, or click its close button) and click again, or save the file
  with saveWebFile and the link's ref." Detected from a fragment-only change of the address
  (`BrowserAgentAnswersService::findFragmentOnlyChange()`) or the renderer's `overlay`
  (`BrowserSessionAnswer::$overlayKind`, `$overlayElement`); `BrowserAgentAnswersService::buildNoClickDownloadText()`.
- fix: an address of a host the operator named that the session's page linked is known in any spelling. A file link
  is shown in full (`→ https://www.example.com/files/a.pdf`, WordPress content links are absolute, often `http://`),
  and the rule matched such an address only character by character: `saveWebFile` on the same file without `www.`,
  with the other scheme or percent-decoded asked the operator. Host and path count now
  (`BrowserOriginRulesService::isUrlOfNamedHostSeenOnSessionPage()`); the named host alone is still not enough. The
  port must be the same; ignoring the scheme only spares the operator's question, the fetch and the address guard
  keep their rules.
- fix: an address a browser may read as another host than PHP's `parse_url()` has no host for the origin rules
  (`BrowserOriginRulesService::extractHost()`: a backslash, a control character, user info): the model address
  `https://evil.example\@example.com/` counted as the start page of a named `example.com`, while Chrome loads
  `evil.example`. The start page of a named host counts only on the default port.
- fix: answers name a download only by its id `dl-N`, never by the number of its background job. A model quoted
  "Job #18" to the operator instead of `dl-38` after `saveWebPage parts:["all"]`: the result said "background job
  #18" (`BrowserDownloadAnswersService::BACKGROUND_JOB_SENTENCE` now takes `dl-N`), the platform note carried
  ddd-agents' sentence with `job #18` (now `BrowserDownloadAnswersService::DETACHED_GUIDANCE` with `dl-N`), and a
  stop reason named `#18 «label»` (now the label). `BrowserDownloadAnswersService::findDownloadKeyOfJob()` finds the id
  of a job's download.

## 0.10.0

Renderer image first: deploy the renderer image of the release before the PHP, as always. PHP alone keeps working
with an older renderer; a tool is only offered for a feature the renderer names in `/healthz`.

Fixes of the review before the release:

- fix: a foreign SVG reaches the file sink only as Core's clean copy (`SvgSanitizer`; asset saves in the forms
  `svg` and `source`, the snapshot's `svg/`, logo files, a page's SVG files); an SVG the sanitiser refuses (entities,
  no SVG root, over 5 MB) is not stored and the answer names why (`BrowserFileSinksService::sanitizeUntrustedSvg()`).
  The stored file's hash is the clean copy's. Requires `mgamadeus/ddd` ^3.64.0 (was ^3.40.0).
- fix: an upload without the operator's question needs operator messages that name every file AND the page's host
  (`BrowserOriginRulesService::isHostNamedByOperator()`); a file named for one site is asked for any other. The consent
  card and the click's answer no longer say the files leave only with the form: the page's scripts can read a chosen
  file at once. Upload names drop every character of Core's `UnsafeNameCharacters` rule (tags, U+2028, U+061C too).
- fix: a refused click download names the site's file name and address inside the untrusted marks, characters that
  reverse or hide text written visibly (`UnsafeNameCharacters::escapeUnsafeNameCharacters()`).
- fix(renderer): a window a page opens sends its first request only once its tab is guarded. Before, the new
  window's first navigation passed only the context route, which sees the first URL of a redirect chain: a link with
  `target="_blank"` whose address redirected into a private address reached it (a click download among them). The
  route now refuses a navigation whose page it does not know yet, and the adopted tab loads the URL again under its
  CDP guard, which checks every hop. Click downloads by a button and by a link with `download`, `saveWebFile`
  (`/browser/fetch`) and the asset and logo fetches already checked every hop; integration and unit tests pin all of it.
- fix(renderer): the size cap of a click download no longer depends on a private field of the browser library alone.
  Chrome writes downloads into the renderer's own directory (`RENDER_DOWNLOADS_DIR`, else a fresh private directory
  below the temp directory); without the library's path the watch finds the file there. It fails closed: without
  either a download is refused (`SIZE_UNWATCHABLE`, `BrowserClickDownload::REASON_SIZE_UNWATCHABLE`, answered with the
  `saveWebFile` note) and `/healthz` leaves `clickDownloads` out of `features`, naming why in `unavailableFeatures`.
- fix(renderer): `act click` with `uploadIds` filled no file chooser, and every `navigate` failed with HTTP 500
  (`request is not defined`): the upload step of the click sat in the navigation.

Limits and switches (configurable limits, file uploads, PDF page text, the access rule):

- **Behaviour change** (feat!): `BrowserAccessService::isInteractiveBrowsingAllowed()` no longer requires an admin
  account; the right `useBrowser` (`BrowserAccountRights::USE_BROWSER`) decides who browses. A host that relied on the
  admin-only rule restricts `useBrowser` to admins (`AI.accountRights` or its own rights model), or overrides the method
  in a same-path subclass.
- feat(renderer): every limit from the environment (`renderer/lib/settings.mjs`; `/healthz` `limits` and the
  session's `limits` name the values in force; feature `configurableLimits`). New defaults:
  `RENDER_SESSION_MAX_TABS` 6 (was 3), `RENDER_SESSION_MAX_NAVIGATIONS` 200 (was 60),
  `RENDER_SESSION_MAX_TRANSFER_BYTES` 500,000,000 (was 200 MB), `RENDER_SNAPSHOT_MAX_CHARS` 60,000 (was 20,000).
  Today's value as the default: `RENDER_SNAPSHOT_DEFAULT_CHARS` 6000, `RENDER_SESSION_MAX_REDIRECT_HOPS` 5,
  `RENDER_SESSION_MAX_QUEUED_ACTIONS` 3, `RENDER_SESSION_MAX_EVENTS` 1000, `RENDER_SESSION_NAVIGATION_GAP_MS` 1000,
  `RENDER_SESSION_RELEASE_TTL_SECONDS` 900, `RENDER_SESSION_DIALOGS` `dismiss` (or `accept`),
  `RENDER_SESSION_PERMISSIONS` none (from geolocation, notifications, clipboard-read, clipboard-write),
  `RENDER_SESSION_VIEWPORT_MAX_WIDTH` 1920 / `_HEIGHT` 2000, `RENDER_SCREENSHOT_MAX_BYTES` 15,000,000,
  `RENDER_SCREENSHOT_MAX_HEIGHT` 20,000 (also the stateless `maxPageHeight`), `RENDER_SCREENSHOT_FORMATS` `png,jpeg`,
  `RENDER_PAGE_MAX_TRANSFER_BYTES` 20,000,000, `RENDER_PAGE_VIEWPORT_MAX_WIDTH` 1920 / `_HEIGHT` 8000,
  `RENDER_PAGE_MAX_DENSITY` 3, `RENDER_SELECT_MAX_VALUES` 20, `RENDER_INSPECT_MAX_PROPERTIES` 40,
  `RENDER_FILES_MAX_IDS` 5000, `RENDER_FILES_PACKET_BYTES` 8,000,000, `RENDER_SAVE_ASSETS_MAX_IDS` 20,
  `RENDER_ASSET_EXPORT_MAX_STYLESHEETS` 30, `RENDER_ASSET_EXPORT_MAX_FONT_FILES` 12, `RENDER_ASSET_EXPORT_MAX_BYTES`
  60,000,000, `RENDER_LOGO_MAX_ORIGINAL_BYTES` 2,000,000, `RENDER_LOGO_MAX_DECLARED_BYTES` 2,000,000,
  `RENDER_DOWNLOAD_WAIT_MS` 30,000, `RENDER_ELEMENT_ACTION_TIMEOUT_MS` 10,000, `RENDER_CONSENT_BUDGET_MS` 4000,
  `RENDER_NETWORK_IDLE_MS` 500, `RENDER_DEADLINE_<ACTION>_MS` (navigate 45,000, analyse 60,000, tabs 45,000,
  screenshot 40,000, files 60,000, act 45,000, page snapshot 180,000, assets 60,000, save assets 60,000, logo 60,000,
  upload 30,000), `RENDER_DEADLINE_CAPTURE_MS` 180,000, `RENDER_FALLBACK_EXTRA_MS` 30,000, `RENDER_FETCH_TIMEOUT_MS`
  20,000, `RENDER_FETCH_MAX_REDIRECTS` 5. Fixed (no setting): the address guard on every hop, http(s) only, no typing
  into password, PIN, TAN, IBAN or card fields or payment frames, cookie banners declined, foreign bytes never
  executed, decoder limits, service workers blocked (their requests would pass neither guard layer), the 64 KB JSON
  body. — renderer/README.md › "Environment" › "Limits".
- feat(renderer): file uploads (feature `fileUploads`): `open` takes `allowFileUploads` (default false); `upload`
  takes a file in base64 parts of at most 45,000 bytes (`RENDER_UPLOAD_MAX_BYTES` 10,485,760 per file,
  `RENDER_UPLOAD_SESSION_BYTES` 52,428,800 per session); `act click` with `uploadIds` (at most
  `RENDER_UPLOAD_MAX_FILES_PER_CLICK`, 5) fills the file chooser the click opens; the names count as typed text, so the
  form's submission needs the release. The click answers `fileChoosers[]` (filled, refused `UPLOADS_OFF` / `NO_FILES` /
  `CHOOSER_FAILED`, none). — renderer/README.md › "File uploads".
- feat: `browserClick` takes `upload` (files of the own drive, `drive/812` or a path) where the host switched uploads
  on (`AI.Browser.sessions.allowFileUploads`, default `false`, sent when a session opens;
  `AI.Browser.sessions.maxUploadBytes`, default `10485760`). The file is read by the drive store under the call's
  rights (ddd-agents' `AgentDriveFileContentReader`), the operator confirms files and target unless an operator
  message names every file, the bytes go to the renderer in parts. Off (or a session opened before the switch) the
  answer says it was refused and why; nothing is clicked.
- feat: the page reader reads PDFs over HTTP: `AI.Browser.pageText.httpContentTypes` (default `['text/html',
  'application/xhtml+xml', 'text/plain', 'application/pdf']`), the text through ddd-agents'
  `AgentDocumentTextExtractionService` (poppler as an `IsolatedProcess`, OCR fallback), `httpMaxDocumentBytes`
  (default `26214400`; a longer PDF answers `TOO_LARGE`); a PDF is never read again in the browser. Also
  `minimumBrowserSeconds` (default `20`, was a constant); `browserCharactersPerPage` default `60000` (was `20000`).
- feat: a snapshot page is shortened to the renderer's `snapshotMaxChars` (60,000 from this renderer, 20,000 before):
  `BrowserRendererService::prepareSessionRequest()`, `findRendererSnapshotMaxCharacters()`. `TAB_LIMIT` names the
  renderer's limit instead of "3 tabs".
- refactor: the dead key `AI.Browser.files.maxAssetsPerExport` is gone (never read); the asset export's counts are the
  renderer's `RENDER_ASSET_EXPORT_MAX_*`.

Host notes for the limits: the renderer's new defaults apply as soon as its image is deployed (set the old values in
the environment to keep them); a session pod's memory grows with tabs and transfer (measure before raising pods'
sessions). PDF page text needs poppler-utils in the image that runs the agent. A copied `sessions.php` adds
`allowFileUploads` and `maxUploadBytes`, a copied `pageText.php` `httpContentTypes`, `httpMaxDocumentBytes` and
`minimumBrowserSeconds` (a host file replaces the whole file; a missing key falls back to the default in code).

PHP (the tools on the renderer's web tooling routes):

- feat: `browserSavePageSnapshot` (package `agent.web.downloads.snapshot`, `AgentWebPageSnapshotMCPPackage`, feature
  `pageSnapshot`): the session's page as one drive folder `<web root>/<domain>/snapshots/<slug>-<timestamp>` (or below
  `folder`) with the renderer's `index.html`, screenshot, loaded files and `manifest.json`; `maxMegabytes`; the answer
  names the folder, `index.html` and `manifest.json` with their drive references and every file left out with its
  reason (`cap`, `notBuffered`).
- feat: `browserListAssets` and `browserSaveAssets` (package `agent.web.downloads.assets`, `AgentWebAssetsMCPPackage`,
  feature `assetList`): the page's assets with ids `a<n>` (paged), saved by `ids` (≤ 20) or `ref` as `source`, `svg` or
  `png` into `<web root>/<domain>/assets` (or `folder`); refusals named with the renderer's reason.
- feat: `browserFindLogo` (package `agent.web.downloads.logo`, `AgentWebLogoMCPPackage`, feature `logoCandidates`):
  the top 5 candidates with confidence and decision, the contact sheet stored and shown to the operator as ddd-agents'
  `ImageGallery` (since ddd-agents 0.8.1, inside the current floor 0.16); `candidate: N` saves that candidate's files.
  A list never claims a saved logo.
- feat: `browserClick` takes `download: true` and `folder`: a click download the renderer stored goes into the drive
  (`<web root>/<domain>/files`) as a job; a refused one is named with its reason (`CLICK_DOWNLOADS_OFF`, `TOO_LARGE`, …).
- feat: every save answer starts with `Download dl-<n>: done.` (the job's state), also `saveWebPage` and `saveWebFile`
  (`BrowserDownloadAnswersService::buildFinishedLine()`); file lines name the drive reference (`drive/<id>`) before the
  path and a picture's pixel size. `BrowserStoredFile::$reference` (optional) is the sink's reference, kept in
  `BrowserDownloadFileOrigins::$driveReference` (existing JSON column, no schema change).
- feat: `getWebDownload` without `download` answers the newest job of the conversation.
- feat: snapshots name links of the page's own site to files (pdf, zip, office, media) as full addresses;
  `saveWebFile` takes a link's `ref`; an address of a host the operator named that the session's page linked or loaded
  counts as known (no operator question; the address guard still checks every hop).
- feat: `saveWebPage` (part `logo`) and `browserExportAssets` pass the renderer's `UNSURE` logo skip on with the
  candidates; the platform note points to `browserFindLogo` and says never to repeat the same save.
- feat: the session calls carry the host's settings (`BrowserRendererService::prepareSessionRequest()`):
  `acceptClickDownloads` / `maxDownloadBytes` when a session opens, `maxFileBytes` = `AI.Browser.files.maxFileBytes`
  (no longer a dead key) with `analyse assets|capture`, `saveAssets`, `logo`. `browserType` refuses a text over the
  renderer's `limits.maxTypedChars` (read from the opening answer and `/healthz`).
- docs: skill texts `Downloads.md`, `Browser.md`, `BrowserDesign.md`: look with `viewImages` before calling a picture the
  logo; `viewImages` shows nothing to the operator (`showImages` or a gallery does); a wrong or missing logo → list the
  candidates, never the same save; the route "see it → list → save that one"; the snapshot for "do anything with this
  page". No `minReasoningEffort` frontmatter: the skill lint of ddd-agents before 0.40 refuses the unknown key.

Host notes:

- Deploy the renderer image of this release first; the three new packages stay unoffered with an older image.
- Bind the new packages: `Agent.Web.Downloads` → `AgentWebDownloadsMCPPackage`, `AgentWebPageSnapshotMCPPackage`,
  `AgentWebAssetsMCPPackage`, `AgentWebLogoMCPPackage` (by class).
- New settings (config files, no env): `AI.Browser.downloads.acceptClickDownloads` (default `false`),
  `AI.Browser.downloads.maxDownloadBytes` (default `52428800`); `AI.Browser.files.maxFileBytes` (26214400) is now
  sent to the renderer. A host's copied `downloads.php` adds the two keys (a host file replaces the whole file).
- A sink that sets `BrowserStoredFile::$reference` (`drive/<id>`) gives answers drive references and the logo gallery
  (the ddd-clouddrive sink needs a patch for it); without it answers name paths.
- ddd-agents floor unchanged (0.16).

Renderer:

- feat(renderer): page snapshot (`POST /browser/session/pageSnapshot`, feature `pageSnapshot`). The whole rendered
  page as the files of one folder: `index.html` (the rendered DOM, references to stored files rewritten to local
  relative paths, inert: a policy without scripts, scripts as `text/plain`, no event attributes), every body of the
  tab's network buffer (`css/`, `img/`, `fonts/`, `js/`, `data/`, …; stylesheets rewritten to the local files),
  inline SVGs as `svg/svg-NNN.svg`, a full-page `screenshot.png` and `manifest.json` (per file path, url, mime, size,
  status, used by selector / ref / asset id). Within the cap (`RENDER_CAPTURE_STORE_BYTES`, 96 MB, or the request's
  `maxBytes`) the order is DOM, screenshot, CSS, pictures, fonts, scripts and data; what is left out is listed as
  `skipped: "cap"` (or `notBuffered`), never cut silently. Bytes only from the buffer or made here; HTML and scripts
  are stored, never executed. — renderer/README.md › "Page snapshot".
- feat(renderer): asset list and single saves (`assets`, `saveAssets`, feature `assetList`). Images, computed
  backgrounds (also `::before` / `::after`), inline SVGs, icons, stylesheets, fonts, media, documents and fetch / XHR
  data, each with an id `a<n>`, region, size, mime and url, paged. A text snapshot names the id of each picture
  (`![alt] [asset=a3]`). Save by id or ref as `source` (the largest srcset candidate, also of `<source>`, served bytes
  from the buffer), `svg` (self-contained, styles written in) or `png` (the element as painted). No new address leaves
  the renderer. — renderer/README.md › "Assets".
- feat(renderer): click downloads (feature `clickDownloads`). `open` takes `acceptClickDownloads` (default false) and
  `maxDownloadBytes`. On, a download a click (or a navigation) starts is stored in the capture store, cancelled while it
  arrives when it passes the cap per download (`RENDER_DOWNLOAD_MAX_BYTES`, 50 MiB) or the session's total
  (`RENDER_DOWNLOAD_SESSION_BYTES`, 150 MB), its final URL checked by the address guard; the click's answer names the
  stored file (`downloads[{state: "stored", captureId, fileId, name, size, …}]`). Off or refused, the answer says so
  and why (`state: "refused"`, `reason` such as `CLICK_DOWNLOADS_OFF`, `TOO_LARGE`, `BLOCKED`) instead of the silent
  cancel before. — renderer/README.md › "Click downloads".
- feat(renderer): logo ranking rebuilt, with candidates (`POST /browser/session/logo`, feature `logoCandidates`).
  Candidates from computed styles (a stylesheet `background-image` on the element or its `::before` / `::after`
  counts as an `<img>`). Places in this order: an img / svg / background in a home link in `nav`,
  `[role=navigation]` or the top 200 px (no longer "the first `<header>`", which can be a hero); the schema.org
  `Organization.logo` and `og:logo` as candidates of their own; a footer logo; the apple-touch-icon; the favicon.
  Whole words only (`logo`, `brand`: "marketing" no longer counts; `marke` dropped); the icon and GIF penalties are
  never waived. The answer names the top 5 with a confidence and a contact sheet `logo-candidates.png`; `candidate`
  saves a chosen one, `ref` narrows the search (also for `design`). The `assets` logo export and the `logo` part of a
  capture store the best candidate only when it is clearly ahead, otherwise they skip `{reason: "UNSURE",
  candidates[]}`. A page whose first `<header>` is a hero with an animated `icon-ai.gif` while the logo is an empty
  div painted by a stylesheet background in the nav's home link now yields that div (fixed fixture test).
  Design tokens add `logoCandidates` and `logoDecision`; `logo` is null when no element is clearly the logo.
  — renderer/README.md › "Logo".
- feat(renderer): caps from the environment and per request (feature `requestCaps`). `RENDER_ASSET_MAX_FILE_BYTES`
  (25,000,000, was hard-coded) caps one file of the asset export, the logo and a saved asset; `maxFileBytes` on
  `analyse assets` / `capture`, `logo` and `saveAssets` asks for less, so a host's `AI.Browser.files.maxFileBytes`
  can take effect. `RENDER_MAX_TYPED_CHARS` (200, was hard-coded) caps a typed text. `/healthz` and the session's
  `limits` name the caps in force (`assetMaxFileBytes`, `captureStoreBytes`, `maxTypedChars`, `downloadMaxBytes`,
  `downloadSessionBytes`, and per session `acceptClickDownloads`, `maxDownloadBytes`).
- The capture store holds several captures together (one cap): kinds `page` (capture, snapshot), `save` (saves, logo)
  and `download` (released once delivered). A `files` call for a page capture answers `CAPTURE_GONE` after a newer
  page capture, as before. — README › "Renderer contract" › "Web tooling routes" lists what the PHP side sends.
## 0.9.5

- fix(renderer): `app:agent-browser:check-renderer` names each failure with its own message. Before, any problem ended
  with "The browser renderer does not fit this package (contract <x>, at least <y>)", although the contract fitted —
  and `<x>` was this PHP package's own version, not a renderer's answer. Now the closing lines list every problem with
  its deployment (`BrowserCheckRenderer::buildFailureLines()`): no answer, not ready, role, unreachable peers, and a
  contract line only for a contract that does not fit (`BrowserRendererDeploymentCheck::hasContractMismatch()`), with
  the answering pod's version and the range this package needs. The JSON rows add `drainingPeers`,
  `unreachablePeers`, `contractMismatch`.
- fix(renderer): draining peers no longer turn the check red during a rollout. `/healthz` of a session pod names
  `peers.drainingPeers` (`[{incarnation, address, ended}]`: the peer said `draining` or `closing`, or stopped answering
  after it had) and `peers.unreachablePeers` (`[{incarnation, address, code}]`, every other failure;
  `lib/peer/peers.mjs`, `isDrainingState()`; an ended drain holds only while the address refuses connections, for at
  most `ENDED_DRAINING_ROUNDS` (3) rounds: a new pod on the reused address that answers 401 or a bad state is
  unreachable). A pod in its shutdown phase keeps its peer port open until it exits: `/peer/state` says
  `"closing": true`, so its peers name it draining instead of unreachable; a forwarded session route answers
  `SESSION_GONE (podGone)` with `X-Render-Closing: 1` (`lib/peer/forward.mjs` `CLOSING_HEADER`,
  `isAnswerOfAClosingPod()`), and the forwarding pod answers `podGone` and drops the entry, as when the closed port
  answered before; a create answers 429. PHP reads the lists into `BrowserRendererHealth::$drainingPeers`,
  `$unreachablePeers` (`countUnreachablePeers()`, `countLivePeersSeen()`, `countLivePeersReachable()`,
  `hasDrainingPeers()`); `missesPeers()` counts only unreachable peers, and both numbers leave draining peers out:
  `reaches 1 of 2 live peers; unreachable: <peer> (…); draining (not counted): <peer>`. Draining peers alone are a note
  of the row. A renderer before this release sends no lists: no peer counts as draining, `seen - reachable` counts as
  before. `/healthz` now lists peer addresses: keep it inside the cluster or behind the gateway's auth.
- fix(renderer): an answering pod that drains (through the Service a random pod answers, during a rollout maybe an old
  one) is asked again, up to `BrowserRendererService::MAX_HEALTH_PROBES_FOR_A_SERVING_POD` (3) times
  (`probeHealthPreferringAServingPod()`); the first serving pod's answer counts. Only draining answers: a note, and a
  contract problem from them says the pod drains (likely the previous release).
- Rollout: renderer image of this release first, then PHP (as always). PHP alone works with an older renderer.

## 0.9.4

- chore(release): the release of 0.9.3 with every version field set. The tag v0.9.3 left `web/package.json` on 0.9.2,
  so its release workflow stopped before the renderer image and the npm package; only Composer has 0.9.3. Use 0.9.4:
  same code, renderer image `0.9.4`.

## 0.9.3

- fix(assets): a declared logo the page did not load itself is fetched with a cap of its own (2 MB, 10 s per candidate)
  instead of the guarded fetch's defaults (25 MB, 20 s).
- fix(assets): `browserExportAssets` (`kinds: logo`) and the `logo` part of a download no longer save a generic icon
  as a second logo. Before, the renderer saved the served file of its top logo candidate as `logo-original.<ext>`
  unconditionally, whatever it was, and the candidate's score counted the words of its link and wrapper as fully as its
  own: an animated `icon-ai.gif` in the same brand link as the logo, or a wrapper with such a background, scored like
  the logo. Now (renderer, `lib/analysis/design-page.mjs`, `assets.mjs`, new `logo-select.mjs`): the element's own
  `alt` / `class` / `id` / `aria-label` / file name naming a logo or brand count most, its link or wrapper less; the
  picture the site declares (schema.org Organization logo, `og:logo`) gains; a generic icon (`icon-*` without a logo
  word) and a GIF lose; a wrapper whose background holds images of its own yields to them. `logo.png` is the
  logo element's served file drawn on a canvas at twice its size on the page; `logo-original.<ext>` is that very file
  in its served format and size, kept only when it adds resolution: `logo.png` was drawn from it (not the screenshot
  fallback), it is a PNG, GIF, JPEG or WebP (read from the bytes) and a still picture (no animated GIF, PNG or WebP),
  at most 2 MB (2,000,000 bytes), more than twice as wide as the logo on the page (so wider than its drawing in
  `logo.png`) and of the same aspect ratio within 4 %. A page without a logo element gets the declared logo
  (schema.org, `og:logo`, the largest `apple-touch-icon`; from the page's own loads, else through the guarded fetch) as
  `logo.<ext>` with `declared`.
  Design tokens name `logo.declaredAs` and `ogLogo`. Needs the renderer image of this release. — renderer/README.md ›
  `assets`, README › "Renderer contract" names, `BrowserFileSink` docblock, `references/web-downloads.md` › "Where the
  files land", SKILL.md.

## 0.9.2

- fix(downloads): the download tools name the exact saved paths, so the model no longer builds one from the address (a
  page under `/de-de/funktionen` lands in `pages/de-de-funktionen/`; a read of `pages/funktionen/manifest.json` failed).
  A page answer names `Folder:`, `Manifest:` and `Text:` per page; `getWebDownload` and the site answer list the saved
  pages with folder and manifest (a finished site first its `site.json`); the end report names the manifests of the
  saved pages or the `site.json` of a site. The four tools answer `WebDownloadMcpResponseDto` (a subclass of
  `BrowserMcpResponseDto`, `text` unchanged) with the facts `download`, `state`, `folderPath`, `pageFolderPaths`,
  `manifestPaths` (at most 10 pages; in the structured shape, `outputFormat: structured` — the markdown the model reads
  by default carries the same paths as text). Hosts that pin their agent surface (`AgentSurfaceSnapshotTestCase`)
  regenerate it: the descriptions of `saveWebPage` and `getWebDownload` and the result type of the four tools changed.
- fix(downloads): the platform's guidance on a download answer (where the paths are and how the shell reaches them;
  for page and site jobs also: use them as named, the pictures belong to the site) moved out of the result into the
  platform note
  (`MCPToolResponsePlatformNoteProvider` of ddd-agents): the injection screening reads only the result. — skill
  reference `web-downloads.md` › "Where the files land", agent skill `Agent.Web.Downloads`.
- fix(downloads): the answers and the end report state facts only. All four download tools return untrusted content,
  so ddd-agents screens every one of their results, whatever the tool's effect (they are `WORKSPACE`, not `WRITE`).
  `RUNNING_SENTENCE` no longer says "Ask again … or stop it", `SCAN_PENDING_SENTENCE` no longer says "Tell the
  operator; getWebDownload …" (its `sprintf` takes only the count now), `BrowserDownloadReportsService::RESUME_SENTENCE`
  is "Resumable: it continues where it stood.", the site answer and the end report no longer name a getWebDownload
  call, a file job's heading is `SAVED_FILES_HEADING` without "never run". The guidance moved into the platform note:
  `RUNNING_GUIDANCE`, `RESUME_GUIDANCE`, `SCAN_PENDING_GUIDANCE`, `FILES_FOREIGN_NOTE` (`buildGuidanceLines()`); the
  end report, a background-job outcome without a platform note, relies on the agent skill. — reference
  `web-downloads.md` › "Where the files land", agent skill `Agent.Web.Downloads` › Jobs.
- fix(downloads): the texts of ddd-agents that say what to do no longer reach the screened result. A download that goes
  on as a background job: the result states `BrowserDownloadAnswersService::BACKGROUND_JOB_SENTENCE` ("It runs on in
  the background as background job #N (limit S s); …", `buildRunningLine()`); ddd-agents' sentence
  (`AgentBackgroundJob::buildDetachedAnswerText()`, "do not wait for it and do not check on it … Never report it as
  finished") and `STOP_GUIDANCE` go into the platform note instead of `RUNNING_GUIDANCE`. `buildPagesAnswer()`,
  `buildSiteAnswer()`, `buildFilesAnswer()` and `buildProgressAnswer()` take the `AgentBackgroundJob` (parameter
  `$agentBackgroundJob`, type `AgentBackgroundJob|string|null`; a string — the sentence, as passed before — is never
  quoted and counts as a job without id), `buildGuidanceLines()` takes it as an optional second argument. A refused
  background job: the stored reason is unchanged (`REFUSAL_REASON_PREFIX` + the refusal text, shown whole on the admin
  screens); the result's `Reason:` and the end report's marked reason state
  `BrowserDownloadBackgroundJobsService::REFUSED_REASON` (`buildFactualReason()`), the refusal text ("Wait for one to
  end, or stop one with …") goes into the platform note (`findRefusalTextOfReason()`). — reference `web-downloads.md`
  › "Where the files land" (Texts of ddd-agents stay out of the result), agent skill `Agent.Web.Downloads` › Jobs.
- fix(downloads): the manifest of a page is named by the path the drive answered for it, not built from the folder: the
  manifest gets a file row (role `BrowserDownloadFile::ROLE_MANIFEST`, `findManifestPath()`); pages done before have
  none and keep the folder + `manifest.json`. The manifest row counts like page.md (`ROLE_TEXT`): one more file per
  done page in `fileCount` / `filesDone` (the "files X of Y" of the state line, the background job's progress and the
  admin screens) and in `bytesStored`; while the drive scans it, in the count of `SCAN_PENDING_SENTENCE`; refused by
  the drive, in `failedCount` and the "Not saved:" of the progress answer and of the page answer. A page answer names
  a stored manifest on its `Manifest:` line only. A manifest the drive refused has no path: no `Manifest:` line,
  `findManifestPath()` answers null, the saved-page lines say "manifest not saved", `getManifestPaths()` / the fact
  `manifestPaths` leave it out (shorter than `pageFolderPaths` then). No quota reads these counters. No schema change.
- fix(downloads): an answer loads its saved pages once, at most 11 page rows and only their page-folder files
  (`findListedSavedPages()` → `BrowserDownloadSavedPages`, `BrowserDownloadPagesService::findPagesOfDownloadInStates()`,
  `BrowserDownloadFilesService::findFilesOfPagesWithRoles()`), shared by the text and the facts; before, every page
  row of the job and all its files were loaded twice per answer. Removed (unreleased): `findSavedPages()`,
  `findSavedPageFolderPaths()`. `buildProgressAnswer()`, `buildSiteAnswer()` and `buildSavedPageLines()` take the set
  as an optional last argument.
- feat(downloads): `AI.Browser.downloads.rootFolder` (default `web`, behaviour unchanged): the folder the files of
  sites go under, `<rootFolder>/<domain>` (`BrowserFileSinksService::buildWebFolder()`, `getWebRootFolder()`; also the
  design tools' files). A relative path of at most two segments, no `..`, no slashes at the ends, letters, digits, `.`,
  `-`, `_`, a leading dot allowed (`.agent/web`: a hidden system folder of the drive), no segment ending in a dot
  (`web.`); an invalid value throws
  `InternalErrorException` naming the setting and the reason (`findInvalidWebRootFolderReason()`) wherever a site
  folder is built: a download tool call fails with that text before a job exists, a design tool's store fails, the
  worker run of a running page job fails (`handleFailedSlice()`: retried, FAILED with the reason after the fourth run);
  a value that is no string (an array, a number, a bool) throws the same way (`readWebRootFolderSetting()`, protected;
  only a missing or empty setting is `web`). A change applies to folders built afterwards: a running page job
  puts the pages it captures later and their assets under the new root. The answers name the real folders; tool
  descriptions, the agent skill and the references say `<web root>` instead of `web/`. Host note: the sink must accept
  the folder — ddd-clouddrive's browser sink up to 0.14.2 refuses a leading-dot segment and falls back to the site
  folder without the page subfolders. A copied `config/app/AI/Browser/downloads.php` may add the key (missing = `web`).
  Hosts that pin their agent surface regenerate it (tool descriptions). — README › "Web downloads", reference
  `web-downloads.md` › "Where the files land", › Configuration, › Troubleshooting.
- fix: the docblock of `BrowserDownloadWorkService::DEFAULT_PAGE_PARTS` is back on its constant; the role `text` is
  `BrowserDownloadFile::ROLE_TEXT`; the response DTO says it lists at most 10 pages.
- test(downloads): `BrowserDownloadAnswersTest` (facts in the answers, guidance per state, the drive-answered manifest,
  the fallback of old pages, a refused manifest, one limited lookup), `BrowserWebRootFolderTest` (also a trailing dot,
  a value that is no string), `BrowserDownloadBackgroundJobTest` (the background job and a refusal as facts, their
  texts in the platform note), integration
  `BrowserDownloadSavedPagesDatabaseTest` (MariaDB and PostgreSQL).

## 0.9.1

Host duty for multi-pod session deployments: add the `preStop` sleep (5 s) and raise `terminationGracePeriodSeconds`
to drain + 30 + 5 (635 with the default drain), as in `renderer/deploy/k8s/sessions/deployment.yaml`.

- fix(renderer): a pod that gets SIGTERM during its start no longer runs on until the end of the grace period. The
  entrypoint (PID 1 until it `exec`s node) dropped a signal while it waited for Xvfb, and node dropped one before
  `server.mjs` registered its handler at the end of its module body; node then started normally, took sessions and was
  killed only at the end of the grace period. Now a trap in `docker-entrypoint.sh` stops Xvfb and exits 0, and
  `lib/early-signals.mjs` (`takeOverSignals()`; preloaded with `node --import`, also the first import of `server.mjs`)
  holds a signal from node's first milliseconds until the server takes it over and handles it as a fresh one. A
  signal before the pod is ready ends it at once with 0: the start opens no further listener, takes no session, does
  not wait for a Chrome launch in progress (Patchright kills it on exit) and `/healthz` never reports ready again. —
  `renderer/README.md` › "Several session pods" (Signal during the start) and › "Image and runtime".
- fix(renderer): example manifest `renderer/deploy/k8s/sessions/deployment.yaml`: `lifecycle.preStop` sleeps 5 s before
  the SIGTERM, so the pod leaves the Service's endpoints before it drains (scaling down lost a request routed to a
  leaving pod); `terminationGracePeriodSeconds` 630 → 635. — `renderer/deploy/k8s/sessions/README.md` › Rules (Ending a
  pod), `renderer/README.md` › Host duties.
- test(renderer): `test/signals.test.mjs` (an early signal is held and handed over in order; the real server, stand-in
  sessions, ends with 0 on a signal while its modules load and while its "Chrome" starts — `RENDER_TEST_FAKE_CHROME_START_MS`
  delays the stand-in, `test/fixtures/signal-before-takeover.mjs` signals before the takeover), `test/entrypoint.test.mjs`
  (SIGTERM / SIGINT while the entrypoint waits for the display: exit 0 within 2 s, Xvfb stopped, node never started).

## 0.9.0

Breaking: the renderer's `sessionKey` has a new form, `<incarnation>.<secret>` (`^[0-9a-f]{16}\.[0-9a-f]{32}$`), and
the session role runs over several pods behind one Service. Sessions open at the update end with it (a key of the old
form answers `SESSION_GONE`); PHP keeps the key as opaque text and opens new sessions on the next navigation. Host
duties: deploy the renderer image before the PHP release as always; the first rollout of a multi-pod session
deployment replaces the old one; `RENDER_PEER_SERVICE` names the headless Service of the session pods (never the
ClusterIP Service); `RENDER_PEER_TOKEN` is set on every pod (required in peer mode: the start fails without it; a new
value means replacing all pods, never a rolling update) and, in addition, only session pods reach the peer port 8081
(NetworkPolicy); every pod has the same caller tokens;
`terminationGracePeriodSeconds` ≥ `RENDER_DRAIN_TIMEOUT_SECONDS` + 30; the cap `RENDER_MAX_SESSIONS_<CLASS>` holds per
pod (capacity = pods × cap). A single session pod without `RENDER_PEER_SERVICE` behaves as before apart from the key
form and the internal port 8081 it opens (keep it unrouted).

- feat(renderer): sessions over N pods without an external store. The session stays in the pod that opened it; its key
  names the pod (incarnation, 64 bit drawn at every start; the 128-bit secret keeps it unguessable). Any pod forwards a
  request for a session of another pod to that pod's internal peer port (`RENDER_PEER_PORT`, 8081; there the session
  routes are answered locally only), a create goes to a pod with room (most room first; `429` `all sessions of this
  caller are open on every pod` with `Retry-After: 60` when every pod is full). New causes and faults on the session
  routes: `SESSION_GONE` with `cause: podGone` (the holding pod is gone), `502` (the holder closed the connection or
  refused the peer token), `504` (no byte for 240 s). A key of up to 64 characters that does not fit the form answers
  `SESSION_GONE (unknown)` instead of 400. Peer table from DNS of the headless Service plus self-registration on
  `GET /peer/state` (authenticated by the required `RENDER_PEER_TOKEN`; only verified entries, at most 64, rounds every
  10 s, the first one at most about 2 s); no address from the caller ever becomes a forwarding target. A rediscovery
  inside its one-second gap waits for the rest of it instead of answering `podGone` for a pod that has just started.
  A placement tries the next candidate also when the connection breaks before the answer headers. — `renderer/README.md` › "Several session pods", README › "Renderer contract".
- feat(renderer): drain on SIGTERM in peer mode (`lib/peer/drain.mjs`, `createDrain()`): open sessions keep working,
  creates go elsewhere, the pod closes when empty or after `RENDER_DRAIN_TIMEOUT_SECONDS` (600); a second signal
  closes at once. A single pod closes at once as before. — `renderer/README.md` › "Several session pods" (Drain).
- feat(renderer): `/healthz` of the session roles adds `pod {incarnation}`, `caps`, `draining`, `peerService` and, in
  peer mode, `peers {seen, reachable, checkedAt}`; in peer mode 200 only after the first peer round (whatever it found),
  never dependent on peers afterwards, 200 while draining. `GET /metrics` on the peer port in Prometheus text
  (`lib/metrics.mjs`, `createMetrics()`): `renderer_sessions_open`, `renderer_sessions_cap`,
  `renderer_session_forwards_total`, `renderer_session_placements_total`, `renderer_session_refusals_total`,
  `renderer_peers_seen`, `renderer_peers_reachable`, `renderer_draining`; a placement whose pod stays silent counts as
  `timeout`, not `placed`. `count(name, labels, 0)` declares a counter series, so the counters with fixed labels show
  0 from the start. Answers of the peer port carry `X-Render-Incarnation`. — `renderer/README.md` › "Common contract",
  "Several session pods".
- feat(renderer): session times by env: `RENDER_SESSION_IDLE_SECONDS` (300, at least 30; with a waiting release
  `max(idle, 900)`), `RENDER_SESSION_MAX_SECONDS` (1800, at least the idle time); a bad value stops the start. The
  answer's `limits` carry the values in force. — `renderer/README.md` › "Environment", "Sessions".
- feat: `BrowserSessionAnswer::isBusy()` (HTTP 429 or `BUSY`). `BrowserDownloadWorkService::capturePage()` uses it on
  the navigation and the capture: a 429 (every session of the class open) no longer fails the page; it stays PENDING
  and the slice waits `AI.Browser.downloads.busyRetrySeconds`. — skill `references/web-downloads.md` › Worker.
- feat: `BrowserRendererHealth::$podIncarnation`, `$isDraining`, `$peersSeen`, `$peersReachable` (read tolerantly by
  `ArgusBrowserRendererHealth`, null when the renderer does not send them) and `missesPeers()`;
  `BrowserRendererService::checkDeployment()` reports `the answering pod reaches x of y peers (NetworkPolicy or token
  on the peer port, or a pod is starting)`; `app:agent-browser:check-renderer` names the answering pod (`BrowserCheckRenderer::buildPodLine()`)
  and adds the four fields to its JSON rows. — README › "Renderer contract" (Health), SKILL.md › Pieces (Renderer
  image) and › Symptom → where.
- feat: `BrowserSessionAnswer::isForwardingFailure()` (HTTP 502 or 504 of a renderer with several pods).
  `BrowserDownloadWorkService::capturePage()` treats it like a transport failure on the navigation and the capture: the
  page stays PENDING, the job waits (bounded by `stallTimeoutSeconds`) instead of failing the page. — skill
  `references/web-downloads.md` › Worker.
- docs: example manifests `renderer/deploy/k8s/sessions/` (Kustomize: Deployment with 3 replicas, rolling update with
  drain, ClusterIP and headless Service, PodDisruptionBudget, NetworkPolicy) with their README and the acceptance run.
- test(renderer): unit tests of the session key, routing, forwarding, peer table, placement, drain and metrics
  (`test/drain.test.mjs`, `test/metrics.test.mjs`, `test/peer.test.mjs`); container test with three pods
  (`test/integration/peers.test.mjs`); cluster acceptance in phases (`test/cluster/acceptance.mjs`, in the image, no
  dependencies; the token only from `RENDER_ACCEPTANCE_TOKEN`, keys never printed; a 429 at full occupancy counts as
  busy, an ordered pod delete drains before its sessions are gone). PHP: `BrowserRendererPodsTest`, the 429, 502 and
  504 cases of `BrowserDownloadJobTest`.

## 0.8.0

Breaking: a download job's lifecycle towards the conversation and its end report move to the background jobs of
`mgamadeus/ddd-agents` (needs ddd-agents 0.16.0 with `AgentBackgroundJob`; Composer `conflict` with ddd-agents
< 0.16.0). The host applies the schema diff (column `BrowserDownloads.reportedAt` dropped,
only after the code that no longer maps it is rolled out) and runs ddd-agents' transport `ai_background_jobs` with its
worker and the reaper cron.

- feat: each run section of a download job in the worker is a background job of the conversation (`AgentBackgroundJob`,
  kind `browser.download`, reference = the id of the `BrowserDownload`; a resume is a new background job of the same
  download). New `BrowserDownloadBackgroundJobProviderService` (provider: `readState()` marks a download without
  progress STALLED, `collectOutcome()` = `BrowserDownloadReportsService::buildReportText()` with the folder as
  `fullResultLocation`, `cancel()` = the stop hook, `describeLive()` = `pages 12 of 40, files 88 of 310`, and at the end
  the end state with the final counts, `done: pages 40 of 40, files 304 of 310`, `buildEndNote()`) and
  `BrowserDownloadBackgroundJobsService` (detach after the tool's window, start on resume, end, the agent's and the
  admin's stop). `BrowserDownload` keeps the data of the download and its resumable states STOPPED and STALLED.
- feat: a tool call works on its job only for ddd-agents' detach window, shared by the calls of one model step
  (`AgentBackgroundJobsService::findDetachWindowSecondsOfCall()`: what the calls before it in the same step left of
  `AI.backgroundJobs.detachWindowSeconds`, 30 s, at least 3 s; before 40 s of its own). Work left:
  `decideAdmission(…, 'browser.download', detachesRunningCall: true)`, `startJob()`, only then the worker run is queued.
  Refused (a sub-agent, a synchronous drive, no stored conversation, too many jobs) or the turn stopped meanwhile: no
  worker run, the download stays STOPPED with the reason `not moved to the background: …`, the answer says it is
  resumable. The answer of a detached job carries ddd-agents' sentence ("Still running in the background as job #N …").
- feat: exactly one end notification, written by ddd-agents: DONE ends the background job SUCCEEDED, FAILED (four failed
  slices, operator gone) FAILED, both wake the conversation. STALLED is notified too (as FAILED, it wakes), with the
  sentence how to resume; after `AI.backgroundJobs.maxRunSeconds` the background job ends TIMED_OUT and the download is
  STOPPED (resumable); the admin's stop (`BrowserDownloadsAdminService::stopDownload()`) ends it CANCELLED and notifies
  without waking (the reason stays "stopped by an administrator"); the agent's `getWebDownload stop` ends it CANCELLED
  without a notification (the answer says it). Both stops stamp the background job before the download is STOPPED, so a
  check in between cannot end it with a notification of its own. The end report is facts only ("Download dl-7 (…):
  stalled. …", plus `BrowserDownloadReportsService::RESUME_SENTENCE` for a stopped or stalled job); its reason is a
  marked passage (`BrowserDownloadReportsService::REASON_SOURCE`: a failed worker run quotes its error message, which can
  carry texts of the site).
- feat: stop hook. A stop, run cancel or deletion of the conversation stamps the background job; ddd-agents then calls
  the provider's `cancel()`, which stops the download (`BrowserDownloadsService::stopJob()` with the reason of the stop).
  A late stop hook of an older run section does not stop a download that a resume gave a newer job.
- fix: a running slice never writes over a stop. The state of a job (`state`, `reason`, `finishedAt`) changes only by
  conditional UPDATEs (new `BrowserDownloadsService::changeJobState()`, DQL for MariaDB and PostgreSQL); `saveJob()` of a
  stored row writes every other column (`WORK_COLUMNS`) and the reason only while the row is RUNNING. `stopJob()`,
  `finishJob()`, `abortJob()` and `resumeJob()` go through it; a slice whose end loses keeps the stored state.
- feat: the stall check runs with the background job's check (every 30 s at the latest) instead of once a day in
  `app:agent-browser:purge-sessions` (new `BrowserDownloadsService::markJobStalledIfWithoutProgress()`, conditional on
  `lastProgressAt`).
- fix: the answers of `saveWebFile`, `saveWebPage` and `saveWebSite` say where the paths are
  (`BrowserDownloadAnswersService::PATHS_SENTENCE`: in the own drive, as they are for `readDocument` and `viewImages`,
  `/workspace/<path>` in the shell, whose start folder is `work/<conversation>/`, where a bare path is not found); the
  skill `Agent.Web.Downloads` says the same.
- fix: `getWebDownload` `resume` (and the admin's resume, 409) of a job saved from the conversation's browser session
  whose session has ended or shows another page is refused with what to do instead
  (`BrowserDownloadsService::findResumeRefusal()`, `SESSION_ENDED_RESUME_REFUSAL`: save the page again with
  `saveWebPage`); a resume there made every open page fail. A job saved by address stays resumable without a session (it
  opens its own).
- feat: new `BrowserDownloadsService::stopJobByAdministrator()`, `resumeJobByAdministrator()` (409 also when ddd-agents
  refuses the new background job; the download stays STOPPED with the refusal), `endBackgroundJob()`,
  `ensureBackgroundJob()` (before each worker slice: a job whose background job ended is stopped; a job without one gets
  one), constants `STOPPED_BY_OPERATOR_REASON`, `STOPPED_BY_ADMINISTRATOR_REASON`, `STALLED_REASON_FORMAT`.
  `hasEndedBackgroundJob()` asks ddd-agents' `AgentBackgroundJobsService::hasJobOfReference()`.
- change: `BrowserDownloadsService::resumeJob()` answers `bool` (whether it resumed) instead of the job; `stopJob()`
  takes an optional reason. The answers name a stopped or stalled job as resumable
  (`BrowserDownloadAnswersService::buildStoppedLines()`, `RUNNING_SENTENCE`; the build methods take an optional
  background job sentence).
- removed: `BrowserDownload::$reportedAt` (column `reportedAt`), `BrowserDownloadsService::reportEndToConversation()`,
  `BrowserDownloadsService::markStalledJobs()`, `BrowserDownloadReportsService::reportEnd()`, the config key
  `AI.Browser.downloads.inlineBudgetSeconds`. The signal source `BrowserConversationSignalSource::BROWSER_DOWNLOAD_ENDED`
  is no longer written; the case stays so that stored signal rows stay readable.
- Stored rows: `BrowserDownloads.reportedAt` is no longer read; drop the column with the schema diff after the code is
  rolled out. A RUNNING download started before this change gets its background job at its next worker slice
  (`startJobOfConversation()`); ended downloads stay as they are. A RUNNING row whose worker chain is gone (no slice
  comes; no unreported background job) is marked STALLED by the daily purge run once it is past `stallTimeoutSeconds`
  (`BrowserDownloadsService::markStalledJobsWithoutWorker()`, at most 200 per run): a download that never had a
  background job and whose conversation still exists is reported once (a background job is started on the conversation
  first and ended FAILED at once, `BrowserDownloadBackgroundJobsService::markStalledDownloadWithoutBackgroundJob()`; if
  that start fails, the download stays RUNNING for the next pass); without a conversation, with a deleted one or after a
  reported job it stays STALLED without a report. Without ddd-agents the same pass marks stalls.
- change (web): the download detail screen no longer shows the row "Reported to the agent" and the type
  `BrowserDownload` drops `reportedAt` (the end report is the background job's of ddd-agents). The text key
  `Reported to the agent` (context `browser-download`) leaves `i18n-keys.json`.
- chore: `i18n/server-messages.json` rebuilt (`resumeJobByAdministrator()` throws the resume conflict too).
- docs: skill `ddd-module-agent-browser-specialist` (rule 10, `references/web-downloads.md` › Background jobs of
  ddd-agents), README › Web downloads and › Tests (`--testsuite integration`), agent skill `Agent.Web.Downloads` (30 s,
  notification on stall and time limit, stopped in a sub-agent, resume refused for an ended session).
- test: database suite `integration` (`tests/Integration`, a run of its own on ddd-agents' throwaway databases and test
  support, MariaDB and PostgreSQL): the conditional state writes, the save of a slice over a stop, the provider on the
  real background jobs (admission, start, end, one report), the check before a slice, the stall pass.
  `BrowserDownloadBackgroundJobTest` with ddd-agents' background jobs in memory (`tests/Fakes/Downloads/BackgroundJobs/`;
  the jobs' fake keeps the stored state apart from the objects).

## 0.7.4

- feat: headers of a gateway in front of the renderer: `AI.Browser.renderer.extraHeaders` / env
  `AGENT_BROWSER_RENDERER_EXTRA_HEADERS` (JSON object, e.g. `{"X-Gateway-Token": "…"}`), sent with every renderer call
  (session actions, page screenshots, the streamed file fetch, the health probe); the package's own headers win on a
  clash, in any case of the name (`BrowserRendererService::getExtraHeaders()`, `addExtraHeaders()`). `ArgusBrowserSessionAnswer::call()`,
  `ArgusBrowserRendererHealth::probe()` and `ArgusBrowserPageScreenshot::prepareCall()` take them as a new optional
  last argument. An application that copied `config/app/AI/Browser/renderer.php` adds the keys `extraHeaders` and
  `extraHeadersEnv` to its copy (a config file replaces the module's as a whole); a subclass that overrides
  `buildRequestHeaders()` without calling the parent adds `$this->extraHeaders` itself.

## 0.7.3

- fix: a worker slice reads and writes the job's own rows without row rights and acts as the job's operator; the
  drive sink writes in the operator's own USER call context (ddd-clouddrive 0.10 checks the operator's rights in the
  drive service; before, the slice reached the drive as SYSTEM).
- fix: a job whose operator no longer resolves (no account, the account gone) ends FAILED with
  `BrowserDownloadsService::NO_OPERATOR_REASON` and is reported to its conversation (new
  `BrowserDownloadsService::abortJob()`, no drive write); before, the slice ran on without rows it could see and ended
  DONE with zero counters.
- refactor: `BrowserDownloadHandler` is a thin dispatcher (auth context, load the job, `isRunning()`, one call); the
  slice lives in the new `BrowserDownloadsService::runWorkerSlice()` with the seams `findOperatorAccount()` and
  `actAsOperator()`. Tests: `BrowserDownloadOperatorTest`.

## 0.7.2

- Release of 0.7.1 with the renderer contract set to the release version (the tag v0.7.1 published to Packagist but
  stopped before npm and the renderer image: `BrowserRendererContract::CONTRACT_VERSION` still said 0.7.0). Same docs.

## 0.7.1

- docs: web downloads in the skill (`references/web-downloads.md`: tools, job model, worker and `max_retries: 0`, file
  sink contract, capture value objects, admin routes and screen exports, renderer 0.7.0); `knowledge-check.json`, gate
  `check --since v0.5.3` green.

## 0.7.0

Breaking: `BrowserFileSink` gains `findStoredFiles()` and `findFileStates()`; the package id
`agent.web.browserDesignAssets` is now `agent.web.browserDesign.assets` (no alias, `renames.json`). Needs
`mgamadeus/ddd-agents` 0.13 and, with a drive, `mgamadeus/ddd-clouddrive` 0.8. The PHP needs the renderer image 0.7.0.

- **Web downloads.** `saveWebPage`, `saveWebSite` (crawl with page and depth caps and a path prefix), `saveWebFile`
  and `getWebDownload` (skill `Agent.Web.Downloads`, package id `agent.web.downloads`, `AgentWebDownloadsMCPPackage`)
  store pages, sites and files into the host's file sink: inline or as a background job (`BrowserDownload`,
  `BrowserDownloadPage`, `BrowserDownloadFile`; `BrowserDownloadMessage` with one time slice per message, resume at
  the page and the file offset, slice retries after 60 s / 5 min / 15 min, then FAILED). Folders and names,
  `manifest.json`, `page.md`, screenshot parts; dedupe by the sink's hash without fetching; 404, 500 and quarantine
  keep the job going; file states `scanPending`, `locked` and `quarantined`. A host without a file sink is not offered
  the tools.
- **Admin.** Download routes in `BrowserSessionsControllerTrait` (`GET /downloads`, `GET /downloads/{id}`,
  `GET /downloads/{id}/files`, `POST …/stop`, `POST …/resume`; a wrong state answers 409) and the screens
  `BrowserDownloadsScreen` and `BrowserDownloadDetailScreen`; `i18n/server-messages.json`.
- **Renderer (contract 0.7.0).** `capture` (text, HTML, screenshot parts, logo and image list, kept under an id),
  `files`, a streamed `fetch` with an offset, `features` in `/healthz`, `capture-select`; the entrypoint clears a stale
  Xvfb lock; Chrome runs without the back-forward cache. PHP: streaming fetch into a file with constant memory.
- Purge: `BrowserPurgeSessions` marks stalled jobs and deletes ended jobs after the retention period.
- `app:agent:check-installation` requires the three download tables while `Agent.Web.Downloads` is bound.

What an application changes:
- A host `BrowserFileSink` implements `findStoredFiles(BrowserFilesToStore, …)` and `findFileStates(BrowserStoredFiles, …)`
  (the clouddrive sink does from 0.8.0).
- A host that binds `agent.web.browserDesignAssets` by id binds `agent.web.browserDesign.assets`.
- To offer the downloads: bind `Agent.Web.Downloads`, create the tables `BrowserDownloads`, `BrowserDownloadPages`,
  `BrowserDownloadFiles`, route `BrowserDownloadMessage` to its own transport with `max_retries: 0` (the handler never
  rethrows) and run a consumer, and run the renderer image 0.7.0 first.

## 0.6.1

- Release of 0.6.0 on npm and as renderer image as well: the tag v0.6.0 did not publish them (`renderer/package.json`
  still named 0.5.3). The renderer contract is 0.6.1. No code change; `mgamadeus/ddd-agent-browser` 0.6.0 and 0.6.1 are
  the same code.

## 0.6.0

Breaking: the tool package class is renamed.

- `BrowserSessionMCPPackage` → `AgentWebBrowserMCPPackage`, named by its skill `Agent.Web.Browser` (`renames.json`).
- `Agent.Web.BrowserDesign` is a sub-skill of `Agent.Web.Search` and `Agent.Web.Browser`; the browser skill is a
  sub-skill of `Agent.Web.Search` (with `mgamadeus/ddd-agents` ^0.12.0).

### What an application changes

- Replace `BrowserSessionMCPPackage` in `skillPackages.php`, overrides and subclasses.

## 0.5.3

- The content of 0.5.2 (session table conditions for ddd-agents' installation check), released again with the
  web package's i18n manifest regenerated: the 0.5.2 release stopped before the npm package and the renderer image.

## 0.5.2

- With ddd-agents 0.5.0 or later, `app:agent:check-installation` requires the tables `BrowserSessions` and
  `BrowserSessionEvents` only while interactive sessions are switched on (`AI.Browser.sessions.enabled`, default
  off): `BrowserFeatureTableConditionProviderService` (namespace `Services\Browser\Installation`, registered only
  beside ddd-agents' `AgentFeatureTableConditionProvider`). Before, a host with sessions off got the two tables as
  BLOCKING missing tables. Nothing else changes; older ddd-agents versions are unaffected.

## 0.5.1

- Screenshot call hooks named as the binding method list: `buildLoadEndpoint(?string $baseUrl)` (replaces 0.5.0's
  `buildRendererEndpoint()`), `buildRequestBody()` (the body sent; default `buildRendererBody()`, which stays),
  `findContentOfAnswer()` (the base64 PNG of an answer; `mapRendererResponse()` stays as the whole-mapping hook on top
  of it). 0.5.0 was out for minutes; a subclass written against `buildRendererEndpoint()` renames it.
- Fix: the failure-reason hooks are reached — `BrowserAgentPagesService::capturePageScreenshot()` calls
  `findFailureReasonOfTransportError()` on the loader's class instead of the package class.
- Fix: a subclass without its own `#[ArgusLoad]` (attributes are not inherited) gets the package's cache (memory, ten
  minutes per URL and viewport) in `prepareCall()`; in 0.5.0 it ran uncached and every part rendered the page again.
- Health: with an application's call class, `checkDeployments()` lists the row `pageScreenshots` (endpoint, note
  "application call class …, not probed", no request); no fault unless the class says it is not available, so
  `app:agent-browser:check-renderer` and the admin `GET /renderer` pass without a renderer. Hook
  `BrowserRendererService::checkPageScreenshotCall()`; `BrowserRendererDeploymentCheck::$note`, also in the command's
  JSON and table.
- README › "Customising the renderer call": hook table, `#[ArgusLoad]` inheritance, reasons (package vocabulary only),
  health; contract test with a snake_case API on a relative endpoint, internal call, `{status, content}` answer, end to
  end through the page tools.
- No renderer change; `CONTRACT_VERSION` 0.5.1.
- Host steps: none.

## 0.5.0

- The page screenshot call `ArgusBrowserPageScreenshot` is an override point: `BrowserRendererService` builds it with
  `newInstance()`, so an application's same-path subclass replaces it for every page tool, and the call is cut into
  documented hooks, one per concern: `isRenderingAvailable()`, `buildRendererEndpoint()`, `isExternalCall()`,
  `buildRequestHeaders()`, `buildRendererBody()`, `mapRendererResponse()`, `findFailureReasonOfAnswer()`. A host can
  take its screenshots from another service (other endpoint, internal Argus auth, other body and answer) without a
  renderer. README › "Customising the renderer call".
- New `BrowserRendererService::isPageRenderingAvailable()` (asks the call); `BrowserAgentPagesService::isPageRenderingAvailable()`
  and the tool's availability use it. `createPageScreenshotCall()` answers null when the call is not available;
  `prepareCall()` accepts a null base URL (= the configured one).
- `BrowserPageScreenshot`: reason constants `REASON_*`, optional page facts `finalUrl`, `title`, `pageHttpStatusCode`,
  `consentPlatform`, `consentAction` (filled from the renderer's answer).
- The page tools refuse a capture that is not a PNG by its magic bytes (`UNSUPPORTED_TYPE`) before the decoder,
  whatever call produced it. The capability-off sentence says "no page renderer is configured".
- Fix: `AI.Browser.renderer.screenshotTimeoutSeconds` now reaches the HTTP client (only the attribute's 40 s did).
- No renderer change; `CONTRACT_VERSION` 0.5.0 follows the package version.
- Host steps: none.

## 0.4.4

- Release of the npm package `@mgamadeus/ddd-agent-browser` at the package version: the 0.4.3 tag published the
  Composer package and the renderer image, but its npm job stopped on the stale text manifest `web/i18n-keys.json`
  (it carries the version), so npm has no 0.4.3. Contents as 0.4.3, `CONTRACT_VERSION` 0.4.4.
- Host steps: none.

## 0.4.3

- New `DDD\Domain\AI\Entities\Browser\BrowserAISkill` with the names of the package's agent skills, as ddd-agents'
  `AISkill::AGENT_*`: `AGENT_WEB_PAGES` (`Agent.Web.Pages`), `AGENT_WEB_BROWSER` (`Agent.Web.Browser`),
  `AGENT_WEB_BROWSER_DESIGN` (`Agent.Web.BrowserDesign`). A host can name them in `skillPackages.php` and
  `subSkillNames` instead of the literals. Additive: the literals keep working, skill names unchanged. A test checks
  that every constant names a shipped skill file. README › "Installation" uses the constants.
- No renderer change; `CONTRACT_VERSION` 0.4.3 follows the package version.
- Host steps: none.

## 0.4.2

- npm `./screen`: the conversation link of `BrowserSessionsScreen` and `BrowserSessionDetailScreen` renders with the
  host's router link (the link component of `AdminUiProvider.linkComponent`, or the screens' new `linkComponent` prop)
  instead of a plain `<a>`, so it opens the conversation inside the admin app without a full page load. Without a link
  component it stays a plain link. New export `BrowserConversationLink`.
- Host steps: none when `AdminUiProvider.linkComponent` is set; otherwise pass `linkComponent` to the screens.

## 0.4.1

- The renderer's private `renderer/package.json` is named `ddd-agent-browser-renderer` and carries the release version
  (was `ddd-browser-renderer` `0.1.0-rc.2`); the release workflow now also checks it against the tag. The renderer
  README names the image `ghcr.io/ddd-framework/ddd-agent-browser-renderer`, which the release has built all along.
  Renderer code unchanged, contract unchanged apart from its version.
- `BrowserPageScreenshotPart::SLICE_HEIGHT_PX`: the comment names both scaling rules (OpenAI by the short side,
  Anthropic by the long edge); 2000 px fits both.
- Host steps: none.

## 0.4.0

- **Admin side**: the controller trait `DDD\Presentation\Api\Admin\Browser\BrowserSessionsControllerTrait` with the access hook
  `throwForbiddenUnlessBrowserAccessAllowed()` and its DTOs (`…\Admin\Browser\Dtos\`): the sessions (newest first,
  filter by status, conversation, account; paging with `hasMore`), one session, its log, closing an open session with
  an optional reason, and the renderer check. Service `BrowserSessionsAdminService` (public). README › "Admin".
- Closing by an operator: the renderer closes the context when the session holds one (an unreachable renderer ends it
  after its idle time; the row is closed anyway), the session ends `CLOSED`, the log entry `CLOSED` with tool `admin`
  names the reason and the renderer's answer; a session no longer open answers 409.
- The renderer check moved into `BrowserRendererService::checkDeployments()` / `checkDeployment()` with the ObjectSet
  `BrowserRendererDeploymentChecks` (`areAllHealthy()`); `app:agent-browser:check-renderer` uses it, its output is
  unchanged.
- **npm package `@mgamadeus/ddd-agent-browser`** (new, `web/`, same version as the Composer package): the RTK Query
  client `createBrowserApi`, the payload types, `createStaticBrowserApi`, and the screens (`./screen`)
  `BrowserSessionsScreen` (renderer card, status filter, paging, close), `BrowserSessionDetailScreen` (facts and
  session log), `BrowserRendererCard`, `useCloseBrowserSession`; text manifest `./i18n-keys.json`. Peers
  `@mgamadeus/ddd-admin-ui` ≥ 0.7.0 < 1, `@mgamadeus/ddd-web` ≥ 0.13.0 < 1, React 19. Released by the same tag
  (trusted publishing).
- No renderer change. `CONTRACT_VERSION` 0.4.0 follows the package version; 0.2.x and 0.3.x renderers stay compatible.
- What a host does: nothing to stay as before. For the admin screen: mount the trait (README › "Admin"), restrict the
  path, add the npm package and the screens.

## 0.3.0

- **Page reader of the web research** (`DDD\Domain\AI\Services\Browser\PageText\BrowserWebPageTextSourceService`):
  the `WebPageTextSource` of ddd-agents 0.3.1, registered by the port's tag and loaded only when the port exists
  (`getNamespacesRequiringClasses`). Switched on by `AI.Browser.pageText.enabled` (new file
  `config/app/AI/Browser/pageText.php`, default **false**: nothing changes until a host turns it on). Then the
  agent's `getWebPageAsMarkdown` reads pages over HTTP first (`GuardedHttpFetchService`, HTML parsed by `SafeXml`)
  and, with `render` `auto`, again in the browser renderer's session deployment when the text is thin (fewer than
  `thinPageMinCharacters`), a bot challenge or no page; `always` reads in the browser first, `never` only over HTTP.
  Each page names its reader in `WebPageMarkdown::$fetchedVia` (`http` / `browser`); successful reads are cached for
  `cacheTtlSeconds`.
- `BrowserHtmlMarkdownService` (HTML of a page as markdown for a model: main region, headings, lists, absolute links,
  tables, code; no scripts, navigation, footers, forms, pictures) and the value object `BrowserPageText`.
- Fix: a snapshot cursor reaches the renderer as a whole number (`BrowserSessionRequest::toRendererBody()`); the
  model and the answers hand it on as a string, which the renderer refused with a 400 ("cursor must be a whole
  number"), so `browserSnapshot` could not page further.
- No renderer change: the browser read uses the existing session routes (`navigate`, `snapshot` mode `text`,
  `close`). `CONTRACT_VERSION` 0.3.0 follows the package version; a 0.2.x renderer stays compatible.
- Development dependency and suggestion: ddd-agents ^0.3.1. With an older ddd-agents the page reader is not loaded;
  everything else works as in 0.2.2.
- What a host does: nothing to stay as before. To use the reader: copy `pageText.php` into
  `config/app/AI/Browser/` with `enabled` true (the session endpoint of the renderer is needed for the browser
  read; without it, pages are read over HTTP only).

## 0.2.2

- **Rights declared by the package** (`DDD\Domain\AI\Entities\Browser\BrowserAccountRights`): the session and design
  packages require `useBrowser`, the page screenshot `useWeb` (`#[MCPRequiresAccountRights]`), and the skills
  `Agent.Web.Browser`, `Agent.Web.BrowserDesign` and `Agent.Web.Pages` name the same right in `requiredAccountRights`.
  With ddd-agents 0.3 the default mapping (`AI.accountRights`) gives `useBrowser` to the superadmins and `useWeb` to
  every account that may talk to the agent. With ddd-agents below 0.3 the default entitlement service answers no
  rights and every gate passes, as before.
- What a host does: map both names when it has its own rights model; drop the same-path subclasses of the three
  packages that only added a right of the host's own.
- `BrowserRendererContract::CONTRACT_VERSION` 0.2.2 (no change of the HTTP contract; a 0.2.x renderer stays compatible).

## 0.2.1

- A host file sink that throws no longer ends the request in a fatal error: `BrowserFileSinksService::storeFile()`
  refuses the file ("the file could not be stored") and logs the reason (`logFileSinkFailure()`); the catch branch
  called a logger method the service does not have.

## 0.2.0

The package is renamed: `mgamadeus/ddd-browser` → **`mgamadeus/ddd-agent-browser`** (repository
`ddd-framework/ddd-agent-browser`; GitHub redirects the old URL). Breaking: names, namespaces, config path, env names,
skill names and package ids change. Tables and class names keep `Browser*`; stored rows need no change.

- **Page tools** (`Agent.Web.Pages`, package `agent.web.pages`, `BrowserPagesMCPPackage`): `getWebPageAsScreenshot`
  moved here from ddd-agents (`Web.PageView`), now on the renderer's stateless route `POST /webPageRenderer/screenshot`
  (`ArgusBrowserPageScreenshot`, `BrowserAgentPagesService`, `BrowserPageScreenshot`, `BrowserPageScreenshotPart`).
  Same behaviour: parts of 4,000 px as two pictures, the tall-window retry for pages that block scrolling, the
  describe-before-next-part refusal, ten minutes of memory cache per URL and viewport, non-public hosts refused before
  the call. New config `AI.Browser.renderer.screenshotTimeoutSeconds` (40). Available while a stateless endpoint is
  configured; no session, consent or staff account needed. The tool keeps its global name: a host binds either this
  package or ddd-agents' `agent.webPageScreenshot`, never both (ddd-agents removes its own in 0.3.0). No Composer
  `conflict` is declared: the module is meant to run beside ddd-agents 0.1.x.
- Module class `DDD\Modules\AgentBrowser\AgentBrowserModule` (was `DDD\Modules\Browser\BrowserModule`).
- PHP in the AI domain: `DDD\Domain\Browser\{Entities,Services,Repo}\…` → `DDD\Domain\AI\{Entities,Services,Repo}\Browser\…`
  (e.g. `DDD\Domain\AI\Services\Browser\BrowserFileSink`, `…\Services\Browser\BrowserAccessService`,
  `…\Services\Browser\Agents\BrowserAgentSessionsService`). The `DB*Model` files are regenerated.
- Config `config/app/Browser/` → `config/app/AI/Browser/` (keys `Browser.*` → `AI.Browser.*`).
- Env `BROWSER_RENDERER_ENDPOINT`, `BROWSER_RENDERER_SESSION_ENDPOINT`, `BROWSER_RENDERER_TOKEN` →
  `AGENT_BROWSER_RENDERER_ENDPOINT`, `AGENT_BROWSER_RENDERER_SESSION_ENDPOINT`, `AGENT_BROWSER_RENDERER_TOKEN` (read in
  `config/app/AI/Browser/renderer.php`; a host keeps the old names by overriding the `*Env` keys in its copy).
- Skills `Browser.Session` → `Agent.Web.Browser` (names `Agent.Web.BrowserDesign` as its sub-skill), `Browser.Design` →
  `Agent.Web.BrowserDesign` (a sub-skill now), new `Agent.Web.Pages` (a sub-skill a host lists in its web search
  skill). Files in `config/app/AI/Skills/Agent/Web/`. Package ids `browser.session` → `agent.web.browser`,
  `browser.design` → `agent.web.browserDesign`, new `agent.web.pages`; bind by class.
- Console `app:agent-browser:check-renderer`, `app:agent-browser:purge-sessions`; the former `app:browser:*` names stay as
  aliases.
- Renderer image `ghcr.io/ddd-framework/ddd-agent-browser-renderer:<version>` (was `ddd-browser-renderer`); renderer code
  unchanged. `BrowserRendererContract::CONTRACT_VERSION` 0.2.0 (minimum stays 0.1.0: a 0.1.0 renderer serves this
  release).

**Host migration:**

1. Composer: replace `mgamadeus/ddd-browser` with `mgamadeus/ddd-agent-browser` `^0.2.0`.
2. Move `config/app/Browser/*` to `config/app/AI/Browser/` and every `Config::get('Browser.…')` to `AI.Browser.…`.
3. Rename the env variables (or keep the old ones through the `*Env` keys of the host's `renderer.php`).
4. Replace `DDD\Domain\Browser\…` imports and same-path subclasses (e.g. of `BrowserAccessService`, a
   `BrowserFileSink`, MCP package subclasses) by their `DDD\Domain\AI\…\Browser\…` paths; `services.yaml` entries likewise.
5. `skillPackages.php`: `'Agent.Web.Browser' => [BrowserSessionMCPPackage::class]`,
   `'Agent.Web.BrowserDesign' => [BrowserDesignMCPPackage::class]`, `'Agent.Web.Pages' => [BrowserPagesMCPPackage::class]`;
   in the web search skill's `subSkillNames` replace `Web.PageView` by `Agent.Web.Pages` and drop its binding;
   `skillRequirements.php` and evaluation files use the new skill names.
6. Crons and deploy hooks may keep `app:browser:*` (aliases); new entries use `app:agent-browser:*`.
7. Regenerate the Doctrine models (`app:generate-doctrine-models-for-entities`, run by composer's `post-update-cmd`).
8. Renderer deployments: switch to the image `ghcr.io/ddd-framework/ddd-agent-browser-renderer:0.2.0` (the old image
   keeps working with this release).

## 0.1.0

- First regular release: content as 0.1.0-rc.4; renderer image `ghcr.io/ddd-framework/ddd-browser-renderer:0.1.0`.
  From here on: patch for fixes, minor for features and, before 1.0, breaking changes.

## 0.1.0-rc.4

- Renderer image with the logo export as the page shows it: `logo.png` is a transparent RGBA cut of the logo,
  `logo.svg` is self-contained (its background shape, inlined colours), the new `logo-on-dark.svg`; design tokens gain
  `logo.onDarkFile` and `logo.logoBackground`; the border colour skips colours invisible on the background.
- PHP side: unchanged behaviour — asset names and the tokens pass through as the renderer sends them; the file sink
  documentation names `logo-on-dark.svg`.

## 0.1.0-rc.3

- First renderer image: the release workflow builds `renderer/` for `linux/amd64` with the build secret `github_token`
  (the Camoufox fetch asks the GitHub API) and pushes `ghcr.io/ddd-framework/ddd-browser-renderer:<version>`.
- Contract batch 2 (renderer README):
  - every reason becomes a tool sentence with the next move (`NOT_A_FIELD`, `INVALID_OPTION`, `RELEASE_INVALID`,
    `ACTION_FAILED`, `ACTION_TIMEOUT`, `TAB_LIMIT`, `NO_SUCH_TAB`, `LIMIT_REACHED`, `OUT_OF_RANGE`, `NO_PAGE`,
    `UNSUPPORTED_FRAME`, `BUSY`, `UNRESOLVABLE`, `TOO_MANY_REDIRECTS`, `FETCH_FAILED`); `SESSION_GONE` names its `cause`;
  - `act` reads `newTabs[]`, `dialogs[]`, `releaseUsed`; a `submissions[].kind: dropped` (script request with typed
    text to another site, no release token) is reported as dropped for good and asks nobody;
  - refs may carry a frame prefix (`f3e12`, `BrowserRendererContract::REF_PATTERN`), checked before the call;
  - design `tokens` pass through unchanged as `design-tokens.json`; files of a site go to the sink folder
    `web/<domain>` (`BrowserFileToStore::$targetFolder`) under the renderer's names (`logo.svg`, `logo.png`,
    `logo-original.<ext>`, `stylesheet-NN-<name>.css`, `screenshot-viewport.png`, `screenshot-page.jpg`,
    `font-<name>`).
- Timeouts: PHP waits up to 65 s per session action (`sessionActionTimeoutSeconds`, was 40; the renderer allows 45 s
  for navigate and 60 s for analyse); tool ceilings 80 s, 140 s for tools that may call twice, 90 s for the asset
  export.
- Removed `Browser.renderer.fetchTimeoutSeconds`: the renderer has no `/browser/fetch`; asset bytes come only through
  `analyse assets`.
- `app:browser:check-renderer` accepts a full tag (`0.1.0-rc.3`) by semver compatibility (same major, core ≥ minimum).

## 0.1.0-rc.2

- The Doctrine models `DBBrowserSessionModel` and `DBBrowserSessionEventModel` are now the generator's output
  (`app:generate-doctrine-models-for-entities` in a host with the module installed); no column changed.
- Tests: every tool builds its ddd-agents schema (`ToolDefinitions`): typed parameters, string lists as `items`,
  nothing injected leaks, at most 900 estimated tokens per tool (today 77–268); the skill files pass the ddd-agents
  skill-file lint.

## 0.1.0-rc.1

First release: interactive browser sessions and design reading on the browser renderer.

- Module `DDD\Modules\Browser\BrowserModule`; config `Browser.renderer`, `Browser.sessions`, `Browser.files`.
- Renderer contract 0.1.0 (`BrowserRendererContract`, README › "Renderer contract"): `/healthz` with contract version
  and role, the session routes `/browser/session/{open,navigate,snapshot,act,screenshot,tabs,analyse,log,close}`, the
  caller token `X-Render-Token`, 429 with `Retry-After`, `CONSENT_REQUIRED` with one-time release tokens.
- Entities `BrowserSession` and `BrowserSessionEvent` (tables `BrowserSessions`, `BrowserSessionEvents`; add them
  through the schema diff); admins read every session, other accounts their own.
- Agent tools (with ddd-agents ≥ 0.1.37): package `browser.session` (`browserNavigate`, `browserSnapshot`,
  `browserClick`, `browserType`, `browserSelectOption`, `browserPressKey`, `browserScroll`, `browserScreenshot`,
  `browserTabs`, `browserClose`) and `browser.design` (`browserExtractDesign`, `browserInspect`,
  `browserExportAssets`); skills `Browser.Session` and `Browser.Design` (the host binds them).
- Safety: staff only by default (`BrowserAccessService`), URL and typed-text origin rules with the operator's consent,
  submissions only after the operator's yes and once, no private addresses (checked before the call and in the
  renderer), page text inside untrusted marks, screenshots decoded through `RasterImageDecoder`, foreign files only
  through the host's `BrowserFileSink` with the type read from the bytes.
- Console: `app:browser:check-renderer`, `app:browser:purge-sessions`.
- Release workflow: one tag releases the Composer package and the private image
  `ghcr.io/ddd-framework/ddd-browser-renderer:<version>` from `renderer/`.
