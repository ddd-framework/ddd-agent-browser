// The container entrypoint: a lock file and a socket left in the emptyDir /tmp by an Xvfb that died with the
// container (OOM restart) must not block the new Xvfb, and node never starts without a display.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const entrypointPath = fileURLToPath(new URL('../docker-entrypoint.sh', import.meta.url));

/**
 * Runs the entrypoint with stand-ins for Xvfb and node on the PATH.
 *
 * @param {string} xvfbScript body of the Xvfb stand-in (sh); $TMP_DIR is the renderer tmp dir
 * @param {(tmpDirectory: string) => void} prepare
 */
const runEntrypoint = (xvfbScript, prepare = () => {}) => {
  const workDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'renderer-entrypoint-'));
  const tmpDirectory = path.join(workDirectory, 'tmp');
  const binDirectory = path.join(workDirectory, 'bin');
  fs.mkdirSync(tmpDirectory);
  fs.mkdirSync(binDirectory);
  fs.writeFileSync(path.join(binDirectory, 'Xvfb'), `#!/bin/sh\nTMP_DIR='${tmpDirectory}'\n${xvfbScript}\n`, { mode: 0o755 });
  fs.writeFileSync(path.join(binDirectory, 'node'), `#!/bin/sh\necho "node started $*"\n`, { mode: 0o755 });
  prepare(tmpDirectory);
  const result = spawnSync('sh', [entrypointPath], {
    env: { PATH: `${binDirectory}:/usr/bin:/bin`, RENDERER_TMP_DIR: tmpDirectory, DISPLAY: ':99' },
    encoding: 'utf8',
    timeout: 20_000,
  });
  return { ...result, tmpDirectory, cleanUp: () => fs.rmSync(workDirectory, { recursive: true, force: true }) };
};

// a well-behaved Xvfb: refuses a display whose lock exists, otherwise writes lock and socket and keeps running
const REAL_LIKE_XVFB = `
if [ -e "$TMP_DIR/.X99-lock" ]; then echo "Server is already active for display 99" >&2; exit 1; fi
echo $$ > "$TMP_DIR/.X99-lock"
: > "$TMP_DIR/.X11-unix/X99"
sleep 30
`;

test('a stale lock and socket from a crashed Xvfb are removed, and node starts on the new display', () => {
  const run = runEntrypoint(REAL_LIKE_XVFB, tmpDirectory => {
    fs.mkdirSync(path.join(tmpDirectory, '.X11-unix'));
    fs.writeFileSync(path.join(tmpDirectory, '.X99-lock'), '4242\n');
    fs.writeFileSync(path.join(tmpDirectory, '.X11-unix', 'X99'), '');
  });
  try {
    assert.equal(run.status, 0, run.stderr);
    assert.match(run.stdout, /node started \/app\/server\.mjs/);
    assert.notEqual(fs.readFileSync(path.join(run.tmpDirectory, '.X99-lock'), 'utf8').trim(), '4242', 'the lock is the new Xvfb\'s');
  } finally {
    spawnSync('sh', ['-c', `pkill -f "${run.tmpDirectory}" || true`]);
    run.cleanUp();
  }
});

test('an Xvfb that does not run stops the start: node never runs without a display', () => {
  const run = runEntrypoint('echo "cannot open display" >&2\nexit 1', tmpDirectory => {
    // the old socket alone must not pass the wait
    fs.mkdirSync(path.join(tmpDirectory, '.X11-unix'));
    fs.writeFileSync(path.join(tmpDirectory, '.X11-unix', 'X99'), '');
  });
  try {
    assert.equal(run.status, 1);
    assert.doesNotMatch(run.stdout, /node started/);
    assert.match(run.stderr, /Xvfb does not serve display :99; renderer not started/);
    assert.match(run.stderr, /cannot open display/, 'the Xvfb log is shown');
  } finally {
    run.cleanUp();
  }
});
