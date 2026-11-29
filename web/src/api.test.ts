import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildBrowserRequests, createStaticBrowserApi } from './api.ts';
import {
  browserBytesLabelOf,
  browserDownloadProgressOf,
  browserDownloadTitleOf,
  browserSessionTitleOf,
  failingDeploymentChecksOf,
  isBrowserDownloadResumable,
  isBrowserDownloadStoppable,
  BROWSER_DOWNLOAD_FILE_STATE_FILTERS,
  isNotableBrowserDownloadFile,
  isNotableBrowserEvent,
  safeBrowserHrefOf,
  shortBrowserUrlOf,
} from './screen/format.ts';

describe('browser requests', () => {
  const requests = buildBrowserRequests('/api/admin/maintenance/browser/');

  it('reads the sessions with only the given filters', () => {
    assert.deepEqual(requests.sessions(), { url: '/api/admin/maintenance/browser/sessions' });
    assert.deepEqual(requests.sessions({ status: 'OPEN', conversationId: 12, limit: 50, offset: 100 }), {
      url: '/api/admin/maintenance/browser/sessions?status=OPEN&conversationId=12&limit=50&offset=100',
    });
  });

  it('reads one session, its log and the renderer', () => {
    assert.deepEqual(requests.session({ browserSessionId: 7 }), { url: '/api/admin/maintenance/browser/sessions/7' });
    assert.deepEqual(requests.events({ browserSessionId: 7, limit: 500 }), { url: '/api/admin/maintenance/browser/sessions/7/events?limit=500' });
    assert.deepEqual(requests.renderer(), { url: '/api/admin/maintenance/browser/renderer' });
  });

  it('posts a close with the trimmed reason only when given', () => {
    assert.deepEqual(requests.close({ browserSessionId: 7 }), { url: '/api/admin/maintenance/browser/sessions/7/close', method: 'POST', body: {} });
    assert.deepEqual(requests.close({ browserSessionId: 7, reason: '  stuck  ' }), {
      url: '/api/admin/maintenance/browser/sessions/7/close',
      method: 'POST',
      body: { reason: 'stuck' },
    });
  });

  it('refuses closing in the static api', async () => {
    const api = createStaticBrowserApi({});
    const [close] = api.useCloseBrowserSessionMutation();
    await assert.rejects(close({ browserSessionId: 1 }).unwrap(), (error: { status?: number }) => error.status === 403);
  });
});

describe('browser format', () => {
  it('names a session by its title, else its URL, else its id', () => {
    assert.equal(browserSessionTitleOf({ id: 3, currentTitle: ' Team ', currentUrl: 'https://www.example.com/team' }), 'Team');
    assert.equal(browserSessionTitleOf({ id: 3, currentTitle: null, currentUrl: 'https://www.example.com/team?x=1' }), 'www.example.com/team');
    assert.equal(browserSessionTitleOf({ id: 3 }), '#3');
    assert.equal(shortBrowserUrlOf('https://www.example.com/'), 'www.example.com');
    assert.equal(shortBrowserUrlOf('not a url'), 'not a url');
  });

  it('links only http and https pages', () => {
    assert.equal(safeBrowserHrefOf('https://www.example.com/a'), 'https://www.example.com/a');
    assert.equal(safeBrowserHrefOf('javascript:alert(1)'), null);
    assert.equal(safeBrowserHrefOf('data:text/html,x'), null);
    assert.equal(safeBrowserHrefOf(null), null);
  });

  it('marks consents, refusals and lost contexts and finds failing deployments', () => {
    assert.equal(isNotableBrowserEvent('REFUSED'), true);
    assert.equal(isNotableBrowserEvent('NAVIGATED'), false);
    assert.deepEqual(
      failingDeploymentChecksOf([{ deployment: 'stateless', problems: [] }, { deployment: 'sessions', problems: ['role stateless answers no session routes'] }]).map(check => check.deployment),
      ['sessions']
    );
  });
});

describe('browser download requests', () => {
  const requests = buildBrowserRequests('/api/admin/maintenance/browser');

  it('reads the jobs with only the given filters', () => {
    assert.deepEqual(requests.downloads(), { url: '/api/admin/maintenance/browser/downloads' });
    assert.deepEqual(requests.downloads({ state: 'STALLED', accountId: 4, limit: 50, offset: 50 }), {
      url: '/api/admin/maintenance/browser/downloads?state=STALLED&accountId=4&limit=50&offset=50',
    });
  });

  it('reads one job and its files by page and state', () => {
    assert.deepEqual(requests.download({ browserDownloadId: 9 }), { url: '/api/admin/maintenance/browser/downloads/9' });
    assert.deepEqual(requests.downloadFiles({ browserDownloadId: 9 }), { url: '/api/admin/maintenance/browser/downloads/9/files' });
    assert.deepEqual(requests.downloadFiles({ browserDownloadId: 9, browserDownloadPageId: 3, state: 'scanPending', limit: 200 }), {
      url: '/api/admin/maintenance/browser/downloads/9/files?browserDownloadPageId=3&state=scanPending&limit=200',
    });
  });

  it('posts stop and resume without a body', () => {
    assert.deepEqual(requests.stopDownload({ browserDownloadId: 9 }), { url: '/api/admin/maintenance/browser/downloads/9/stop', method: 'POST', body: {} });
    assert.deepEqual(requests.resumeDownload({ browserDownloadId: 9 }), { url: '/api/admin/maintenance/browser/downloads/9/resume', method: 'POST', body: {} });
  });

  it('refuses stop and resume in the static api', async () => {
    const api = createStaticBrowserApi({});
    const [stop] = api.useStopBrowserDownloadMutation();
    const [resume] = api.useResumeBrowserDownloadMutation();
    await assert.rejects(stop({ browserDownloadId: 1 }).unwrap(), (error: { status?: number }) => error.status === 403);
    await assert.rejects(resume({ browserDownloadId: 1 }).unwrap(), (error: { status?: number }) => error.status === 403);
  });
});

describe('browser download format', () => {
  it('names a job by its start URL, else its folder, else its id', () => {
    assert.equal(browserDownloadTitleOf({ id: 5, startUrl: 'https://www.example.com/sponsors?x=1', folderPath: 'Downloads/sponsors' }), 'www.example.com/sponsors');
    assert.equal(browserDownloadTitleOf({ id: 5, startUrl: null, folderPath: 'Downloads/files' }), 'Downloads/files');
    assert.equal(browserDownloadTitleOf({ id: 5 }), '#5');
  });

  it('stops only running jobs and resumes stopped or stalled ones', () => {
    assert.equal(isBrowserDownloadStoppable({ state: 'RUNNING' }), true);
    assert.equal(isBrowserDownloadStoppable({ state: 'STOPPED' }), false);
    assert.equal(isBrowserDownloadResumable({ state: 'STOPPED' }), true);
    assert.equal(isBrowserDownloadResumable({ state: 'STALLED' }), true);
    assert.equal(isBrowserDownloadResumable({ state: 'FAILED' }), false);
    assert.equal(isBrowserDownloadResumable({ state: 'DONE' }), false);
  });

  it('shows progress, sizes and the files to look at', () => {
    assert.equal(browserDownloadProgressOf(3, 10), '3 / 10');
    assert.equal(browserDownloadProgressOf(null, 0), null);
    assert.equal(browserBytesLabelOf(512), '512 B');
    assert.equal(browserBytesLabelOf(1572864), '1.5 MB');
    // the same form as the agent's texts (AgentDriveFile::formatSize): no needless decimal
    assert.equal(browserBytesLabelOf(1073741824), '1 GB');
    assert.equal(browserBytesLabelOf(268435456), '256 MB');
    assert.equal(browserBytesLabelOf(1536), '1.5 KB');
    assert.equal(browserBytesLabelOf(1148903751), '1.07 GB');
    assert.equal(browserBytesLabelOf(5 * 1024 ** 4), '5120 GB');
    assert.equal(browserBytesLabelOf(null), null);
    assert.equal(isNotableBrowserDownloadFile('quarantined'), true);
    assert.equal(isNotableBrowserDownloadFile('scanPending'), false);
    // stored, only too large for the virus scan: a state of its own, filterable, not a failure
    assert.equal(isNotableBrowserDownloadFile('locked'), false);
    assert.ok(BROWSER_DOWNLOAD_FILE_STATE_FILTERS.includes('locked'));
  });
});
