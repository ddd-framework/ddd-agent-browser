# browser-egress-proxy

The egress proxy of the browser renderer's session pods: the only way from a pod's Chrome (and the renderer's own
fetches) to the internet. A small Go service (standard library only) with its own test suite, shipped as the image
`ghcr.io/ddd-framework/ddd-agent-browser-egress-proxy:<package version>`.

What it guarantees:

- **Attribution per browser context.** Each context of the renderer gets its own short-lived credential; Chrome
  answers the proxy's `407` with it from its own network stack. A request without a valid credential reaches nothing.
- **One credential per client connection.** The first valid credential binds the TCP connection; a request with
  another credential on that connection closes it. Upstream connections are pooled per credential and destination,
  never across credentials.
- **No internal target.** Every destination is resolved once per request through the tenant's own DNS cache; every
  resolved address must be public (one blocked address refuses the host) and the connection goes to a checked address
  (pinned, no second resolution). Loopback, link-local, private, CGNAT, the cluster's ranges, the ingress addresses and
  the proxy's own addresses are refused.
- **Only 443 and 80.** `CONNECT` only to port 443; plain http only in absolute form to port 80. Everything else is
  refused (also `ws://`, which Chrome tunnels with `CONNECT` to port 80; `wss://` works).
- **Refusals look alike.** A name that does not exist, a blocked address, a wrong port, a refused connection: the
  same `403`, headers and body (`egress refused`), written at the next multiple of the refusal quantum since the
  request arrived.
- **Budgets per tenant.** Open connections and requests per minute (`429`, `Retry-After: 60`), bytes per minute as a
  shared token bucket that throttles every connection of the tenant.

## Credential

`Proxy-Authorization: Basic base64(<username>:<password>)`

| Part | Value |
|---|---|
| username | `v1.<tenant>.<contextId>.<expiresAt>` — tenant `^[a-z0-9][a-z0-9-]{0,62}$`, contextId 32 lower-case hex characters, expiresAt unix seconds |
| signing key | `HMAC-SHA256(key = base key, message = "ddd-egress-proxy:context-credential")` |
| password | base64url without padding of `HMAC-SHA256(signing key, "v1|<tenant>|<contextId>|<expiresAt>")` |

The base key is shared by the renderer and the proxy (a Secret, as a file, at least 32 bytes); it is only the input of
the key derivation, so it never signs anything itself. Verification is stateless and constant-time. A credential is
refused when it is missing, malformed, signed with another key, expired, valid for longer than
`EGRESS_PROXY_MAX_CREDENTIAL_SECONDS`, or revoked.

Test vector (both sides test it): base key `egress-proxy-test-base-key-0123456789abcdef`, tenant `acme-prod`,
contextId `0123456789abcdef0123456789abcdef`, expiresAt `1893456000` → signing key
`9d62fc725b93ec5636dbd2a5525c17cff71a3b05ecc1b3423fb5c89632627abb`, password
`eCKtlG3-uJRdfdTcVcT6PAnXDsbPcLYwO8VbVdcd8qY`.

## Environment

| Variable | Default | Meaning |
|---|---|---|
| `EGRESS_PROXY_LISTEN` | `:3128` | proxy port |
| `EGRESS_PROXY_CONTROL_LISTEN` | `:3129` | control port |
| `EGRESS_PROXY_KEY_FILE` | required | file with the base key (raw bytes, trailing CR / LF trimmed, nothing else; at least 32 bytes; the renderer reads its copy the same way) |
| `EGRESS_PROXY_CONTROL_TOKEN_FILE` | required | file with the control token (read like the key; at least 16 bytes) |
| `EGRESS_PROXY_BLOCKED_CIDRS` | empty | comma list of CIDRs and addresses blocked on top of the built-in set: the cluster's pod and service CIDRs, the ingress addresses. The start ends when the proxy's own pod address or `KUBERNETES_SERVICE_HOST` lies outside every blocked range (a pod or Service network outside RFC 1918 / 100.64/10, an IPv6 pod network): name those networks here |
| `EGRESS_PROXY_TENANT_BYTES_PER_MINUTE` | 1073741824 | bytes per minute per tenant (throttled) |
| `EGRESS_PROXY_TENANT_MAX_CONNECTIONS` | 256 | open tunnels and in-flight plain requests per tenant |
| `EGRESS_PROXY_TENANT_REQUESTS_PER_MINUTE` | 6000 | requests per minute per tenant |
| `EGRESS_PROXY_TENANT_BUDGETS_FILE` | none | JSON `{"tenants": {"<tenant>": {"bytesPerMinute": n, "maxConnections": n, "requestsPerMinute": n}}}`; keys left out take the defaults |
| `EGRESS_PROXY_DNS_CACHE_SECONDS` | 30 | lifetime of a cached resolution (per tenant, negative answers too) |
| `EGRESS_PROXY_REFUSAL_QUANTUM_MS` | 250 | timing class of refusals |
| `EGRESS_PROXY_MAX_CREDENTIAL_SECONDS` | 86400 | longest validity a credential may claim; at least the renderer's session maximum age (`RENDER_SESSION_MAX_SECONDS`) + 300 s, else every session gets 407 (the renderer's start self-test refuses such a proxy) |

Any invalid value ends the start (exit 1, one JSON log line naming it).

Built-in blocked set: `0/8`, `10/8`, `100.64/10`, `127/8`, `169.254/16`, `172.16/12`, `192.0.0/24`, `192.0.2/24`,
`192.168/16`, `198.18/15`, `198.51.100/24`, `203.0.113/24`, `224/4`, `240/4`, `255.255.255.255`, `168.63.129.16`
(Azure WireServer); `::/96`, `::1`, `::ffff:0:0:0/96` (IPv4-translated), `fc00::/7`, `fe80::/10`, `fec0::/10`,
`ff00::/8`, `2001::/23` (Teredo and the IETF protocol block), `2001:db8::/32`, `100::/64`, `64:ff9b::/96`,
`64:ff9b:1::/48`, `2002::/16`; IPv4-mapped addresses are judged by their IPv4 address; only global unicast passes.
Names `localhost`, `*.localhost`, `*.local`, `*.internal`, `*.cluster.local`, `*.svc` and names without a dot are
refused without a lookup; every other name is resolved as an absolute name (`host.`), so the pod's search domains
never turn `grafana.monitoring` into a cluster Service. Plain http to an IPv6 literal dials `[address]:80`.

## Self-test host

`http://selftest.egress-proxy.invalid/<nonce>` (nonce `[A-Za-z0-9]{8,64}`) with a valid credential answers `200`
`ok <nonce>` and `X-Egress-Proxy-Tenant: <tenant>`, without any upstream: proof that a request went through this proxy
with that credential. The renderer uses it at its start (a wrong credential must get `407`, the right one this answer,
a loopback literal the uniform refusal), from Chrome and from its own Node fetches, the latter with a credential as long
as its longest context's. A `CONNECT` to that host is refused.

## Control port

| Route | Auth | Answer |
|---|---|---|
| `GET /healthz` | none | `200 {"status":"ok"}` |
| `POST /revocations` | `Authorization: Bearer <control token>` | body `{"contextId": "<32 hex>", "expiresAt": <unix>}` → `204`; the context is refused until `expiresAt`, its open connections and tunnels are closed, its upstream pool dropped |
| `GET /metrics` | `Authorization: Bearer <control token>` | Prometheus text: `egress_proxy_requests_total{tenant,kind,outcome}`, `egress_proxy_bytes_total{tenant}`, `egress_proxy_open_connections{tenant}`, `egress_proxy_revocations` |

A revocation must reach every replica: the renderer resolves the headless Service `browser-egress-proxy-control`
(`publishNotReadyAddresses: true`: a replica that is not ready still holds tunnels) and posts to each address; one that
missed a replica is sent again every 30 s until a round reaches all or the credential expired. Revocations live in
each replica's memory only: a replica that starts (or restarts) after a revocation accepts that credential until its
expiry. The credential lives only in the closed context's network stack, so this is a residual risk, not a path.

## Logs

One JSON object per line: `time`, `level`, `message`, `tenant`, `context` (first 8 characters of the context id),
`kind` (`connect` or `http`), `host`, `port`, `outcome`, `bytes`, `ms`. Never a path, a query or a credential.

## Deploy

`deploy/k8s/` (kustomize): a Deployment with two replicas (non-root, read-only root file system, no capabilities,
RuntimeDefault seccomp, the keys from the Secret `browser-egress-proxy-keys` as files with mode 0400), the Service
`browser-egress-proxy` (3128 proxy, 3129 control), the headless Service `browser-egress-proxy-control`, and a
NetworkPolicy: in only from the renderer's session pods (and the scraper on 3129), out only DNS and TCP 80 / 443 to
non-private ranges. The overlay sets the namespace, the image tag, the Secret, `EGRESS_PROXY_BLOCKED_CIDRS` and the
monitoring namespace. The session pods' own NetworkPolicy lets them out only to this proxy and DNS.

## Tests

```bash
go vet ./...
go test -race ./...
```

The image build runs `go vet` and the tests too. The suite covers the credential vector and every refusal of a
credential, the blocked set (embedded IPv4, extras, own addresses), byte-identical refusals in one timing class, the
port rules (a `CONNECT` to 8443 never dials), forwarding without proxy headers, pools never shared across credentials,
one credential per connection, revocation of a live tunnel, the budgets and the byte throttle, the self-test host and
the control port.
