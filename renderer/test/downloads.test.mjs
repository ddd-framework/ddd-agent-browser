// Unit tests of the click download size watch: it fails closed. The file being written is found by the path
// Playwright keeps or, without that private field, in the downloads directory; over the cap the download is cancelled
// while it arrives; without either mechanism it is refused before a byte is kept. `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { CaptureStore } from '../lib/session/capture-store.mjs';
import { prepareDownloadsDirectory, takeDownload } from '../lib/session/downloads.mjs';

const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

/**
 * A download as Playwright hands it: `path()` resolves once the file is complete and rejects when it is cancelled.
 *
 * @param {{temporaryPath?: string|null}} options temporaryPath: the private field (null: the library hides it)
 */
const fakeDownload = ({ temporaryPath = null } = {}) => {
  let finish;
  let fail;
  const finished = new Promise((resolve, reject) => { finish = resolve; fail = reject; });
  finished.catch(() => {});
  const download = {
    cancelled: false,
    url: () => 'https://files.example/archiv.bin',
    suggestedFilename: () => 'archiv.bin',
    cancel: async () => {
      download.cancelled = true;
      fail(new Error('canceled'));
    },
    delete: async () => {},
    path: () => finished,
    failure: async () => (download.cancelled ? 'canceled' : null),
    finish: filePath => finish(filePath),
  };
  if (temporaryPath) download._artifact = { _initializer: { absolutePath: temporaryPath } };
  return download;
};

const baseInput = store => ({
  accept: true, maxDownloadBytes: 4096, sessionMaxBytes: 1_000_000, sessionUsedBytes: () => 0,
  classifyUrl: async () => 'PUBLIC', store, waitMs: 5000, pollMs: 20,
});

const temporaryDirectory = () => fs.mkdtempSync(path.join(os.tmpdir(), 'downloads-test-'));

test('size watch without the private field: the file in the downloads directory is watched and cancelled over the cap', async () => {
  const directory = temporaryDirectory();
  fs.writeFileSync(path.join(directory, 'older-file'), Buffer.alloc(10_000));
  fs.utimesSync(path.join(directory, 'older-file'), new Date(Date.now() - 60_000), new Date(Date.now() - 60_000));
  try {
    const download = fakeDownload();
    const started = Date.now();
    const taking = takeDownload({ download, ...baseInput(new CaptureStore()), downloadsDirectory: directory });
    // Chrome writes the file in steps; it never finishes on its own (the cap must stop it)
    const partial = path.join(directory, '0f1e2d3c-guid.crdownload');
    for (let step = 0; step < 10 && !download.cancelled; step++) {
      fs.appendFileSync(partial, Buffer.alloc(1000));
      await sleep(30);
    }
    const result = await taking;
    assert.equal(result.state, 'refused');
    assert.equal(result.reason, 'TOO_LARGE');
    assert.equal(download.cancelled, true, 'cancelled while it arrived');
    assert.ok(Date.now() - started < 3000, 'long before the wait ended');
    assert.ok(fs.statSync(partial).size <= 6000, 'stopped close to the cap');
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('size watch without the private field: a file within the cap is stored', async () => {
  const directory = temporaryDirectory();
  try {
    const download = fakeDownload();
    const store = new CaptureStore();
    const taking = takeDownload({ download, ...baseInput(store), downloadsDirectory: directory });
    const filePath = path.join(directory, '1a2b-guid');
    fs.writeFileSync(filePath, Buffer.alloc(3000, 1));
    await sleep(60);
    download.finish(filePath);
    const result = await taking;
    assert.equal(result.state, 'stored', JSON.stringify(result));
    assert.equal(result.size, 3000);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('size watch with the private field: the named file is watched', async () => {
  const directory = temporaryDirectory();
  try {
    const temporaryPath = path.join(directory, 'named-guid');
    const download = fakeDownload({ temporaryPath });
    const taking = takeDownload({ download, ...baseInput(new CaptureStore()), downloadsDirectory: null });
    fs.writeFileSync(temporaryPath, Buffer.alloc(9000));
    const result = await taking;
    assert.equal(result.reason, 'TOO_LARGE');
    assert.equal(download.cancelled, true);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('fail closed: neither the private field nor a downloads directory refuses the download before anything is kept', async () => {
  const download = fakeDownload();
  let classified = false;
  const result = await takeDownload({ download, ...baseInput(new CaptureStore()), classifyUrl: async () => { classified = true; return 'PUBLIC'; }, downloadsDirectory: null });
  assert.equal(result.state, 'refused');
  assert.equal(result.reason, 'SIZE_UNWATCHABLE');
  assert.match(result.message, /cannot watch the size/);
  assert.equal(download.cancelled, true);
  assert.equal(classified, false);
});

test('downloads directory: a configured one is made private, an unusable one is null with its reason', () => {
  const parent = temporaryDirectory();
  try {
    const configured = prepareDownloadsDirectory({ RENDER_DOWNLOADS_DIR: path.join(parent, 'downloads') });
    assert.equal(configured.directory, path.join(parent, 'downloads'));
    assert.equal(fs.statSync(configured.directory).mode & 0o777, 0o700);
    fs.writeFileSync(path.join(parent, 'a-file'), 'x');
    const unusable = prepareDownloadsDirectory({ RENDER_DOWNLOADS_DIR: path.join(parent, 'a-file') });
    assert.equal(unusable.directory, null);
    assert.match(unusable.reason, /downloads directory|not a directory/);
    const fresh = prepareDownloadsDirectory({});
    assert.match(path.basename(fresh.directory), /^renderer-downloads-/);
    fs.rmSync(fresh.directory, { recursive: true, force: true });
  } finally {
    fs.rmSync(parent, { recursive: true, force: true });
  }
});
