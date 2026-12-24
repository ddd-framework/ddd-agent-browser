// Own pages on non-public hosts (lib/own-page.mjs): the deployment's list, the backend's purpose token, the pinned
// addresses in the address guard, and the request fields of the stateless route.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
  canonicalHost, checkOwnPageRequest, isOpenableOwnPageAddress, normaliseAddress, statelessRouteFeatures, OWN_PAGE_TOKEN_PURPOSE, ownPageSettingsFromEnv,
  parseOwnPageHostEntry, proxyOptionWithDirectHost, resolveOwnPageAddresses, verifyOwnPageToken,
} from '../lib/own-page.mjs';
import { AddressGuard } from '../lib/guard.mjs';
import { validateScreenshotJob } from '../lib/job.mjs';
import { isSecretVariable } from '../lib/secret-files.mjs';

/** The backend's APP_SECURITY_JWT_SIGNING_KEY of these tests, and the purpose key derived from it as Core derives it. */
const BASE_KEY = 'test-base-key-of-at-least-16-characters';
const derivePurposeKey = (purpose, baseKey = BASE_KEY) => crypto.createHmac('sha256', baseKey).update(`ddd-jwt-purpose:${purpose}`).digest();
const KEY = derivePurposeKey(OWN_PAGE_TOKEN_PURPOSE);
const NOW = 1_800_000_000;

/** A token as firebase/php-jwt writes it (header typ before alg), signed with `key`. */
const signToken = (claims, { key = KEY, header = { typ: 'JWT', alg: 'HS256' } } = {}) => {
  const encode = value => Buffer.from(JSON.stringify(value)).toString('base64url');
  const signingInput = `${encode(header)}.${encode(claims)}`;
  const signature = crypto.createHmac('sha256', key).update(signingInput).digest('base64url');
  return `${signingInput}.${signature}`;
};
const ownPageClaims = (url, fields = {}) => ({ url, expiresAt: NOW + 120, jwtPurpose: OWN_PAGE_TOKEN_PURPOSE, ...fields });

const SETTINGS = { hosts: new Map([['preview.example.com', new Set(['80', '443', '8080'])], ['10.20.30.40', new Set(['80', '443'])], ['fd00::5', new Set(['8443'])]]), key: KEY };

/** The environment of a stateless renderer behind the egress proxy (the only place own pages run). */
const OWN_PAGE_ENV = { RENDER_ROLE: 'stateless', RENDER_EGRESS_PROXY_URL: 'http://egress-proxy:3128' };

test('own page settings: unset is none; half a setting, a wildcard, a bad port or a loopback entry stop the start; the key from a file', () => {
  assert.equal(ownPageSettingsFromEnv({}), null);
  const key = KEY.toString('hex');
  const env = fields => ({ ...OWN_PAGE_ENV, ...fields });
  assert.throws(() => ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: 'preview.example.com' })), /without RENDER_OWN_PAGE_TOKEN_KEY/);
  assert.throws(() => ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_TOKEN_KEY: key })), /without RENDER_OWN_PAGE_HOSTS/);
  assert.throws(() => ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: 'preview.example.com', RENDER_OWN_PAGE_TOKEN_KEY: 'short' })), /64 hex/);
  assert.throws(() => ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: '*.example.com', RENDER_OWN_PAGE_TOKEN_KEY: key })), /wildcards/);
  for (const badPort of ['preview.example.com:0', 'preview.example.com:65536', 'preview.example.com:', '[fd00::5]:99999']) {
    assert.throws(() => ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: badPort, RENDER_OWN_PAGE_TOKEN_KEY: key })), /no valid port/, badPort);
  }
  for (const noHost of ['https://preview.example.com', 'preview.example.com/path', 'localhost', '[preview.example.com]:80', 'a:b:c', 'preview.example.com:80a']) {
    assert.throws(() => ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: noHost, RENDER_OWN_PAGE_TOKEN_KEY: key })), /no host name/, noHost);
  }
  for (const neverOpened of ['127.0.0.1', '[::1]:8080', '169.254.169.254', '[fd00:ec2::254]', '100.100.100.200', '64:ff9b::a14:1e28', '[::ffff:7f00:1]']) {
    assert.throws(() => ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: neverOpened, RENDER_OWN_PAGE_TOKEN_KEY: key })), /loopback, link-local, multicast, metadata or NAT64/, neverOpened);
  }
  const settings = ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: ' Preview.Example.com , 10.20.30.40, preview.example.com:8080, [FD00:0:0::05]:8443 ', RENDER_OWN_PAGE_TOKEN_KEY: key }));
  assert.deepEqual([...settings.hosts.keys()], ['preview.example.com', '10.20.30.40', 'fd00::5'], 'IPv6 in its canonical form');
  assert.deepEqual([...settings.hosts.get('preview.example.com')], ['80', '443', '8080'], 'a host without a port opens 80 and 443, an entry with one adds that port');
  assert.deepEqual([...settings.hosts.get('fd00::5')], ['8443']);
  assert.ok(settings.key.equals(KEY));
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'own-page-key-'));
  fs.writeFileSync(path.join(directory, 'key'), `${key}\n`);
  const fromFile = ownPageSettingsFromEnv(env({ RENDER_OWN_PAGE_HOSTS: 'preview.example.com', RENDER_OWN_PAGE_TOKEN_KEY_FILE: path.join(directory, 'key') }));
  assert.ok(fromFile.key.equals(KEY));
  assert.ok(isSecretVariable('RENDER_OWN_PAGE_TOKEN_KEY') && isSecretVariable('RENDER_OWN_PAGE_TOKEN_KEY_FILE'), 'forgotten after the start like every secret');
});

test('own page settings: only on a stateless renderer behind the egress proxy; the role all or no proxy stops the start', () => {
  const settings = { RENDER_OWN_PAGE_HOSTS: 'preview.example.com', RENDER_OWN_PAGE_TOKEN_KEY: KEY.toString('hex') };
  assert.ok(ownPageSettingsFromEnv({ ...settings, RENDER_EGRESS_PROXY_URL: 'http://egress-proxy:3128' }), 'RENDER_ROLE unset is stateless');
  assert.throws(() => ownPageSettingsFromEnv({ ...settings, ...OWN_PAGE_ENV, RENDER_ROLE: 'all' }), /needs RENDER_ROLE=stateless, not "all"/);
  assert.throws(() => ownPageSettingsFromEnv({ ...settings, ...OWN_PAGE_ENV, RENDER_ROLE: 'session' }), /needs RENDER_ROLE=stateless/);
  assert.throws(() => ownPageSettingsFromEnv({ ...settings, RENDER_ROLE: 'stateless' }), /needs the egress proxy \(RENDER_EGRESS_PROXY_URL\)/);
  assert.throws(() => ownPageSettingsFromEnv({ ...settings, RENDER_ROLE: 'stateless', RENDER_EGRESS_PROXY_URL: ' ' }), /needs the egress proxy/);
  assert.equal(ownPageSettingsFromEnv({ RENDER_ROLE: 'all' }), null, 'no own pages: every role and no proxy as before');
});

test('own page hosts: entries and IP literals compare in their canonical form', () => {
  assert.deepEqual(parseOwnPageHostEntry('Preview.Example.com.'), { host: 'preview.example.com', ports: ['80', '443'] });
  assert.deepEqual(parseOwnPageHostEntry('preview.example.com:08080'), { host: 'preview.example.com', ports: ['8080'] });
  assert.deepEqual(parseOwnPageHostEntry('FD00:0000::0005'), { host: 'fd00::5', ports: ['80', '443'] }, 'a bare IPv6 literal has no port');
  assert.deepEqual(parseOwnPageHostEntry('[fd00::5]:443'), { host: 'fd00::5', ports: ['443'] });
  assert.equal(canonicalHost('[2001:DB8:0:0:1:0:0:1]'), '2001:db8::1:0:0:1');
  assert.equal(canonicalHost('[::ffff:10.20.30.40]'), '::ffff:a14:1e28');
  assert.equal(normaliseAddress('::ffff:a14:1e28'), '10.20.30.40', 'an IPv4-mapped address is judged as its IPv4 address');
  assert.equal(normaliseAddress('[::FFFF:10.20.30.40]'), '10.20.30.40');
});

test('own page token: a token of the backend verifies; another key, purpose, algorithm, expiry or a long life is refused', () => {
  const url = 'https://preview.example.com/drafts/7';
  const options = { nowSeconds: NOW };
  assert.deepEqual(verifyOwnPageToken(signToken(ownPageClaims(url)), KEY, options), { url, expiresAt: NOW + 120 });
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url), { key: derivePurposeKey(OWN_PAGE_TOKEN_PURPOSE, 'another-base-key-of-16-chars') }), KEY, options), null, 'another backend');
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url), { key: derivePurposeKey('clouddrive.content') }), KEY, options), null, 'the key of another purpose');
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url, { jwtPurpose: 'clouddrive.content' })), KEY, options), null, 'another purpose claim');
  assert.equal(verifyOwnPageToken(signToken({ url, expiresAt: NOW + 120 }), KEY, options), null, 'a plain token without a purpose');
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url), { header: { alg: 'none' } }), KEY, options), null, 'alg none');
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url), { header: { alg: 'HS512' } }), KEY, options), null, 'another algorithm');
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url, { expiresAt: NOW - 1 })), KEY, options), null, 'expired');
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url, { expiresAt: NOW + 3600 })), KEY, options), null, 'valid for an hour');
  assert.equal(verifyOwnPageToken(signToken(ownPageClaims(url, { expiresAt: String(NOW + 60) })), KEY, options), null, 'a string expiry');
  const token = signToken(ownPageClaims(url));
  const [header, , signature] = token.split('.');
  const forged = `${header}.${Buffer.from(JSON.stringify(ownPageClaims('https://10.20.30.40/'))).toString('base64url')}.${signature}`;
  assert.equal(verifyOwnPageToken(forged, KEY, options), null, 'a changed payload');
  assert.equal(verifyOwnPageToken('a.b', KEY, options), null);
  assert.equal(verifyOwnPageToken('x'.repeat(5000), KEY, options), null);
  assert.equal(verifyOwnPageToken(null, KEY, options), null);
});

test('own page request: the token must name exactly the request URL on a host of the deployment list', () => {
  const options = { nowSeconds: NOW };
  const job = url => ({ url: new URL(url).href, ownPageToken: signToken(ownPageClaims(url)) });
  assert.deepEqual(checkOwnPageRequest(job('https://preview.example.com/drafts/7'), SETTINGS, options), { host: 'preview.example.com', ports: ['80', '443', '8080'], url: 'https://preview.example.com/drafts/7' });
  assert.equal(checkOwnPageRequest(job('http://preview.example.com:8080/draft'), SETTINGS, options).host, 'preview.example.com');
  assert.match(checkOwnPageRequest(job('http://preview.example.com:9000/draft'), SETTINGS, options).refusal, /port is not one/, 'a port the entry does not name');
  assert.match(checkOwnPageRequest(job('http://10.20.30.40:8080/draft'), SETTINGS, options).refusal, /port is not one/, 'a host without a port opens 80 and 443 only');
  assert.deepEqual(checkOwnPageRequest(job('https://[FD00:0::5]:8443/draft'), SETTINGS, options).ports, ['8443'], 'an IPv6 literal in another spelling is the same host');
  assert.match(checkOwnPageRequest(job('https://[fd00::5]/draft'), SETTINGS, options).refusal, /port is not one/);
  assert.match(checkOwnPageRequest(job('https://preview.example.com/'), null, options).refusal, /opens no own pages/);
  assert.match(checkOwnPageRequest(job('https://internal.example.com/'), SETTINGS, options).refusal, /not one of this renderer/);
  const otherUrl = { url: 'https://preview.example.com/other', ownPageToken: signToken(ownPageClaims('https://preview.example.com/drafts/7')) };
  assert.match(checkOwnPageRequest(otherUrl, SETTINGS, options).refusal, /another URL/);
  // the backend's URL without a trailing slash is the same page as the renderer's normalised one
  assert.equal(checkOwnPageRequest({ url: 'https://preview.example.com/', ownPageToken: signToken(ownPageClaims('https://preview.example.com')) }, SETTINGS, options).host, 'preview.example.com');
});

test('own page addresses: resolved once and pinned; loopback, link-local and metadata addresses are never opened', async () => {
  const lookupTo = addresses => async () => addresses.map(address => ({ address, family: address.includes(':') ? 6 : 4 }));
  assert.deepEqual([...(await resolveOwnPageAddresses('preview.example.com', lookupTo(['10.1.2.3']))).addresses], ['10.1.2.3']);
  assert.match((await resolveOwnPageAddresses('preview.example.com', lookupTo(['10.1.2.3', '127.0.0.1']))).refusal, /loopback/);
  assert.match((await resolveOwnPageAddresses('preview.example.com', lookupTo(['169.254.169.254']))).refusal, /loopback/);
  const unresolvable = await resolveOwnPageAddresses('preview.example.com', async () => { throw Object.assign(new Error('nx'), { code: 'ENOTFOUND' }); });
  assert.equal(unresolvable.unresolvable, true);
  assert.equal(isOpenableOwnPageAddress('192.168.1.10'), true);
  assert.equal(isOpenableOwnPageAddress('::1'), false);
  assert.equal(isOpenableOwnPageAddress('::ffff:127.0.0.1'), false);
  assert.equal(isOpenableOwnPageAddress('fd00::1'), true);
  for (const metadata of ['fd00:ec2::254', '100.100.100.200', '64:ff9b::a9fe:a9fe', '64:ff9b:1::a00:1', '::ffff:a9fe:a9fe', '168.63.129.16']) {
    assert.equal(isOpenableOwnPageAddress(metadata), false, metadata);
  }
  assert.match((await resolveOwnPageAddresses('preview.example.com', lookupTo(['fd00:ec2::254']))).refusal, /loopback/, 'AWS IPv6 IMDS');
});

test('guard with an own-page grant: only the granted host at its pinned addresses and ports; every other private target stays blocked', async () => {
  const answers = { 'preview.example.com': ['10.1.2.3'], 'other.example.com': ['10.1.2.3'], 'www.example.com': ['93.184.215.14'] };
  const lookup = async host => {
    if (!answers[host]) throw Object.assign(new Error('nx'), { code: 'ENOTFOUND' });
    return answers[host].map(address => ({ address, family: 4 }));
  };
  const grant = { host: 'preview.example.com', ports: ['8080'], addresses: new Set(['10.1.2.3']) };
  const guard = new AddressGuard(lookup, { ownPageGrant: grant });
  assert.equal(await guard.classifyUrl('http://preview.example.com:8080/draft'), 'PUBLIC');
  assert.equal(await guard.classifyUrl('https://preview.example.com/style.css'), 'BLOCKED', 'an entry with a port opens that port alone, not 443');
  assert.equal(await guard.classifyUrl('http://preview.example.com/'), 'BLOCKED', 'nor 80');
  assert.equal(await guard.classifyUrl('http://preview.example.com:9000/'), 'BLOCKED', 'another port of the host');
  assert.equal(await guard.classifyWebSocketUrl('ws://preview.example.com:8080/live'), 'PUBLIC', 'a WebSocket on the granted port');
  assert.equal(await guard.classifyWebSocketUrl('ws://preview.example.com:9000/live'), 'BLOCKED', 'a WebSocket on another port');
  assert.equal(guard.checkConnectedEndpoint({ url: 'http://preview.example.com:8080/', address: '10.1.2.3', port: 443 }), 'BLOCKED', 'connected on a port outside the grant');
  const defaultPorts = new AddressGuard(lookup, { ownPageGrant: { host: 'preview.example.com', ports: ['80', '443'], addresses: new Set(['10.1.2.3']) } });
  assert.equal(await defaultPorts.classifyUrl('https://preview.example.com/style.css'), 'PUBLIC');
  assert.equal(await defaultPorts.classifyUrl('http://preview.example.com:8080/'), 'BLOCKED', 'a host without a port: 80 and 443 only');
  assert.equal(await guard.classifyUrl('http://other.example.com/'), 'BLOCKED', 'another name at the same private address');
  assert.equal(await guard.classifyUrl('http://10.1.2.3:8080/'), 'BLOCKED', 'the address itself is no grant');
  assert.equal(await guard.classifyUrl('https://www.example.com/font.woff2'), 'PUBLIC', 'public resources keep the public rule');
  assert.equal(guard.checkConnectedEndpoint({ url: 'http://preview.example.com:8080/', address: '10.1.2.3', port: 8080 }), 'PUBLIC');
  assert.equal(guard.checkConnectedEndpoint({ url: 'http://preview.example.com:8080/', address: '10.9.9.9', port: 8080 }), 'BLOCKED', 'Chrome connected to another address (rebinding)');
  assert.equal(await guard.classifyUrl('http://preview.example.com:8080/next'), 'BLOCKED', 'blocked for the rest of the render');
  // a host that resolves to another address during the render (the DNS answer changed) is blocked
  answers['preview.example.com'] = ['10.1.2.3', '10.7.7.7'];
  const rebound = new AddressGuard(lookup, { ownPageGrant: grant });
  assert.equal(await rebound.classifyUrl('http://preview.example.com:8080/'), 'BLOCKED');
  // without a grant the host is private as before
  answers['preview.example.com'] = ['10.1.2.3'];
  assert.equal(await new AddressGuard(lookup).classifyUrl('http://preview.example.com/'), 'BLOCKED');
});

test('own page with the egress proxy: the context reaches the granted host directly on its ports alone, nothing else bypasses the proxy', () => {
  const option = proxyOptionWithDirectHost({ server: 'http://proxy:3128', username: 'u', password: 'p', bypass: '<-loopback>' }, 'preview.example.com', ['80', '443']);
  assert.equal(option.bypass, '<-loopback>,preview.example.com:80,preview.example.com:443');
  assert.equal(option.server, 'http://proxy:3128');
  assert.equal(proxyOptionWithDirectHost({ bypass: '<-loopback>' }, 'fd00::5', ['8443']).bypass, '<-loopback>,[fd00::5]:8443');
});

test('screenshot job: readWindowValue takes one property name only; its wait and size never above the deployment; ownPageToken is a bounded string', () => {
  const base = { url: 'https://www.example.com/' };
  const job = validateScreenshotJob({ ...base, readWindowValue: '__pageMetrics$1', readWindowValueTimeoutMs: 2000, readWindowValueMaxBytes: 1000 });
  assert.equal(job.readWindowValue, '__pageMetrics$1');
  assert.equal(job.readWindowValueTimeoutMs, 2000);
  assert.equal(job.readWindowValueMaxBytes, 1000);
  for (const refused of ['a.b', 'a[0]', 'alert(1)', '1abc', '', 'x'.repeat(65), 'a b', '__proto__', 'constructor', 'document', 42, ['a']]) {
    assert.throws(() => validateScreenshotJob({ ...base, readWindowValue: refused }), error => error.statusCode === 400, JSON.stringify(refused));
  }
  assert.throws(() => validateScreenshotJob({ ...base, readWindowValue: 'm', readWindowValueTimeoutMs: 10 ** 9 }), /readWindowValueTimeoutMs/);
  assert.throws(() => validateScreenshotJob({ ...base, readWindowValue: 'm', readWindowValueMaxBytes: 10 ** 9 }), /readWindowValueMaxBytes/);
  assert.equal(validateScreenshotJob(base).readWindowValue, null);
  assert.equal(validateScreenshotJob({ ...base, ownPageToken: 'a.b.c' }).ownPageToken, 'a.b.c');
  assert.throws(() => validateScreenshotJob({ ...base, ownPageToken: 'x'.repeat(5000) }), /ownPageToken/);
  assert.throws(() => validateScreenshotJob({ ...base, ownPageToken: 'a.b.c', engine: 'camoufox' }), /Chrome only/);
  assert.equal(validateScreenshotJob({ ...base, fullPage: true, maxPageHeight: 10_000 }).maxPageHeight, 10_000, 'a 10,000 px page fits the default cap');
});

test('healthz features of the stateless route: windowValue always, ownPageHosts only while own pages are configured', () => {
  assert.deepEqual(statelessRouteFeatures(null), ['windowValue']);
  assert.deepEqual(statelessRouteFeatures(SETTINGS), ['windowValue', 'ownPageHosts']);
});

test('own-page origins for Chrome: http origins of the granted hosts and ports alone, IPv6 in brackets, none without own pages', async () => {
  const { ownPageSecureOriginsOf } = await import('../lib/own-page.mjs');
  assert.deepEqual(ownPageSecureOriginsOf(null), []);
  const hosts = new Map([
    ['website.dev.svc.cluster.local', new Set(['3000'])],
    ['preview.internal', new Set(['443', '80'])],
    ['fd00::5', new Set(['8080'])],
  ]);
  assert.deepEqual(ownPageSecureOriginsOf({ hosts }), [
    'http://website.dev.svc.cluster.local:3000',
    'http://preview.internal',
    'http://preview.internal:443',
    'http://[fd00::5]:8080',
  ]);
});

test('chrome flags: the own-page origins are one --unsafely-treat-insecure-origin-as-secure, absent without own pages', async () => {
  const { chromeArguments } = await import('../lib/chrome-arguments.mjs');
  assert.ok(!chromeArguments({ sandbox: false }).some(arg => arg.startsWith('--unsafely-treat-insecure-origin-as-secure')));
  const args = chromeArguments({ sandbox: false, insecureOriginsTreatedAsSecure: ['http://a.internal:3000', 'http://b.internal'] });
  assert.deepEqual(args.filter(arg => arg.startsWith('--unsafely-treat-insecure-origin-as-secure')), ['--unsafely-treat-insecure-origin-as-secure=http://a.internal:3000,http://b.internal']);
  assert.equal(args.filter(arg => arg.startsWith('--disable-features=')).length, 1, 'the Local Network Access check itself stays on');
  assert.ok(!args.some(arg => arg.includes('LocalNetworkAccessChecks')));
});
