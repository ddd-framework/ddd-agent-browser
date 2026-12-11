// Unit tests of the 1.1.0 hardening without a browser: the egress proxy credential (the same vector as the proxy's own
// suite), its settings, revocation to every replica, the guard through the proxy, secrets from files, Chrome's own
// environment, the renderer caps, the renderer OOM policy and the action timeout that stops its work. `npm test`.
import { mock, test } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import {
  contextProxyOption, createContextCredential, deriveSigningKey, egressProxySettingsFromEnv, EgressFetchAgents,
  longestCredentialLifetimeSeconds, PendingRevocations, PROXY_BYPASS, PROXY_REFUSAL_BODY, revokeContextCredential,
  runAsEgressTenant, runEgressFetchSelfTest, currentEgressTenant, SELF_TEST_HOST, signCredential, supportsAgentProxyEnv,
} from '../lib/egress-proxy.mjs';
import { AddressGuard, isProxyEndpoint, setProxyEndpoint } from '../lib/guard.mjs';
import { guardedFetch } from '../lib/fetch.mjs';
import { findDirectSecretVariables, forgetSecretEnvironment, secretFromEnvOrFile } from '../lib/secret-files.mjs';
import { CallerRegistry } from '../lib/callers.mjs';
import { applyRendererOomScores, chromeEnvironment, chromeLaunchOptions, RENDERER_OOM_INTERVAL_MS, RENDERER_OOM_SCORE_ADJ, watchRendererOomScores } from '../lib/chrome.mjs';
import { DEFAULT_RENDERER_HEAP_BYTES, rendererCapsFromEnv, rendererCapsJsFlags } from '../lib/chrome-arguments.mjs';
import { prepareDownloadsDirectory } from '../lib/session/downloads.mjs';
import { BrowserSession, SESSION_LIMITS } from '../lib/session/session.mjs';

const BASE_KEY = 'egress-proxy-test-base-key-0123456789abcdef';
const temporaryDirectory = () => fs.mkdtempSync(path.join(os.tmpdir(), 'hardening-'));
const writeSecret = (directory, name, content) => {
  const file = path.join(directory, name);
  fs.writeFileSync(file, content, { mode: 0o400 });
  return file;
};

test('egress credential: the shared vector of the proxy suite (key derivation and MAC)', () => {
  const signingKey = deriveSigningKey(Buffer.from(BASE_KEY));
  assert.equal(signingKey.toString('hex'), '9d62fc725b93ec5636dbd2a5525c17cff71a3b05ecc1b3423fb5c89632627abb');
  assert.equal(signCredential(signingKey, { tenant: 'acme-prod', contextId: '0123456789abcdef0123456789abcdef', expiresAt: 1893456000 }), 'eCKtlG3-uJRdfdTcVcT6PAnXDsbPcLYwO8VbVdcd8qY');
});

test('egress credential: a fresh context id per context, the expiry from the lifetime, a tenant name checked; the proxy option never bypasses loopback', () => {
  const settings = { server: 'http://proxy:3128', signingKey: deriveSigningKey(Buffer.from(BASE_KEY)) };
  const first = createContextCredential(settings, { tenant: 'acme-prod', lifetimeSeconds: 600, now: 1_000_000_000_000 });
  const second = createContextCredential(settings, { tenant: 'acme-prod', lifetimeSeconds: 600, now: 1_000_000_000_000 });
  assert.notEqual(first.contextId, second.contextId);
  assert.match(first.contextId, /^[0-9a-f]{32}$/);
  assert.equal(first.expiresAt, 1_000_000_000 + 600);
  assert.equal(first.username, `v1.acme-prod.${first.contextId}.${first.expiresAt}`);
  assert.equal(first.password, signCredential(settings.signingKey, first));
  assert.throws(() => createContextCredential(settings, { tenant: 'Acme.Prod', lifetimeSeconds: 60 }), /no valid name/);
  assert.deepEqual(contextProxyOption(settings, first), { server: 'http://proxy:3128', username: first.username, password: first.password, bypass: '<-loopback>' });
  assert.equal(PROXY_BYPASS, '<-loopback>');
});

test('egress settings: unset is no proxy; half a setting, a short key, both a key and its file, a URL with a path are start errors; keys from files', () => {
  assert.equal(egressProxySettingsFromEnv({}), null);
  assert.throws(() => egressProxySettingsFromEnv({ RENDER_EGRESS_PROXY_KEY_FILE: '/x' }), /RENDER_EGRESS_PROXY_URL is not/);
  const directory = temporaryDirectory();
  try {
    const keyFile = writeSecret(directory, 'key', `${BASE_KEY}\n`);
    const tokenFile = writeSecret(directory, 'token', 'control-token-of-the-proxy\n');
    const complete = { RENDER_EGRESS_PROXY_URL: 'http://browser-egress-proxy:3128', RENDER_EGRESS_PROXY_KEY_FILE: keyFile, RENDER_EGRESS_PROXY_CONTROL_URL: 'http://browser-egress-proxy-control:3129', RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE: tokenFile };
    const settings = egressProxySettingsFromEnv(complete);
    assert.equal(settings.server, 'http://browser-egress-proxy:3128');
    assert.equal(settings.port, 3128);
    assert.equal(settings.signingKey.toString('hex'), deriveSigningKey(Buffer.from(BASE_KEY)).toString('hex'), 'the trailing line break is no part of the key');
    assert.equal(settings.controlToken, 'control-token-of-the-proxy');
    assert.throws(() => egressProxySettingsFromEnv({ ...complete, RENDER_EGRESS_PROXY_CONTROL_URL: '' }), /CONTROL_URL is required/);
    assert.throws(() => egressProxySettingsFromEnv({ ...complete, RENDER_EGRESS_PROXY_URL: 'http://proxy:3128/path' }), /no path/);
    assert.throws(() => egressProxySettingsFromEnv({ ...complete, RENDER_EGRESS_PROXY_URL: 'https://proxy:3128' }), /http:\/\//);
    // the proxy's secrets only as files: a variable stays in /proc/<pid>/environ
    assert.throws(() => egressProxySettingsFromEnv({ ...complete, RENDER_EGRESS_PROXY_KEY: BASE_KEY }), /RENDER_EGRESS_PROXY_KEY is refused/);
    assert.throws(() => egressProxySettingsFromEnv({ ...complete, RENDER_EGRESS_PROXY_KEY_FILE: '', RENDER_EGRESS_PROXY_KEY: BASE_KEY }), /RENDER_EGRESS_PROXY_KEY is refused/);
    assert.throws(() => egressProxySettingsFromEnv({ ...complete, RENDER_EGRESS_PROXY_CONTROL_TOKEN: 'control-token-of-the-proxy' }), /CONTROL_TOKEN is refused/);
    // a Node that ignores http.Agent proxyEnv would send the renderer's own fetches around the proxy
    assert.throws(() => egressProxySettingsFromEnv(complete, { nodeVersion: '24.4.1' }), /needs Node 24\.5\.0/);
    assert.throws(() => egressProxySettingsFromEnv(complete, { nodeVersion: '22.20.0' }), /needs Node 24\.5\.0/);
    assert.ok(egressProxySettingsFromEnv(complete, { nodeVersion: '24.5.0' }));
    assert.throws(() => egressProxySettingsFromEnv({ ...complete, RENDER_EGRESS_PROXY_KEY_FILE: writeSecret(directory, 'short', 'too-short') }), /at least 32 bytes/);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('egress settings: key and control token are read as the proxy reads them (raw bytes, only trailing CR/LF dropped)', () => {
  const directory = temporaryDirectory();
  try {
    // a binary key (not UTF-8) with a trailing blank: the proxy keeps every byte but the line break
    const binaryKey = Buffer.concat([Buffer.from([0xff, 0xfe, 0x80, 0x00]), crypto.randomBytes(32), Buffer.from(' ')]);
    const keyFile = path.join(directory, 'key');
    fs.writeFileSync(keyFile, Buffer.concat([binaryKey, Buffer.from('\r\n')]), { mode: 0o400 });
    const tokenFile = writeSecret(directory, 'token', ' control-token-of-the-proxy \n');
    const settings = egressProxySettingsFromEnv({ RENDER_EGRESS_PROXY_URL: 'http://browser-egress-proxy:3128', RENDER_EGRESS_PROXY_KEY_FILE: keyFile, RENDER_EGRESS_PROXY_CONTROL_URL: 'http://browser-egress-proxy-control:3129', RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE: tokenFile });
    assert.equal(settings.signingKey.toString('hex'), deriveSigningKey(binaryKey).toString('hex'), 'no UTF-8 decoding, no trimming of blanks');
    assert.equal(settings.controlToken, ' control-token-of-the-proxy ');
    assert.throws(() => egressProxySettingsFromEnv({ RENDER_EGRESS_PROXY_URL: 'http://p:3128', RENDER_EGRESS_PROXY_CONTROL_URL: 'http://c:3129', RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE: tokenFile }), /RENDER_EGRESS_PROXY_KEY_FILE is required/);
    assert.throws(() => egressProxySettingsFromEnv({ RENDER_EGRESS_PROXY_URL: 'http://p:3128', RENDER_EGRESS_PROXY_KEY_FILE: writeSecret(directory, 'empty', '\n'), RENDER_EGRESS_PROXY_CONTROL_URL: 'http://c:3129', RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE: tokenFile }), /is empty/);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('egress revocation: posted with the control token to every address of the control host; a failure is counted, never thrown', async () => {
  const received = [];
  const server = http.createServer((request, response) => {
    let body = '';
    request.on('data', chunk => { body += chunk; });
    request.on('end', () => {
      received.push({ authorization: request.headers.authorization, path: request.url, body: JSON.parse(body) });
      response.writeHead(204).end();
    });
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  try {
    const { port } = server.address();
    const settings = { controlUrl: new URL(`http://browser-egress-proxy-control:${port}`), controlToken: 'control-token-of-the-proxy' };
    const credential = { contextId: 'a'.repeat(32), expiresAt: 1893456000, tenant: 'acme-prod' };
    const outcome = await revokeContextCredential(settings, credential, { lookup: async () => [{ address: '127.0.0.1' }, { address: '127.0.0.1' }] });
    assert.deepEqual(outcome, { sent: 2, failed: 0 });
    assert.equal(received.length, 2, 'one revocation per replica');
    assert.deepEqual(received[0], { authorization: 'Bearer control-token-of-the-proxy', path: '/revocations', body: { contextId: 'a'.repeat(32), expiresAt: 1893456000 } });
    const logged = [];
    const failed = await revokeContextCredential(settings, credential, { lookup: async () => { throw Object.assign(new Error('nx'), { code: 'ENOTFOUND' }); }, log: (level, message) => logged.push(message) });
    assert.deepEqual(failed, { sent: 0, failed: 1 });
    assert.match(logged[0], /not revoked/);
  } finally {
    server.close();
  }
});

test('egress fetch: one credential per caller class, renewed before it expires; the work of a caller carries its class', async () => {
  let now = 1_000_000_000_000;
  const agents = new EgressFetchAgents({ server: 'http://proxy:3128', signingKey: deriveSigningKey(Buffer.from(BASE_KEY)) }, { now: () => now });
  const first = agents.agentsFor('acme-prod');
  assert.equal(agents.agentsFor('acme-prod'), first, 'the same agents while the credential lives');
  assert.notEqual(agents.agentsFor('other-prod'), first, 'another class, another credential');
  let destroyed = 0;
  first.http.destroy = () => { destroyed++; };
  first.https.destroy = () => { destroyed++; };
  now += 3400 * 1000;
  assert.notEqual(agents.agentsFor('acme-prod'), first, 'renewed 5 minutes before the expiry');
  assert.equal(destroyed, 0, 'the old agents are replaced, never destroyed: a running fetch keeps its socket');
  assert.equal(currentEgressTenant(), null);
  assert.equal(await runAsEgressTenant('acme-prod', async () => { await new Promise(resolve => setTimeout(resolve, 1)); return currentEgressTenant(); }), 'acme-prod');
});

test('guard through the proxy: an answer from the proxy\'s endpoint is expected, any other address went around it and blocks the host', () => {
  setProxyEndpoint({ addresses: new Set(['10.96.0.42']), port: 3128 });
  try {
    const guard = new AddressGuard();
    assert.equal(guard.checkConnectedEndpoint({ url: 'https://example.com/', address: '10.96.0.42', port: 3128 }), 'PUBLIC');
    assert.equal(guard.checkConnectedEndpoint({ url: 'https://example.com/', address: '10.96.0.42', port: 443 }), 'BLOCKED', 'the proxy address on another port');
    assert.equal(guard.checkConnectedEndpoint({ url: 'https://example.org/', address: '93.184.216.34', port: 443 }), 'BLOCKED', 'a public address directly: around the proxy');
  } finally {
    setProxyEndpoint(null);
  }
  assert.equal(new AddressGuard().checkConnectedEndpoint({ url: 'https://example.org/', address: '93.184.216.34', port: 443 }), 'PUBLIC', 'without a proxy as before');
});

test('secrets from files: the file instead of the variable, both is an error, an empty file is an error; caller tokens from files; the variables are forgotten', () => {
  const directory = temporaryDirectory();
  try {
    const peerFile = writeSecret(directory, 'peer', 'peer-secret\n');
    assert.equal(secretFromEnvOrFile({ RENDER_PEER_TOKEN_FILE: peerFile }, 'RENDER_PEER_TOKEN'), 'peer-secret');
    assert.equal(secretFromEnvOrFile({ RENDER_PEER_TOKEN: 'direct' }, 'RENDER_PEER_TOKEN'), 'direct');
    assert.equal(secretFromEnvOrFile({}, 'RENDER_PEER_TOKEN'), '');
    assert.throws(() => secretFromEnvOrFile({ RENDER_PEER_TOKEN: 'a', RENDER_PEER_TOKEN_FILE: peerFile }, 'RENDER_PEER_TOKEN'), /not both/);
    assert.throws(() => secretFromEnvOrFile({ RENDER_PEER_TOKEN_FILE: writeSecret(directory, 'empty', '\n') }, 'RENDER_PEER_TOKEN'), /empty/);
    assert.throws(() => secretFromEnvOrFile({ RENDER_PEER_TOKEN_FILE: path.join(directory, 'missing') }, 'RENDER_PEER_TOKEN'), /cannot be read/);

    const callers = new CallerRegistry({ RENDER_TOKENS_ACME_PROD_FILE: writeSecret(directory, 'acme', 'first-token\nsecond-token\n'), RENDER_TOKENS_DEV: 'dev-token' });
    assert.deepEqual(callers.classes.sort(), ['acme-prod', 'dev']);
    assert.equal(callers.resolve({ headers: { 'x-render-token': 'second-token' } }), 'acme-prod');
    assert.equal(callers.resolve({ headers: { 'x-render-token': 'dev-token' } }), 'dev');
    assert.throws(() => new CallerRegistry({ RENDER_TOKENS_DEV: 'a', RENDER_TOKENS_DEV_FILE: peerFile }), /not both/);

    const env = { RENDER_TOKENS_DEV: 'x', RENDER_PEER_TOKEN_FILE: 'y', RENDER_METRICS_TOKEN: 'z', RENDER_EGRESS_PROXY_KEY_FILE: 'k', RENDER_EGRESS_PROXY_CONTROL_TOKEN: 't', RENDER_ROLE: 'session', PATH: '/usr/bin' };
    assert.deepEqual(forgetSecretEnvironment(env).sort(), ['RENDER_EGRESS_PROXY_CONTROL_TOKEN', 'RENDER_EGRESS_PROXY_KEY_FILE', 'RENDER_METRICS_TOKEN', 'RENDER_PEER_TOKEN_FILE', 'RENDER_TOKENS_DEV']);
    assert.deepEqual(env, { RENDER_ROLE: 'session', PATH: '/usr/bin' });
    // the variables set directly (not as files): warned about, refused with the egress proxy (server.mjs)
    assert.deepEqual(findDirectSecretVariables({ RENDER_TOKENS_DEV: 'x', RENDER_TOKENS_ACME_PROD_FILE: '/f', RENDER_PEER_TOKEN: 'p', RENDER_METRICS_TOKEN: '', RENDER_ROLE: 'session' }).sort(), ['RENDER_PEER_TOKEN', 'RENDER_TOKENS_DEV']);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('B-B6 Chrome\'s environment: only PATH, HOME, DISPLAY, XAUTHORITY, LANG, TZ — no token, key or setting of the renderer', () => {
  const env = { PATH: '/usr/bin', HOME: '/tmp/home', DISPLAY: ':99', XAUTHORITY: '/tmp/.Xauthority', LANG: 'de_DE.UTF-8', TZ: 'Europe/Berlin', RENDER_TOKENS_DEV: 'secret', RENDER_PEER_TOKEN: 'peer', NODE_OPTIONS: '--inspect', RENDER_ROLE: 'session' };
  assert.deepEqual(chromeEnvironment(env), { PATH: '/usr/bin', HOME: '/tmp/home', DISPLAY: ':99', XAUTHORITY: '/tmp/.Xauthority', LANG: 'de_DE.UTF-8', TZ: 'Europe/Berlin' });
  const options = chromeLaunchOptions({ sandbox: true, headless: false, env: chromeEnvironment(env) });
  assert.equal(options.env.RENDER_TOKENS_DEV, undefined);
  assert.equal(chromeLaunchOptions({ sandbox: true, headless: false, proxyServer: 'http://proxy:3128' }).proxy.bypass, '<-loopback>');
  assert.equal(chromeLaunchOptions({ sandbox: true, headless: false }).proxy, undefined);
});

test('renderer caps: defaults, one --js-flags with the heap in MiB and the Wasm memory in 64 KiB pages; an invalid or tiny value stops the start', () => {
  assert.deepEqual(rendererCapsFromEnv({}), { heapBytes: DEFAULT_RENDERER_HEAP_BYTES, wasmBytes: 1024 * 1024 * 1024 });
  assert.equal(rendererCapsJsFlags(rendererCapsFromEnv({ RENDER_RENDERER_HEAP_BYTES: String(512 * 1024 * 1024), RENDER_RENDERER_WASM_BYTES: String(256 * 1024 * 1024) })), '--js-flags=--max-old-space-size=512 --wasm-max-mem-pages=4096');
  assert.throws(() => rendererCapsFromEnv({ RENDER_RENDERER_HEAP_BYTES: '1g' }), /number of bytes/);
  assert.throws(() => rendererCapsFromEnv({ RENDER_RENDERER_HEAP_BYTES: '1000' }), /at least/);
  const args = chromeLaunchOptions({ sandbox: true, headless: false, rendererCaps: rendererCapsFromEnv({}) }).args;
  assert.equal(args.filter(arg => arg.startsWith('--js-flags=')).length, 1);
  assert.ok(!args.some(arg => arg.startsWith('--renderer-cmd-prefix')), 'no cgroup wrapper (it would bypass the zygote and its sandbox)');
});

test('renderer OOM policy: every renderer gets 1000, the browser process and the others keep theirs; a write that fails is reported', () => {
  const procRoot = temporaryDirectory();
  try {
    const processes = [
      { pid: 100, parent: 1, argv: ['/opt/google/chrome/chrome', '--remote-debugging-pipe'] },
      { pid: 103, parent: 100, argv: ['/opt/google/chrome/chrome', '--type=zygote'] },
      { pid: 104, parent: 103, argv: ['/opt/google/chrome/chrome', '--type=renderer'] },
      { pid: 105, parent: 103, argv: ['/opt/google/chrome/chrome', '--type=renderer'] },
    ];
    for (const { pid, parent, argv } of processes) {
      fs.mkdirSync(path.join(procRoot, String(pid)));
      fs.writeFileSync(path.join(procRoot, String(pid), 'status'), `PPid:\t${parent}\nSeccomp:\t0\n`);
      fs.writeFileSync(path.join(procRoot, String(pid), 'cmdline'), `${argv.join('\0')}\0`);
      fs.writeFileSync(path.join(procRoot, String(pid), 'oom_score_adj'), pid === 104 || pid === 105 ? '300' : '0');
    }
    const outcome = applyRendererOomScores({ rootPids: [100], procRoot });
    assert.deepEqual({ renderers: outcome.renderers, applied: outcome.applied, failed: outcome.failed }, { renderers: 2, applied: 2, failed: 0 });
    assert.equal(fs.readFileSync(path.join(procRoot, '104', 'oom_score_adj'), 'utf8'), String(RENDERER_OOM_SCORE_ADJ));
    assert.equal(fs.readFileSync(path.join(procRoot, '100', 'oom_score_adj'), 'utf8'), '0', 'the browser process keeps its value');
    fs.rmSync(path.join(procRoot, '105', 'oom_score_adj'));
    fs.mkdirSync(path.join(procRoot, '105', 'oom_score_adj'));
    const failing = applyRendererOomScores({ rootPids: [100], procRoot });
    assert.equal(failing.failed, 1);
    assert.match(failing.errors[0], /renderer 105/);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

/** A fake /proc with a browser process 100, its zygote 103 and the renderers 104 and 105 (state S, value 300). */
const fakeRendererProc = () => {
  const procRoot = temporaryDirectory();
  const processes = [
    { pid: 100, parent: 1, argv: ['/opt/google/chrome/chrome', '--remote-debugging-pipe'] },
    { pid: 103, parent: 100, argv: ['/opt/google/chrome/chrome', '--type=zygote'] },
    { pid: 104, parent: 103, argv: ['/opt/google/chrome/chrome', '--type=renderer'] },
    { pid: 105, parent: 103, argv: ['/opt/google/chrome/chrome', '--type=renderer'] },
  ];
  for (const { pid, parent, argv } of processes) {
    fs.mkdirSync(path.join(procRoot, String(pid)));
    fs.writeFileSync(path.join(procRoot, String(pid), 'status'), `State:\tS (sleeping)\nPPid:\t${parent}\nSeccomp:\t0\n`);
    fs.writeFileSync(path.join(procRoot, String(pid), 'cmdline'), `${argv.join('\0')}\0`);
    fs.writeFileSync(path.join(procRoot, String(pid), 'oom_score_adj'), pid === 104 || pid === 105 ? '300' : '0');
  }
  return procRoot;
};

/** A write that the kernel refuses with `code` for the renderers in `pids` and lets through for the others. */
const refusingWrite = (code, pids) => (file, value) => {
  if (pids.has(Number(path.basename(path.dirname(file))))) throw Object.assign(new Error(`${code}: permission denied`), { code });
  fs.writeFileSync(file, value);
};

test('renderer OOM policy: EACCES on a zombie renderer is a renderer that is gone, not an error', () => {
  const procRoot = fakeRendererProc();
  try {
    fs.writeFileSync(path.join(procRoot, '105', 'status'), 'State:\tZ (zombie)\nPPid:\t103\nSeccomp:\t0\n');
    const outcome = applyRendererOomScores({ rootPids: [100], procRoot, writeOomScoreAdj: refusingWrite('EACCES', new Set([105])) });
    assert.deepEqual({ applied: outcome.applied, gone: outcome.gone, failed: outcome.failed, errors: outcome.errors }, { applied: 1, gone: 1, failed: 0, errors: [] });
    fs.writeFileSync(path.join(procRoot, '105', 'status'), 'State:\tX (dead)\nPPid:\t103\nSeccomp:\t0\n');
    assert.equal(applyRendererOomScores({ rootPids: [100], procRoot, writeOomScoreAdj: refusingWrite('EPERM', new Set([105])) }).failed, 0, 'EPERM on a dead renderer is gone too');
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('renderer OOM policy: EACCES with the status missing is a renderer that is gone, not an error', () => {
  const procRoot = fakeRendererProc();
  try {
    const write = (file, value) => {
      if (file.includes(`${path.sep}105${path.sep}`)) {
        fs.rmSync(path.join(procRoot, '105', 'status'));
        throw Object.assign(new Error('EACCES: permission denied'), { code: 'EACCES' });
      }
      fs.writeFileSync(file, value);
    };
    const outcome = applyRendererOomScores({ rootPids: [100], procRoot, writeOomScoreAdj: write });
    assert.deepEqual({ applied: outcome.applied, gone: outcome.gone, failed: outcome.failed }, { applied: 1, gone: 1, failed: 0 });
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('renderer OOM policy: EACCES on a live renderer, or with its status unreadable, is an error; its pid reused by a foreign process is gone', () => {
  const procRoot = fakeRendererProc();
  try {
    const live = applyRendererOomScores({ rootPids: [100], procRoot, writeOomScoreAdj: refusingWrite('EACCES', new Set([105])) });
    assert.deepEqual({ gone: live.gone, failed: live.failed, failedPids: live.failedPids }, { gone: 0, failed: 1, failedPids: [105] });
    const unreadableStatus = (file, value) => {
      if (file.includes(`${path.sep}105${path.sep}`)) {
        fs.rmSync(path.join(procRoot, '105', 'status'));
        fs.mkdirSync(path.join(procRoot, '105', 'status'));
        throw Object.assign(new Error('EACCES: permission denied'), { code: 'EACCES' });
      }
      fs.writeFileSync(file, value);
    };
    assert.deepEqual(applyRendererOomScores({ rootPids: [100], procRoot, writeOomScoreAdj: unreadableStatus }).failedPids, [105], 'a status that cannot be read is no proof of an exit');
    fs.rmSync(path.join(procRoot, '105', 'status'), { recursive: true });
    fs.writeFileSync(path.join(procRoot, '105', 'status'), 'State:\tS (sleeping)\nPPid:\t103\nSeccomp:\t0\n');
    const reused = (file, value) => {
      if (file.includes(`${path.sep}105${path.sep}`)) {
        fs.writeFileSync(path.join(procRoot, '105', 'status'), 'State:\tS (sleeping)\nPPid:\t1\nSeccomp:\t0\n');
        fs.writeFileSync(path.join(procRoot, '105', 'cmdline'), '/usr/bin/sleep\0infinity\0');
        throw Object.assign(new Error('EPERM: operation not permitted'), { code: 'EPERM' });
      }
      fs.writeFileSync(file, value);
    };
    const outcome = applyRendererOomScores({ rootPids: [100], procRoot, writeOomScoreAdj: reused });
    assert.deepEqual({ gone: outcome.gone, failed: outcome.failed }, { gone: 1, failed: 0 });
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('renderer OOM watch: EACCES on a live renderer in one round keeps the state and reports the errors; in two rounds in a row it is failing, logged at warn', () => {
  const procRoot = fakeRendererProc();
  mock.timers.enable({ apis: ['setInterval'] });
  try {
    const refused = new Set();
    const logged = [];
    const watch = watchRendererOomScores(null, { log: (level, message, fields) => logged.push({ level, message, fields }), procRoot, rootPids: [100], writeOomScoreAdj: refusingWrite('EACCES', refused) });
    assert.equal(watch.state().state, 'applied');
    assert.equal(watch.state().renderers, 2);
    fs.writeFileSync(path.join(procRoot, '104', 'oom_score_adj'), '300');
    refused.add(104);
    mock.timers.tick(RENDERER_OOM_INTERVAL_MS);
    assert.equal(watch.state().state, 'applied', 'one failed round is not failing');
    assert.deepEqual(watch.state().errors, ['renderer 104: EACCES']);
    assert.deepEqual(logged, []);
    refused.delete(104);
    mock.timers.tick(RENDERER_OOM_INTERVAL_MS);
    assert.deepEqual({ state: watch.state().state, errors: watch.state().errors }, { state: 'applied', errors: [] });
    fs.writeFileSync(path.join(procRoot, '104', 'oom_score_adj'), '300');
    refused.add(104);
    mock.timers.tick(RENDERER_OOM_INTERVAL_MS);
    assert.equal(watch.state().state, 'applied');
    mock.timers.tick(RENDERER_OOM_INTERVAL_MS);
    assert.equal(watch.state().state, 'failing', 'the same live renderer failed in two rounds in a row');
    assert.deepEqual(logged.map(entry => entry.level), ['warn']);
    assert.match(logged[0].message, /renderer OOM score not applied/);
    assert.deepEqual(logged[0].fields.errors, ['renderer 104: EACCES']);
    refused.delete(104);
    mock.timers.tick(RENDERER_OOM_INTERVAL_MS);
    assert.equal(watch.state().state, 'applied');
    assert.deepEqual(logged.map(entry => [entry.level, entry.message]).at(-1), ['info', 'renderer OOM score applied again']);
    watch.stop();
  } finally {
    mock.timers.reset();
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('downloads directory: private (0700) even when it existed with another mode', () => {
  const directory = temporaryDirectory();
  try {
    const target = path.join(directory, 'downloads');
    fs.mkdirSync(target, { mode: 0o777 });
    fs.chmodSync(target, 0o777);
    const prepared = prepareDownloadsDirectory({ RENDER_DOWNLOADS_DIR: target });
    assert.equal(prepared.directory, target);
    assert.equal(fs.statSync(target).mode & 0o777, 0o700);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

/** A session whose tabs are stand-ins: closing a page fires its close listeners. */
const sessionWithStandInTabs = () => {
  const session = new BrowserSession({ key: 'k', callerClass: 'dev', browser: null, options: {}, log: () => {}, limits: { ...SESSION_LIMITS } });
  const pages = [];
  const addTab = () => {
    const listeners = [];
    const page = { closed: false, on: (event, listener) => { if (event === 'close') listeners.push(listener); }, close: async () => { page.closed = true; for (const listener of listeners) listener(); } };
    pages.push(page);
    const id = `t${++session.tabCounter}`;
    page.on('close', () => session.tabs.delete(id));
    session.tabs.set(id, { id, page });
    session.activeTab ??= id;
    return id;
  };
  session.context = { close: async () => {} };
  session.openTab = async () => ({ id: addTab() });
  return { session, addTab, pages };
};

test('R-B4 action timeout stops the work: the tab it ran in is closed and a blank one opened; a second timeout within a minute closes the session', async () => {
  const { session, addTab, pages } = sessionWithStandInTabs();
  const first = addTab();
  const never = () => new Promise(() => {});
  const answer = await session.run(never, 20);
  assert.equal(answer.reason, 'TIMEOUT');
  assert.equal(answer.tabClosed, first);
  assert.ok(pages[0].closed, 'the page of the timed-out action is closed (its scripts end with it)');
  assert.ok(answer.tabOpened, 'a blank tab takes its place');
  assert.equal(session.isClosed, false);
  const second = await session.run(never, 20);
  assert.equal(second.reason, 'TIMEOUT');
  assert.equal(second.sessionClosed, true);
  assert.equal(session.closed.cause, 'actionTimeout');
});


// ---- review of 1.1.0: the renderer's own fetches through the proxy, the guard's new ranges, revocations sent again

/**
 * A tiny stand-in of the proxy for the Node path: answers the self-test host with `ok <nonce>`, refuses anything else
 * with 403 and the refusal body; `requireAuth` checks only that a Proxy-Authorization header came.
 */
const startProxyStandIn = (answer = null) => new Promise(resolve => {
  const seen = [];
  const server = http.createServer((request, response) => {
    seen.push({ url: request.url, authorized: Boolean(request.headers['proxy-authorization']) });
    if (answer) return answer(request, response);
    const url = new URL(request.url);
    if (url.hostname === SELF_TEST_HOST) {
      response.writeHead(200, { 'Content-Type': 'text/plain' });
      return response.end(`ok ${url.pathname.slice(1)}\n`);
    }
    response.writeHead(403, { 'Content-Type': 'text/plain' });
    response.end(PROXY_REFUSAL_BODY);
  });
  server.listen(0, '127.0.0.1', () => resolve({ server, seen, port: server.address().port }));
});

const proxySettingsFor = port => ({ server: `http://127.0.0.1:${port}`, host: '127.0.0.1', port, signingKey: deriveSigningKey(Buffer.from(BASE_KEY)) });

test('fetch self-test: the Node path reaches the self-test host through the proxy and loopback is refused by it', async () => {
  const proxy = await startProxyStandIn();
  setProxyEndpoint({ addresses: new Set(['127.0.0.1']), port: proxy.port });
  try {
    const outcome = await runEgressFetchSelfTest(proxySettingsFor(proxy.port), { loopbackPort: 9, longestLifetimeSeconds: 7500 });
    assert.equal(outcome.passed, true);
    assert.equal(proxy.seen.length, 2);
    assert.ok(proxy.seen.every(entry => entry.authorized), 'both carried the credential');
    assert.match(proxy.seen[0].url, new RegExp(`^http://${SELF_TEST_HOST.replace(/\./g, '\\.')}/`));
    assert.equal(proxy.seen[1].url, 'http://127.0.0.1:9/healthz');
  } finally {
    setProxyEndpoint(null);
    proxy.server.close();
  }
});

test('fetch self-test: a 407 for the longest credential names the lifetime mismatch; an answer not from the proxy\'s endpoint fails', async () => {
  const refusing = await startProxyStandIn((request, response) => { response.writeHead(407); response.end(); });
  setProxyEndpoint({ addresses: new Set(['127.0.0.1']), port: refusing.port });
  try {
    await assert.rejects(runEgressFetchSelfTest(proxySettingsFor(refusing.port), { loopbackPort: 9, longestLifetimeSeconds: 90_000 }), /EGRESS_PROXY_MAX_CREDENTIAL_SECONDS.*RENDER_SESSION_MAX_SECONDS/);
  } finally {
    setProxyEndpoint(null);
    refusing.server.close();
  }
  const proxy = await startProxyStandIn();
  // the endpoint the renderer expects is another one: the connection did not end at the proxy
  setProxyEndpoint({ addresses: new Set(['10.96.0.42']), port: 3128 });
  try {
    await assert.rejects(runEgressFetchSelfTest(proxySettingsFor(proxy.port), { loopbackPort: 9, longestLifetimeSeconds: 3600 }), /did not go through the proxy/);
  } finally {
    setProxyEndpoint(null);
    proxy.server.close();
  }
});

test('the longest credential: a session\'s maximum age + 300 s, at least the own fetches\' hour; Node 24.5.0 is the first with proxyEnv', () => {
  assert.equal(longestCredentialLifetimeSeconds({}), 3600);
  assert.equal(longestCredentialLifetimeSeconds({ sessionMaxAgeMs: 2 * 3600 * 1000 }), 7500);
  assert.equal(supportsAgentProxyEnv('24.5.0'), true);
  assert.equal(supportsAgentProxyEnv('24.22.2'), true);
  assert.equal(supportsAgentProxyEnv('26.0.0'), true);
  assert.equal(supportsAgentProxyEnv('24.4.9'), false);
  assert.equal(supportsAgentProxyEnv('22.21.0'), false);
});

test('guarded fetch through the proxy: a connection that does not end at the proxy\'s endpoint fails closed (EGRESS_BYPASS)', async () => {
  const proxy = await startProxyStandIn((request, response) => { response.writeHead(200, { 'Content-Type': 'text/plain' }); response.end('internal'); });
  const agents = new EgressFetchAgents(proxySettingsFor(proxy.port));
  const { setEgressFetchAgents } = await import('../lib/fetch.mjs');
  const publicGuard = new AddressGuard(async () => [{ address: '93.184.216.34', family: 4 }]);
  setEgressFetchAgents(agents);
  try {
    // the expected endpoint is the stand-in: the fetch passes
    setProxyEndpoint({ addresses: new Set(['127.0.0.1']), port: proxy.port });
    const passed = await runAsEgressTenant('acme-prod', () => guardedFetch('http://example.com/file', { guard: publicGuard }));
    assert.equal(passed.reason, 'OK');
    assert.equal(passed.body.toString(), 'internal');
    // the expected endpoint is elsewhere: what answered is no proxy, nothing is read
    setProxyEndpoint({ addresses: new Set(['10.96.0.42']), port: 3128 });
    const refused = await runAsEgressTenant('acme-prod', () => guardedFetch('http://example.com/file', { guard: publicGuard }));
    assert.equal(refused.reason, 'FETCH_FAILED');
    assert.equal(refused.cause?.code, 'EGRESS_BYPASS');
    assert.equal(refused.body, undefined);
    // no endpoint known at all: fail closed as well
    setProxyEndpoint(null);
    assert.equal(isProxyEndpoint('127.0.0.1', proxy.port), false);
  } finally {
    setEgressFetchAgents(null);
    setProxyEndpoint(null);
    proxy.server.close();
  }
});

test('guard: Azure WireServer, site-local, Teredo and IPv4-translated addresses are refused, as literals and as DNS answers; Service names never resolve', async () => {
  const guard = new AddressGuard(async host => (host === 'wire.example' ? [{ address: '168.63.129.16', family: 4 }] : [{ address: '2001:0:4136:e378:8000:63bf:3fff:fdd2', family: 6 }]));
  for (const url of ['http://168.63.129.16/machine?comp=goalstate', 'http://[fec0::1]/', 'http://[2001::1]/', 'http://[::ffff:0:a00:1]/', 'http://wire.example/', 'http://teredo.example/']) {
    assert.equal(await guard.classifyUrl(url), 'BLOCKED', url);
  }
  const resolved = [];
  const serviceGuard = new AddressGuard(async host => { resolved.push(host); return [{ address: '93.184.216.34', family: 4 }]; });
  assert.equal(await serviceGuard.classifyUrl('https://kubernetes.default.svc/'), 'BLOCKED');
  assert.deepEqual(resolved, []);
  assert.equal(await new AddressGuard().classifyUrl('http://168.63.129.17/'), 'PUBLIC', 'the neighbour stays public');
});

test('revocations: one that did not reach every replica is sent again until a round reaches all, or until it expired', async () => {
  let now = 1_000_000_000_000;
  const answers = [{ sent: 1, failed: 1 }, { sent: 2, failed: 0 }];
  const sent = [];
  const pending = new PendingRevocations({ now: () => now, revoke: async (settings, credential) => { sent.push(credential.contextId); return answers.shift() ?? { sent: 2, failed: 0 }; } });
  pending.add({ contextId: 'a'.repeat(32), expiresAt: now / 1000 + 600, tenant: 'acme-prod' });
  pending.add({ contextId: 'b'.repeat(32), expiresAt: now / 1000 - 1, tenant: 'acme-prod' });
  let round = await pending.retry({});
  assert.deepEqual(round, { retried: 1, done: 0, expired: 1 });
  assert.equal(pending.count(), 1, 'still pending after a failed replica');
  round = await pending.retry({});
  assert.deepEqual(round, { retried: 1, done: 1, expired: 0 });
  assert.equal(pending.count(), 0);
  assert.deepEqual(sent, ['a'.repeat(32), 'a'.repeat(32)]);
  now += 1;
});
