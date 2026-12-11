#!/bin/sh
# Runs the container suite of the hardening (test/container/*.container.test.mjs) with real Google Chrome under runc:
# a browser-egress-proxy and a renderer session pod on a Docker network of their own, the renderer with
# RENDER_CHROME_SANDBOX=1 behind the proxy (secrets as files), then the suite as uid 1000 and the process reads as root.
# Everything it starts carries the prefix (default ddd-browser-hardening) and is removed at the end, also on failure.
#
#   renderer/test/container/run.sh [renderer image] [proxy image]
#
# Needs: Docker, the two images (docker build -t <name> renderer; docker build -t <name> egress-proxy), internet for
# example.com (the WebSocket CONNECT). Chrome's sandbox under runc needs user namespaces: the renderer runs with
# seccomp=unconfined (Docker's default profile refuses them); gVisor is the cluster's part (the package's docs/b0-spike-runbook.md).
set -eu
PREFIX="${HARDENING_TEST_PREFIX:-ddd-browser-hardening}"
RENDERER_IMAGE="${1:-ddd-browser-hardening-renderer:local}"
PROXY_IMAGE="${2:-ddd-browser-hardening-proxy:local}"
SUITE_DIR="$(cd "$(dirname "$0")" && pwd)"
SECRETS_DIR="$(mktemp -d)"
NETWORK="${PREFIX}-net"
PROXY="${PREFIX}-proxy"
RENDERER="${PREFIX}-renderer"

tear_down() {
  docker rm -f "$RENDERER" "$PROXY" >/dev/null 2>&1 || true
  docker network rm "$NETWORK" >/dev/null 2>&1 || true
  rm -rf "$SECRETS_DIR"
}
trap tear_down EXIT INT TERM

head -c 48 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$SECRETS_DIR/key"
head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$SECRETS_DIR/control-token"
head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$SECRETS_DIR/caller-token"
# test secrets only: readable by the proxy's uid (65532) and the renderer's (1000) through the bind mount
chmod 0444 "$SECRETS_DIR"/*

docker network create "$NETWORK" >/dev/null
docker run -d --name "$PROXY" --network "$NETWORK" -v "$SECRETS_DIR:/secrets:ro" \
  -e EGRESS_PROXY_KEY_FILE=/secrets/key -e EGRESS_PROXY_CONTROL_TOKEN_FILE=/secrets/control-token \
  "$PROXY_IMAGE" >/dev/null
docker run -d --name "$RENDERER" --network "$NETWORK" -v "$SECRETS_DIR:/secrets:ro" -v "$SUITE_DIR:/app/test/container:ro" \
  --security-opt seccomp=unconfined --cap-add SYS_PTRACE \
  -e RENDER_ROLE=session -e RENDER_CHROME_SANDBOX=1 \
  -e RENDER_TOKENS_DEV_FILE=/secrets/caller-token \
  -e RENDER_EGRESS_PROXY_URL="http://${PROXY}:3128" -e RENDER_EGRESS_PROXY_KEY_FILE=/secrets/key \
  -e RENDER_EGRESS_PROXY_CONTROL_URL="http://${PROXY}:3129" -e RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE=/secrets/control-token \
  "$RENDERER_IMAGE" >/dev/null

ready=no
for attempt in $(seq 1 60); do
  if docker exec "$RENDERER" sh -c 'curl -fsS -o /dev/null http://127.0.0.1:8080/healthz' 2>/dev/null; then ready=yes; break; fi
  if [ "$(docker inspect -f '{{.State.Running}}' "$RENDERER")" != true ]; then break; fi
  sleep 1
done
if [ "$ready" != yes ]; then
  echo "the renderer did not become ready:" >&2
  docker logs "$RENDERER" 2>&1 | tail -20 >&2
  docker logs "$PROXY" 2>&1 | tail -10 >&2
  exit 1
fi
docker logs "$RENDERER" 2>&1 | grep -E '"chrome ready"|"egress proxy self-test passed"'

status=0
docker exec -u 1000 -w /app \
  -e RENDER_EGRESS_PROXY_URL="http://${PROXY}:3128" -e RENDER_EGRESS_PROXY_KEY_FILE=/secrets/key \
  -e RENDER_EGRESS_PROXY_CONTROL_URL="http://${PROXY}:3129" -e RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE=/secrets/control-token \
  "$RENDERER" node --test --test-concurrency=1 test/container/hardening.container.test.mjs || status=1
docker exec -u 0 -w /app "$RENDERER" node --test --test-concurrency=1 test/container/root.container.test.mjs || status=1
if [ "$status" -ne 0 ]; then docker logs "$PROXY" 2>&1 | tail -30 >&2; fi
exit "$status"
