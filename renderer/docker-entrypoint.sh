#!/bin/sh
# Starts the virtual display for the headed Chrome (with an access cookie, never `-ac`), then the renderer. Everything writes to /tmp only
# (read-only root filesystem; /tmp and /dev/shm are emptyDirs).
#
# /tmp is an emptyDir: it survives a restart of the container (an OOM kill), and so do the lock file and the socket
# of the Xvfb that died with it. A new Xvfb then refuses the display ("server already active"), the old socket makes
# the wait below pass, and Chrome loops on a display nobody serves. So both are removed before Xvfb starts, and node
# only starts when this Xvfb runs and serves the display; otherwise the container exits and is restarted cleanly.
#
# Until node runs, this shell is PID 1, and PID 1 drops every signal it has no handler for: a SIGTERM during the wait
# for the display would be lost, and node would start and take sessions until the grace period ends. So a trap ends the
# container at once with 0 (nothing to drain yet) and stops Xvfb. sh runs a trap only after the current foreground
# command, which here is at most `sleep 0.5`. `exec` drops the traps: from then on node handles the signals. node loads
# lib/early-signals.mjs with --import, before it even reads server.mjs and its modules: a signal is then lost only in the
# few milliseconds node needs to boot.
set -eu
stop_before_start() {
  # $! is this Xvfb once it was started (the only background job), unset before
  if [ -n "${!:-}" ]; then kill "$!" 2>/dev/null || true; fi
  echo "{\"level\":\"info\",\"message\":\"stopped before the renderer started\",\"signal\":\"$1\"}"
  exit 0
}
trap 'stop_before_start SIGTERM' TERM
trap 'stop_before_start SIGINT' INT
export DISPLAY="${DISPLAY:-:99}"
RENDERER_TMP_DIR="${RENDERER_TMP_DIR:-/tmp}"
DISPLAY_NUMBER="${DISPLAY#:}"
DISPLAY_NUMBER="${DISPLAY_NUMBER%%.*}"
mkdir -p "${RENDERER_TMP_DIR}/.X11-unix" "${RENDERER_TMP_DIR}/home"
rm -f "${RENDERER_TMP_DIR}/.X${DISPLAY_NUMBER}-lock" "${RENDERER_TMP_DIR}/.X11-unix/X${DISPLAY_NUMBER}"
# X access control: a fresh random cookie per start in a file only this uid reads (no `-ac`): a process of the pod
# without the cookie (and so a page that escaped its renderer into another uid) gets no X connection. Chrome gets
# XAUTHORITY in its own environment (lib/chrome.mjs chromeEnvironment()).
export XAUTHORITY="${RENDERER_TMP_DIR}/.Xauthority"
rm -f "$XAUTHORITY"
(umask 077 && : >"$XAUTHORITY")
X_COOKIE="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
if [ "${#X_COOKIE}" -ne 32 ] || ! xauth -q -f "$XAUTHORITY" add "$DISPLAY" MIT-MAGIC-COOKIE-1 "$X_COOKIE"; then
  echo "{\"level\":\"error\",\"message\":\"startup failed\",\"error\":\"the X access cookie could not be written to ${XAUTHORITY}; renderer not started\"}" >&2
  exit 1
fi
unset X_COOKIE
# Xvfb gets an allowlisted environment (env -i): none of the renderer's tokens or settings. A process keeps the
# environment it started with in /proc/<pid>/environ for its whole life, so what Xvfb never gets it cannot expose.
env -i PATH="$PATH" HOME="${HOME:-${RENDERER_TMP_DIR}/home}" ${LANG:+LANG="$LANG"} ${TZ:+TZ="$TZ"} \
  Xvfb "$DISPLAY" -screen 0 1920x1080x24 -nolisten tcp -auth "$XAUTHORITY" >"${RENDERER_TMP_DIR}/xvfb.log" 2>&1 &
XVFB_PID=$!
# wait until this Xvfb serves the display (at most 10 s)
DISPLAY_READY=no
for attempt in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
  if ! kill -0 "$XVFB_PID" 2>/dev/null; then
    break
  fi
  if [ -e "${RENDERER_TMP_DIR}/.X11-unix/X${DISPLAY_NUMBER}" ]; then
    DISPLAY_READY=yes
    break
  fi
  sleep 0.5
done
if [ "$DISPLAY_READY" != yes ] || ! kill -0 "$XVFB_PID" 2>/dev/null; then
  echo "{\"level\":\"error\",\"message\":\"startup failed\",\"error\":\"Xvfb does not serve display ${DISPLAY}; renderer not started\"}" >&2
  tail -n 20 "${RENDERER_TMP_DIR}/xvfb.log" >&2 || true
  kill "$XVFB_PID" 2>/dev/null || true
  exit 1
fi
exec node --import /app/lib/early-signals.mjs /app/server.mjs "$@"
