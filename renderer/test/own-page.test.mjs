// Own pages on non-public hosts (lib/own-page.mjs): the deployment's list, the backend's purpose token, the pinned
// addresses in the address guard, and the request fields of the stateless route.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
  checkOwnPageRequest, isOpenableOwnPageAddress, statelessRouteFeatures, OWN_PAGE_TOKEN_PURPOSE, ownPageSettingsFromEnv, proxyOptionWithDirectHost,
  resolveOwnPageAddresses, verifyOwnPageToken,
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

const SETTINGS = { hosts: new Set(['preview.example.com', '10.20.30.40']), key: KEY };

test('own page settings: unset is none; half a setting, a wildcard, a port or a loopback entry stop the start; the key from a file', () => {
  assert.equal(ownPageSettingsFromEnv({}), null);
  assert.throws(() => ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: 'preview.example.com' }), /without RENDER_OWN_PAGE_TOKEN_KEY/);
  assert.throws(() => ownPageSettingsFromEnv({ RENDER_OWN_PAGE_TOKEN_KEY: KEY.toString('hex') }), /without RENDER_OWN_PAGE_HOSTS/);
  assert.throws(() => ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: 'preview.example.com', RENDER_OWN_PAGE_TOKEN_KEY: 'short' }), /64 hex/);
  const key = KEY.toString('hex');
  assert.throws(() => ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: '*.example.com', RENDER_OWN_PAGE_TOKEN_KEY: key }), /wildcards/);
  assert.throws(() => ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: 'preview.example.com:8080', RENDER_OWN_PAGE_TOKEN_KEY: key }), /no host name/);
  assert.throws(() => ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: '127.0.0.1', RENDER_OWN_PAGE_TOKEN_KEY: key }), /loopback/);
  assert.throws(() => ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: 'localhost', RENDER_OWN_PAGE_TOKEN_KEY: key }), /no host name/);
  const settings = ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: ' Preview.Example.com , 10.20.30.40 ', RENDER_OWN_PAGE_TOKEN_KEY: key });
  assert.deepEqual([...settings.hosts], ['preview.example.com', '10.20.30.40']);
  assert.ok(settings.key.equals(KEY));
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'own-page-key-'));
  fs.writeFileSync(path.join(directory, 'key'), `${key}\n`);
  const fromFile = ownPageSettingsFromEnv({ RENDER_OWN_PAGE_HOSTS: 'preview.example.com', RENDER_OWN_PAGE_TOKEN_KEY_FILE: path.join(directory, 'key') });
  assert.ok(fromFile.key.equals(KEY));
  assert.ok(isSecretVariable('RENDER_OWN_PAGE_TOKEN_KEY') && isSecretVariable('RENDER_OWN_PAGE_TOKEN_KEY_FILE'), 'forgotten after the start like every secret');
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
  assert.deepEqual(checkOwnPageRequest(job('https://preview.example.com/drafts/7'), SETTINGS, options), { host: 'preview.example.com', port: '', url: 'https://preview.example.com/drafts/7' });
  assert.deepEqual(checkOwnPageRequest(job('http://preview.example.com:8080/draft'), SETTINGS, options).port, '8080');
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
});

test('guard with an own-page grant: only the granted host at its pinned addresses and port; every other private target stays blocked', async () => {
  const answers = { 'preview.example.com': ['10.1.2.3'], 'other.example.com': ['10.1.2.3'], 'www.example.com': ['93.184.215.14'] };
  const lookup = async host => {
    if (!answers[host]) throw Object.assign(new Error('nx'), { code: 'ENOTFOUND' });
    return answers[host].map(address => ({ address, family: 4 }));
  };
  const grant = { host: 'preview.example.com', port: '8080', addresses: new Set(['10.1.2.3']) };
  const guard = new AddressGuard(lookup, { ownPageGrant: grant });
  assert.equal(await guard.classifyUrl('http://preview.example.com:8080/draft'), 'PUBLIC');
  assert.equal(await guard.classifyUrl('https://preview.example.com/style.css'), 'PUBLIC');
  assert.equal(await guard.classifyUrl('http://preview.example.com:9000/'), 'BLOCKED', 'another port of the host');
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

test('own page with the egress proxy: the context reaches the granted host directly, nothing else bypasses the proxy', () => {
  const option = proxyOptionWithDirectHost({ server: 'http://proxy:3128', username: 'u', password: 'p', bypass: '<-loopback>' }, 'preview.example.com');
  assert.equal(option.bypass, '<-loopback>,preview.example.com');
  assert.equal(proxyOptionWithDirectHost({ bypass: '<-loopback>' }, 'fd00::5').bypass, '<-loopback>,[fd00::5]');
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
