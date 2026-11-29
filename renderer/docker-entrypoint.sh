#!/bin/sh
# Starts the virtual display for the headed Chrome, then the renderer. Everything writes to /tmp only
# (read-only root filesystem; /tmp and /dev/shm are emptyDirs).
#
# /tmp is an emptyDir: it survives a restart of the container (an OOM kill), and so do the lock file and the socket
# of the Xvfb that died with it. A new Xvfb then refuses the display ("server already active"), the old socket makes
# the wait below pass, and Chrome loops on a display nobody serves. So both are removed before Xvfb starts, and node
# only starts when this Xvfb runs and serves the display; otherwise the container exits and is restarted cleanly.
set -eu
export DISPLAY="${DISPLAY:-:99}"
RENDERER_TMP_DIR="${RENDERER_TMP_DIR:-/tmp}"
DISPLAY_NUMBER="${DISPLAY#:}"
DISPLAY_NUMBER="${DISPLAY_NUMBER%%.*}"
mkdir -p "${RENDERER_TMP_DIR}/.X11-unix" "${RENDERER_TMP_DIR}/home"
rm -f "${RENDERER_TMP_DIR}/.X${DISPLAY_NUMBER}-lock" "${RENDERER_TMP_DIR}/.X11-unix/X${DISPLAY_NUMBER}"
Xvfb "$DISPLAY" -screen 0 1920x1080x24 -nolisten tcp -ac >"${RENDERER_TMP_DIR}/xvfb.log" 2>&1 &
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
exec node /app/server.mjs "$@"
