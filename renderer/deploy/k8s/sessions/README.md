# Session renderer over several pods (example manifests)

A Kustomize base to copy into the host's overlay: Deployment `browser-renderer-sessions` (`RENDER_ROLE=session`, 3
replicas), Service `browser-renderer-sessions` (ClusterIP, 8080: the PHP module's session endpoint), headless Service
`browser-renderer-sessions-peers` (8081: how the pods find each other), PodDisruptionBudget, NetworkPolicy. How it works:
`renderer/README.md` › "Several session pods".

The overlay sets the namespace, `images[].newTag`, the Secret `browser-renderer-tokens` (keys `prod`: the caller token,
`peer`: the required peer token, `metrics`: the token of the scrape job; never rendered here), `RENDER_MAX_SESSIONS_<CLASS>`, the callers' namespace and labels in `network-policy.yaml`, the
metrics scraper's namespace and the resources (the example: requests 1 CPU / 4 GiB, limits 2 CPU / 6 GiB, `/tmp`
`sizeLimit` 2 GiB; measure with the host's own load).

## Rules

- **First rollout = replacement.** Remove the old session deployment and create this one; every open session ends (the
  key form changed). PHP opens new sessions on the next navigation.
- **Capacity:** the cap `RENDER_MAX_SESSIONS_<CLASS>` holds per pod and class, the total is replicas × cap. Without
  `RENDER_TOKENS_*` the only class is `dev`.
- **`RENDER_PEER_SERVICE`** is always the name of the headless Service, never the ClusterIP Service: through the
  ClusterIP a pod could reach itself with a rewritten source address.
- **Peer token, then NetworkPolicy:** `RENDER_PEER_TOKEN` (Secret key `peer`) is required in peer mode — a pod without
  it does not start. In addition only the session pods reach port 8081 (the NetworkPolicy), plus the metrics scraper for
  `GET /metrics` (no peer token there, but `Authorization: Bearer <RENDER_METRICS_TOKEN>`; Prometheus:
  `authorization: {credentials_file: …}` in the scrape job; without the token only a request from inside the pod reads
  them). Never route 8081 from outside. A new peer token is a **replacement** of all
  pods (scale to 0, then up, or delete and apply), never a rolling update: old and new pods refuse each other (`502`,
  `podGone`). Every pod needs the same caller tokens as well.
- **More than 65 pods:** a peer table holds 64 entries; sessions of pods that found no place answer `podGone`.
- **Probes:** readiness and liveness both on `/healthz` (8080), because `/healthz` never depends on the peers: it answers
  200 once Chrome is ready and the first peer round has ended (also without a result or with a failed name lookup), a
  lost peer never changes it, and it stays 200 while the pod drains.
- **Rollout:** `maxSurge: 1`, `maxUnavailable: 0`; an old pod drains up to `RENDER_DRAIN_TIMEOUT_SECONDS` (600). For a
  while up to 2 × replicas pods run (old ones draining, new ones serving); who cannot carry that runs the same image as
  a StatefulSet or with a shorter drain.
- **Ending a pod:** a `preStop` hook (`sleep 5`) runs before the SIGTERM: meanwhile the pod leaves the Service's
  endpoints on every node, so no new request is routed to a pod that is just leaving (without it, scaling down lost a
  request now and then). `terminationGracePeriodSeconds` = drain + 30 s + preStop = 635 (the grace period starts with
  the hook). A pod ended right after its start (Chrome not ready yet) ends at once with exit code 0: it has nothing to
  drain.
- **Symptom:** every forwarded request answers `SESSION_GONE (podGone)` and the log shows `peer unreachable` → the
  NetworkPolicy or the peer token blocks 8081 between the pods. `app:agent-browser:check-renderer` names it as
  `the answering pod reaches x of y peers` (right after a pod started or ended this can show until the next round,
  10 s).

## Acceptance

`test/cluster/acceptance.mjs` lies in the image (`/app/test/cluster/acceptance.mjs`) and needs nothing else. Run it from
a client pod with the callers' labels in the callers' namespace (a temporary pod of the renderer image works): a session
pod itself cannot call the Service on 8080, its egress rules allow only 8081 to the peers, DNS and the public web.
The token comes only from the environment, never as an option; the session keys stay in `/tmp/ddd-agent-browser-acceptance.json`
(mode 600) between the phases and are never printed — the output shows only incarnations (the 16 hex before the dot),
counts and verdicts. Every run ends with `RESULT: PASS` (exit 0) or `RESULT: FAIL` (exit 1).

```bash
export RENDER_ACCEPTANCE_ENDPOINT=http://browser-renderer-sessions:8080
export RENDER_ACCEPTANCE_TOKEN=…            # the caller token of the class; empty = no token
node /app/test/cluster/acceptance.mjs --phase=open --sessions=12     # 12 = replicas × cap
```

| Step | Command / operator action | Expected |
|---|---|---|
| 1 | `--phase=open --sessions=12` | `PASS every create answered OK … 12 of 12`, a distribution line such as `a1…=4 b2…=4 c3…=4`, `PASS every new session answers its first action (never SESSION_GONE): 12 of 12`, `PASS create number 13 answers 429 with Retry-After`. A `busy (429)` count in the first line means `--sessions` is above pods × cap |
| 2 | `--phase=use` | `PASS every action answered OK: 240 of 240` (20 actions per session over the Service) |
| 3 | operator: end one session pod **hard**, `kubectl delete pod <pod> --grace-period=0 --force`, **or** delete it in order (`kubectl delete pod <pod>`) and wait until it has disappeared (`kubectl get pods`; it drains first, up to the drain timeout) | — |
| 4 | `--phase=after-pod-loss` | one line per pod; the ended pod's line ends `→ gone` (all `SESSION_GONE (podGone)`), every other `→ ok`; two `PASS` lines; the gone sessions leave the state file. Run right after an ordered delete it shows `0 pod(s) gone`, every pod `→ ok`, a `note:` line (a draining pod keeps serving its sessions over the peer port) and FAIL: run it again once the pod is gone |
| 5 | operator: `kubectl rollout restart deployment/browser-renderer-sessions` | — |
| 6 | `--phase=during-drain --duration=120` (start right after step 5) | `PASS the sessions of the draining pods keep answering`, `PASS new sessions are created during the rollout …: 23 of 24, busy (429): 1` (a 429 while every place is held and no new pod listens yet is busy, not an error; FAIL only on other errors or when no new session came at all), `PASS every new session answers its first action (never SESSION_GONE)`, and a line of the new sessions by incarnation: a new session may land on an old pod only before that pod got its SIGTERM (compare with the rollout order; the draining pod's log shows `draining` and no `session opened` after it) |
| 7 | `--phase=close` | `PASS every session closed (or already gone)`, `state file removed` |

`--phase=smoke` runs steps 1, 2 and 7 at once (no pod action). A phase that finds a state file of an earlier run in
step 1 fails: run `--phase=close` first.
