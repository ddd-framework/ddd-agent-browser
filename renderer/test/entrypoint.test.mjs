// The container entrypoint: a lock file and a socket left in the emptyDir /tmp by an Xvfb that died with the
// container (OOM restart) must not block the new Xvfb, and node never starts without a display. A signal before node
// runs ends the container at once with 0 (the shell is PID 1 then and would drop it without its trap).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const entrypointPath = fileURLToPath(new URL('../docker-entrypoint.sh', import.meta.url));

/** An xauth stand-in: `xauth -q -f <file> add <display> <protocol> <cookie>` writes the line into the file. */
const XAUTH_STAND_IN = '#!/bin/sh\necho "$5 $6 $7" >> "$3"\n';

/**
 * Runs the entrypoint with stand-ins for Xvfb, xauth and node on the PATH.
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
  fs.writeFileSync(path.join(binDirectory, 'node'), `#!/bin/sh\necho "node started $*"\necho "XAUTHORITY=$XAUTHORITY"\n`, { mode: 0o755 });
  fs.writeFileSync(path.join(binDirectory, 'xauth'), XAUTH_STAND_IN, { mode: 0o755 });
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

test('Xvfb runs with an access cookie (-auth, never -ac) in a file only the renderer uid reads; node gets XAUTHORITY', () => {
  const run = runEntrypoint(`echo "$@" > "$TMP_DIR/xvfb-args"\n${REAL_LIKE_XVFB}`);
  try {
    assert.equal(run.status, 0, run.stderr);
    const xvfbArgs = fs.readFileSync(path.join(run.tmpDirectory, 'xvfb-args'), 'utf8');
    const authFile = path.join(run.tmpDirectory, '.Xauthority');
    assert.match(xvfbArgs, new RegExp(`-auth ${authFile}`));
    assert.doesNotMatch(xvfbArgs, /(^|\s)-ac(\s|$)/);
    assert.equal(fs.statSync(authFile).mode & 0o777, 0o600);
    assert.match(fs.readFileSync(authFile, 'utf8'), /^:99 MIT-MAGIC-COOKIE-1 [0-9a-f]{32}$/m);
    assert.match(run.stdout, new RegExp(`XAUTHORITY=${authFile}`));
  } finally {
    run.cleanUp();
  }
});

test('a stale lock and socket from a crashed Xvfb are removed, and node starts on the new display', () => {
  const run = runEntrypoint(REAL_LIKE_XVFB, tmpDirectory => {
    fs.mkdirSync(path.join(tmpDirectory, '.X11-unix'));
    fs.writeFileSync(path.join(tmpDirectory, '.X99-lock'), '4242\n');
    fs.writeFileSync(path.join(tmpDirectory, '.X11-unix', 'X99'), '');
  });
  try {
    assert.equal(run.status, 0, run.stderr);
    assert.match(run.stdout, /node started --import \/app\/lib\/early-signals\.mjs \/app\/server\.mjs/, 'the signal listeners load before the server');
    assert.notEqual(fs.readFileSync(path.join(run.tmpDirectory, '.X99-lock'), 'utf8').trim(), '4242', 'the lock is the new Xvfb\'s');
  } finally {
    spawnSync('sh', ['-c', `pkill -f "${run.tmpDirectory}" || true`]);
    run.cleanUp();
  }
});

for (const signal of ['SIGTERM', 'SIGINT']) {
  test(`a ${signal} while the entrypoint waits for the display ends it at once with 0, stops Xvfb and never starts node`, async () => {
    // own work directory, stand-ins on the PATH, everything killed by its PID: needs no root and no pkill
    const workDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'renderer-entrypoint-signal-'));
    const tmpDirectory = path.join(workDirectory, 'tmp');
    const binDirectory = path.join(workDirectory, 'bin');
    const xvfbPidFile = path.join(workDirectory, 'xvfb.pid');
    const nodeMarker = path.join(workDirectory, 'node-started');
    fs.mkdirSync(tmpDirectory);
    fs.mkdirSync(binDirectory);
    // an Xvfb that never serves the display: the entrypoint stays in its wait loop (at most 10 s)
    fs.writeFileSync(path.join(binDirectory, 'Xvfb'), `#!/bin/sh\necho $$ > '${xvfbPidFile}'\nexec sleep 30\n`, { mode: 0o755 });
    fs.writeFileSync(path.join(binDirectory, 'node'), `#!/bin/sh\n: > '${nodeMarker}'\n`, { mode: 0o755 });
    fs.writeFileSync(path.join(binDirectory, 'xauth'), XAUTH_STAND_IN, { mode: 0o755 });
    const child = spawn('sh', [entrypointPath], {
      env: { PATH: `${binDirectory}:/usr/bin:/bin`, RENDERER_TMP_DIR: tmpDirectory, DISPLAY: ':99' },
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    let stdout = '';
    child.stdout.on('data', chunk => { stdout += chunk; });
    const exited = new Promise(resolve => child.once('exit', (code, signalCode) => resolve({ code, signalCode })));
    let xvfbPid = null;
    try {
      // the cookie is written before Xvfb starts: wait until the Xvfb stand-in runs
      for (let waited = 0; waited < 5000 && !fs.existsSync(xvfbPidFile); waited += 50) await new Promise(resolve => setTimeout(resolve, 50));
      await new Promise(resolve => setTimeout(resolve, 100));
      xvfbPid = Number.parseInt(fs.readFileSync(xvfbPidFile, 'utf8'), 10);
      const signalledAt = Date.now();
      child.kill(signal);
      const outcome = await Promise.race([exited, new Promise(resolve => setTimeout(() => resolve('still running'), 2000))]);
      assert.deepEqual(outcome, { code: 0, signalCode: null }, `the entrypoint ends within 2 s with 0 (${Date.now() - signalledAt} ms)`);
      assert.equal(fs.existsSync(nodeMarker), false, 'node never starts');
      assert.match(stdout, new RegExp(`"message":"stopped before the renderer started","signal":"${signal}"`));
      await new Promise(resolve => setTimeout(resolve, 100));
      assert.throws(() => process.kill(xvfbPid, 0), { code: 'ESRCH' }, 'Xvfb is stopped');
    } finally {
      if (child.exitCode === null && child.signalCode === null) child.kill('SIGKILL');
      if (xvfbPid) try { process.kill(xvfbPid, 'SIGKILL'); } catch { /* already gone */ }
      fs.rmSync(workDirectory, { recursive: true, force: true });
    }
  });
}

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

test('Xvfb starts with an allowlisted environment: no token, key or setting of the renderer reaches it', () => {
  const workDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'renderer-entrypoint-env-'));
  const tmpDirectory = path.join(workDirectory, 'tmp');
  const binDirectory = path.join(workDirectory, 'bin');
  fs.mkdirSync(tmpDirectory);
  fs.mkdirSync(binDirectory);
  fs.writeFileSync(path.join(binDirectory, 'Xvfb'), `#!/bin/sh\nenv > '${tmpDirectory}/xvfb-env'\nmkdir -p '${tmpDirectory}/.X11-unix'\n: > '${tmpDirectory}/.X11-unix/X99'\nsleep 30\n`, { mode: 0o755 });
  fs.writeFileSync(path.join(binDirectory, 'node'), '#!/bin/sh\necho "node started"\n', { mode: 0o755 });
  fs.writeFileSync(path.join(binDirectory, 'xauth'), XAUTH_STAND_IN, { mode: 0o755 });
  try {
    const result = spawnSync('sh', [entrypointPath], {
      env: {
        PATH: `${binDirectory}:/usr/bin:/bin`, RENDERER_TMP_DIR: tmpDirectory, DISPLAY: ':99', HOME: '/tmp/home', LANG: 'C.UTF-8',
        RENDER_TOKENS_ACME_PROD: 'caller-secret', RENDER_PEER_TOKEN: 'peer-secret', RENDER_EGRESS_PROXY_KEY_FILE: '/secrets/key', RENDER_ROLE: 'session',
      },
      encoding: 'utf8',
      timeout: 20_000,
    });
    assert.equal(result.status, 0, result.stderr);
    const names = fs.readFileSync(path.join(tmpDirectory, 'xvfb-env'), 'utf8').split('\n').filter(line => line.includes('=')).map(line => line.split('=')[0]);
    // sh itself may add PWD / SHLVL / OLDPWD / _ when it runs the stand-in
    const own = names.filter(name => !['PWD', 'SHLVL', 'OLDPWD', '_'].includes(name)).sort();
    assert.deepEqual(own, ['HOME', 'LANG', 'PATH']);
  } finally {
    fs.rmSync(workDirectory, { recursive: true, force: true });
  }
});
