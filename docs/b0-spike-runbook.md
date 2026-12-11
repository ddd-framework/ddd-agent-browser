# B0 spike: what only the cluster can show

The 1.1.0 hardening of the renderer is tested with real Chrome under runc (`renderer/test/container/run.sh`). What
gVisor changes cannot be tested on a developer machine. This runbook collects it on a dev cluster with gVisor, in one
pass, before a host turns on `RENDER_CHROME_SANDBOX=1` or the egress proxy in production, and before the multi-tenant
start checks of a later release depend on it.

Nothing here touches production. Run it in a dev namespace with the 1.1.0 image.

## Setup

1. Deploy the session Deployment of `renderer/deploy/k8s/sessions/` with one replica, `runtimeClassName: gvisor` and
   `RENDER_CHROME_SANDBOX=1`. Use the pod's usual seccomp profile (RuntimeDefault where the namespace enforces Pod
   Security `restricted`). For the proxy part, also deploy `egress-proxy/deploy/k8s/` and set the
   `RENDER_EGRESS_PROXY_*` variables, the mounted key, and `network-policy-egress-proxy.yaml`. Without the proxy the
   proxy section is skipped.
2. Wait until the pod is ready. If it crash-loops, the log line `Chrome started without its sandbox …` names the
   reasons. Copy them into the result (section "Sandbox" below); that already answers the main question.
3. Run the spike in the pod:

   ```bash
   kubectl -n <ns> exec <pod> -- env XAUTHORITY=/tmp/.Xauthority \
     node /app/test/cluster/b0-spike.mjs --token-file /var/run/secrets/browser-renderer/prod --pages 5 > b0.json
   # the OOM step last, on its own: the pod may not survive it
   kubectl -n <ns> exec <pod> -- env XAUTHORITY=/tmp/.Xauthority \
     node /app/test/cluster/b0-spike.mjs --token-file /var/run/secrets/browser-renderer/prod --oom > b0-oom.json
   kubectl -n <ns> get pod <pod> -o jsonpath='{.status.containerStatuses[0].lastState}'
   ```

   The script prints one JSON report and sends nothing anywhere. It launches a second, headed Chrome of its own beside
   the server's, so the pod needs the memory of a few extra pages.

4. Also read the server's own Chrome after a page was opened (the script's `server` section does this with
   `--token-file`), then `GET /healthz` again after 60 s. The state must stay `on` and `rendererOomScore.state` must be
   `applied`.

## What to read, and what it decides

| Item | Report field | Expected (go) | If not |
|---|---|---|---|
| Chrome's sandbox under gVisor with the pod's profile | `sandbox.state`, `sandbox.reasons`, `server.health.chromeSandboxState` | `on` | Under RuntimeDefault, a `mismatch` naming the browser process filtered means runsc applies the pod profile inside the sandbox (`--oci-seccomp`). Turn that flag off for the RuntimeClass, or use `seccompProfile: Unconfined` where Pod Security allows it |
| Namespaces readable under gVisor | `server.processes[].namespaces`, `sandbox.processes[].namespaces` | `pid:[…]`, `net:[…]`, `user:[…]` links readable; each renderer's pid, net and user differ from the browser's | An `unreadable (…)` link makes 1.1.0 report `mismatch` (an unreadable namespace counts as shared) and the pod ends its start. Report it: the check needs a gVisor rule before `=1` can be used there |
| Seccomp fields under gVisor | `server.processes[].seccomp`, `seccompFilters`, `nsPid` | browser `0`, renderers `2`; `Seccomp_filters` and `NSpid` absent (gVisor names neither) | A browser process with `2` is the `--oci-seccomp` case above |
| First renderer after an idle start | `server.processes` before and after a page | Without a page there is no `--type=renderer` process, and the state is still `on`. That is intended: the start judged the renderer of its own probe page. Every later renderer is read every 30 s, and a renderer without its sandbox in two reads in a row ends the pod | Nothing: just check the renderer of the opened page shows `seccomp 2` and its own namespaces |
| Per-context proxy auth, every request kind | `proxy.kinds` | `page`, `fetch`, `dedicatedWorker`, `nestedWorker` read `authenticated`; `proxyCounts` show the WebSocket `connect` and the prefetch and iframe requests under the test tenant; no `outcome="unauthenticated"` count | A request kind without the credential gets a 407 that nobody answers. Name the kind: the per-context proxy cannot carry it, and the 1.2.0 tenant pinning has to work around it |
| `<-loopback>` under gVisor | `proxy.literals` | every literal answers 403 with `proxyRefusal: true` (the proxy refused it, it never reached the pod's loopback) | A 200, or an error without `proxyRefusal`, means Chrome sent a loopback literal directly. That is a stop |
| `SharedWorker` | `proxy.kinds.sharedWorker` | `undefined` | — |
| Heap and Wasm caps | `caps.heapAbove512MiB`, `caps.wasmAbove64MiB` | `renderer crashed at the heap cap`, `RangeError` | The V8 flags do not reach the renderer under gVisor: report it |
| Per-renderer native allowance | `caps.nativeAllowanceSamples` | renderer RSS minus JS heap at 0, 64, 256 MiB of canvas and buffers | Enter the measured allowance into the plan's memory budget; the caps bound only the JS heap and Wasm memory |
| OOM behaviour | `b0-oom.json` `oom.events`, the pod's `lastState` | renderers crash one by one (`renderer of page N crashed`) and the pod keeps running | `lastState.terminated.reason: OOMKilled` means gVisor ends the whole pod on a pod-wide OOM, and `oom_score_adj` 1000 does not help there. Size the limits with `nativeAllowance × pages` |
| Focus emulation on headed pages | `focus.withoutEmulation`, `focus.withEmulation` | with emulation, the watched page records no `blur` or `visibilitychange` caused by the other window | The plan's focus-emulation step does not hold on a headed Chrome in Xvfb under gVisor |
| Per-context download directory | `downloads` | `setDownloadBehavior: accepted`, the file in `filesInPerContextDirectory`, `playwrightPath` set | If Playwright loses the file (no `playwrightPath`), the renderer keeps the shared 0700 directory with GUID names (the 1.1.0 behaviour) |
| Idle and loaded pod memory | `runtime.memoryIdle.currentBytes`, `memory.idleBytes`, `memory.loadedBytes`, `memory.chromeRssKb` | — | Record the numbers. Measured before: an idle 1.0.4 pod under gVisor with RuntimeDefault used 949 and 953 MiB (about 330 MiB under runc) |

## Known measurements (1.0.4, gVisor, RuntimeDefault)

- The pod started with `RENDER_CHROME_SANDBOX=1`, state `on`, Chrome 159.0.8154.58, idle 949 and 953 MiB, no restarts.
  runsc ran without `--oci-seccomp`, so the pod's RuntimeDefault profile stayed on the host side.
- `/proc/<pid>/status` under gVisor shows `PPid` and `Seccomp`, but no `NSpid` and no `Seccomp_filters`.
- An idle pod with no page open: 11 Chrome processes, none with `--no-sandbox`.
  - `Seccomp: 0`: the browser (PPid 1), crashpad (×2), the zygotes (one with `--no-zygote-sandbox`), the gpu-process,
    and the network utility.
  - `Seccomp: 2`: the on_device_model utility, the broker, and the storage utility.
  - No `--type=renderer` process.
- A Namespace that enforces Pod Security `restricted` refuses `seccompProfile: Unconfined`.

## Report back

Send the two JSON files and the `lastState` line to the package maintainers. For each row above, give go or no-go. The
1.2.0 multi-tenant start checks are built on that answer.
