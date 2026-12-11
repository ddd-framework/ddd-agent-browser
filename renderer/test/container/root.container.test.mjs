// The harness part that reads other processes (as root with CAP_SYS_PTRACE, test/container/run.sh): Chrome's processes
// as the running server launched them (headed in Xvfb, sandboxed, behind the egress proxy). Nothing here changes them.
//
// B-B6: every Chrome process's environment holds only the variables of CHROME_ENVIRONMENT_VARIABLES (no caller, peer,
// metrics or proxy token). B-B11: the renderers' net namespace differs from Xvfb's and the X socket path is not in a
// renderer's root. The renderer OOM score of the server's own Chrome. The server's health names the proxy self-test.
import { test, before } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { CHROME_ENVIRONMENT_VARIABLES } from '../../lib/chrome.mjs';

const CALLER_TOKEN = fs.readFileSync('/secrets/caller-token', 'utf8').trim();
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
const read = file => { try { return fs.readFileSync(file, 'utf8'); } catch { return null; } };
const processes = () => fs.readdirSync('/proc').filter(name => /^\d+$/.test(name)).map(pid => ({ pid, cmdline: (read(`/proc/${pid}/cmdline`) ?? '').split('\0') })).filter(entry => entry.cmdline[0]);
// a zygote child rewrites its command line into one string: the first word is the binary either way
const chromeProcesses = () => processes().filter(entry => entry.cmdline[0].split(' ')[0] === '/opt/google/chrome/chrome');
const renderers = () => chromeProcesses().filter(entry => entry.cmdline.some(token => token === '--type=renderer') || /--type=renderer/.test(entry.cmdline.join(' ')));

before(async () => {
  // a session with a page: the server's Chrome then has renderers to read
  const opened = await fetch('http://127.0.0.1:8080/browser/session/open', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Render-Token': CALLER_TOKEN }, body: '{}' });
  assert.equal(opened.status, 200);
  await sleep(6000);
});

test('the server started with the egress proxy and its self-test passed; the sandbox is on', async () => {
  const health = await (await fetch('http://127.0.0.1:8080/healthz', { headers: { 'X-Render-Token': CALLER_TOKEN } })).json();
  assert.equal(health.status, 'ok');
  assert.deepEqual(health.egressProxy, { configured: true, selfTest: 'passed' });
  assert.equal(health.chromeSandboxState, 'on');
  assert.equal(health.rendererOomScore.state, 'applied');
  const anonymous = await (await fetch('http://127.0.0.1:8080/healthz')).json();
  assert.equal(anonymous.egressProxy, undefined, 'the proxy and memory state only for an authenticated caller');
});

test('B-B6: Chrome\'s processes see only PATH, HOME, DISPLAY, XAUTHORITY, LANG, TZ — no token of the renderer', () => {
  const chrome = chromeProcesses();
  assert.ok(chrome.length > 3);
  const secrets = [CALLER_TOKEN, read('/secrets/key')?.trim(), read('/secrets/control-token')?.trim()].filter(Boolean);
  let read0 = 0;
  for (const { pid } of chrome) {
    const environment = read(`/proc/${pid}/environ`);
    if (environment === null) continue;
    read0++;
    // a zygote child writes its process title over the environment area (setproctitle): only NAME=value entries count
    const names = environment.split('\0').filter(entry => /^[A-Za-z_][A-Za-z0-9_]*=/.test(entry)).map(entry => entry.split('=')[0]);
    for (const name of names) assert.ok(CHROME_ENVIRONMENT_VARIABLES.includes(name), `chrome ${pid} has ${name}`);
    for (const secret of secrets) assert.ok(!environment.includes(secret), `chrome ${pid} holds a secret`);
  }
  assert.ok(read0 > 0, 'at least one environment read');
});

test('Xvfb\'s environment is allowlisted (env -i): no secret and no setting of the renderer', () => {
  const xvfb = processes().find(entry => entry.cmdline[0] === 'Xvfb');
  assert.ok(xvfb, 'Xvfb runs');
  const environment = fs.readFileSync(`/proc/${xvfb.pid}/environ`, 'utf8');
  const names = environment.split('\0').filter(entry => entry.includes('=')).map(entry => entry.split('=')[0]).sort();
  for (const name of names) assert.ok(['HOME', 'LANG', 'PATH', 'TZ'].includes(name), `Xvfb has ${name}`);
  for (const secret of [CALLER_TOKEN, read('/secrets/key')?.trim(), read('/secrets/control-token')?.trim()].filter(Boolean)) {
    assert.ok(!environment.includes(secret), 'Xvfb holds a secret');
  }
});

test('B-B11: renderers run in a net namespace other than Xvfb\'s, and the X socket path is not in a renderer\'s root', () => {
  const xvfb = processes().find(entry => entry.cmdline[0] === 'Xvfb');
  assert.ok(xvfb, 'Xvfb runs');
  const xvfbNet = fs.readlinkSync(`/proc/${xvfb.pid}/ns/net`);
  const pageRenderers = renderers();
  assert.ok(pageRenderers.length > 0, 'a renderer runs');
  const findings = [];
  for (const { pid } of pageRenderers) {
    assert.notEqual(fs.readlinkSync(`/proc/${pid}/ns/net`), xvfbNet, `renderer ${pid} net`);
    // first prove what the renderer's root is: its link must be readable (an unreadable root would make every path look
    // absent). Chrome's sandbox chroots a renderer into the fdinfo directory of a helper task that exited at once: that
    // directory answers ESRCH to every lookup, so nothing below it is reachable — proven by the link's target plus the
    // ESRCH of the root itself. Any other root must be listable, and then only ENOENT counts as absence; any other
    // error (EACCES, ELOOP, …) fails the proof.
    const root = fs.readlinkSync(`/proc/${pid}/root`);
    let rootState;
    try {
      rootState = `${fs.readdirSync(`/proc/${pid}/root/`).length} entries`;
    } catch (error) {
      if (error?.code !== 'ESRCH' || !/^\/proc\/\d+\/fdinfo\/?$/.test(root)) throw new Error(`renderer ${pid}: its root ${root} could not be read (${error?.code ?? error}), so the X socket's absence is not proven`);
      rootState = 'the fdinfo of an exited task (ESRCH): nothing reachable';
    }
    let socketVisible;
    try {
      fs.statSync(`/proc/${pid}/root/tmp/.X11-unix/X99`);
      socketVisible = true;
    } catch (error) {
      const absent = error?.code === 'ENOENT' || (error?.code === 'ESRCH' && rootState.startsWith('the fdinfo'));
      if (!absent) throw new Error(`renderer ${pid}: the X socket path could not be checked (${error?.code ?? error}), so its absence is not proven`);
      socketVisible = false;
    }
    findings.push({ pid, root, rootState, socketVisible });
  }
  process.stdout.write(`# renderer roots: ${JSON.stringify(findings)}\n`);
  for (const finding of findings) assert.equal(finding.socketVisible, false, `the X socket is reachable by path from renderer ${finding.pid} (root ${finding.root})`);
  // the check itself: the same stat from Xvfb's root finds the socket (the path is right)
  assert.ok(fs.statSync(`/proc/${xvfb.pid}/root/tmp/.X11-unix/X99`).isSocket(), 'the X socket exists at the path checked');
});

test('renderer OOM score of the server\'s Chrome: 1000 on every renderer', async () => {
  await sleep(5500);
  for (const { pid } of renderers()) {
    const value = read(`/proc/${pid}/oom_score_adj`);
    if (value === null) continue;
    assert.equal(value.trim(), '1000', `renderer ${pid}`);
  }
});

test('downloads directory: private to the renderer uid', () => {
  // the server's own (uid 1000); the image build's unit run left one owned by root, which no renderer uses
  const directories = fs.readdirSync('/tmp').filter(name => name.startsWith('renderer-downloads-') && fs.statSync(`/tmp/${name}`).uid === 1000);
  assert.ok(directories.length > 0);
  for (const name of directories) {
    const stat = fs.statSync(`/tmp/${name}`);
    assert.equal(stat.mode & 0o777, 0o700);
    assert.equal(stat.uid, 1000);
  }
});
