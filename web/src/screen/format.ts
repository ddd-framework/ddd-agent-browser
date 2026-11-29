// Labels, states and small helpers of the browser screens. Pure: no React.
import {
  Ban,
  CircleAlert,
  CircleCheck,
  CircleDashed,
  CircleDot,
  CirclePause,
  CircleX,
  Copy,
  Download,
  FileDown,
  Globe,
  Hourglass,
  Keyboard,
  LoaderCircle,
  Lock,
  MousePointerClick,
  PanelsTopLeft,
  Power,
  Repeat,
  ShieldAlert,
  ShieldCheck,
  ShieldX,
  TextCursorInput,
  Unplug,
} from 'lucide-react';

import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import { defineStatusMap } from '@mgamadeus/ddd-admin-ui/logic';
import type {
  BrowserDownload,
  BrowserDownloadFileState,
  BrowserDownloadPageState,
  BrowserDownloadState,
  BrowserRendererDeploymentCheck,
  BrowserSession,
  BrowserSessionStatus,
} from '../types.ts';

/** `BrowserSession.status`. */
export const BROWSER_SESSION_STATUS = defineStatusMap<BrowserSessionStatus>({
  OPEN: {
    label: m('Open', { context: 'browser-session-status' }),
    tone: 'success',
    icon: CircleDot,
    description: m('The renderer holds the browser context; the agent can act on the page', { context: 'browser-session-status' }),
  },
  CLOSED: {
    label: m('Closed', { context: 'browser-session-status' }),
    tone: 'neutral',
    icon: CircleCheck,
    description: m('Ended by the agent, an operator or the purge', { context: 'browser-session-status' }),
  },
  GONE: {
    label: m('Gone', { context: 'browser-session-status' }),
    tone: 'warning',
    icon: Unplug,
    description: m('The renderer no longer knew the context (restart or idle time)', { context: 'browser-session-status' }),
  },
}, { context: 'browser-session-status' });

/** The status filters of the list, in order (`ALL` = no filter). */
export const BROWSER_SESSION_STATUS_FILTERS = ['ALL', 'OPEN', 'CLOSED', 'GONE'] as const;
export type BrowserSessionStatusFilter = (typeof BROWSER_SESSION_STATUS_FILTERS)[number];

/** The icon of a log entry by its type. */
export const browserEventIconOf = (eventType: string | null | undefined) => {
  switch (eventType) {
    case 'NAVIGATED':
      return Globe;
    case 'CLICKED':
      return MousePointerClick;
    case 'TYPED':
    case 'SELECTED':
      return TextCursorInput;
    case 'KEY_PRESSED':
      return Keyboard;
    case 'TAB_CHANGED':
      return PanelsTopLeft;
    case 'CONSENT_REQUIRED':
      return ShieldAlert;
    case 'SUBMISSION_RELEASED':
      return ShieldCheck;
    case 'REFUSED':
      return Ban;
    case 'ASSET_STORED':
      return Download;
    case 'PAGE_SAVED':
      return FileDown;
    case 'CLOSED':
      return Power;
    case 'GONE':
      return CircleX;
    default:
      return CircleDot;
  }
};

/** Log entries an operator should see first (a consent asked, a refusal, the renderer losing the context). */
export const isNotableBrowserEvent = (eventType: string | null | undefined): boolean =>
  eventType === 'CONSENT_REQUIRED' || eventType === 'REFUSED' || eventType === 'GONE';

/** The page of a session in one line: its title, else its URL's host and path, else `#id`. */
export const browserSessionTitleOf = (session: Pick<BrowserSession, 'id' | 'currentTitle' | 'currentUrl'>): string => {
  const title = session.currentTitle?.trim();
  if (title) return title;
  const shortUrl = shortBrowserUrlOf(session.currentUrl);
  return shortUrl ?? `#${session.id}`;
};

/** `www.example.com/team` of `https://www.example.com/team?x=1`; the text itself when it is no URL; null when empty. */
export const shortBrowserUrlOf = (url: string | null | undefined): string | null => {
  const trimmed = url?.trim();
  if (!trimmed) return null;
  try {
    const parsed = new URL(trimmed);
    const path = parsed.pathname === '/' ? '' : parsed.pathname;
    return `${parsed.host}${path}`;
  } catch {
    return trimmed;
  }
};

/** A URL that may be offered as an outgoing link (http or https only); null for everything else. */
export const safeBrowserHrefOf = (url: string | null | undefined): string | null => {
  const trimmed = url?.trim();
  if (!trimmed) return null;
  try {
    const parsed = new URL(trimmed);
    return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : null;
  } catch {
    return null;
  }
};

/** The checks with a problem. */
export const failingDeploymentChecksOf = (checks: readonly BrowserRendererDeploymentCheck[]): BrowserRendererDeploymentCheck[] =>
  checks.filter(check => (check.problems ?? []).length > 0);

/** `BrowserDownload.state`. */
export const BROWSER_DOWNLOAD_STATE = defineStatusMap<BrowserDownloadState>({
  RUNNING: {
    label: m('Running', { context: 'browser-download-state' }),
    tone: 'info',
    icon: LoaderCircle,
    description: m('The worker takes the pages and files slice by slice', { context: 'browser-download-state' }),
  },
  DONE: {
    label: m('Done', { context: 'browser-download-state' }),
    tone: 'success',
    icon: CircleCheck,
    description: m('Every page and file was handled; the agent got the report', { context: 'browser-download-state' }),
  },
  STOPPED: {
    label: m('Stopped', { context: 'browser-download-state' }),
    tone: 'neutral',
    icon: CirclePause,
    description: m('Stopped by the agent or an operator; what is stored stays and the job can be resumed', { context: 'browser-download-state' }),
  },
  STALLED: {
    label: m('Stalled', { context: 'browser-download-state' }),
    tone: 'warning',
    icon: Hourglass,
    description: m('No progress for a long time (worker gone); the job can be resumed', { context: 'browser-download-state' }),
  },
  FAILED: {
    label: m('Failed', { context: 'browser-download-state' }),
    tone: 'danger',
    icon: CircleX,
    description: m('A step failed again after every retry; the reason says why', { context: 'browser-download-state' }),
  },
}, { context: 'browser-download-state' });

/** `BrowserDownloadPage.state`. */
export const BROWSER_DOWNLOAD_PAGE_STATE = defineStatusMap<BrowserDownloadPageState>({
  PENDING: {
    label: m('Waiting', { context: 'browser-download-page-state' }),
    tone: 'neutral',
    icon: CircleDashed,
    description: m('Not opened yet', { context: 'browser-download-page-state' }),
  },
  CAPTURED: {
    label: m('Captured', { context: 'browser-download-page-state' }),
    tone: 'info',
    icon: LoaderCircle,
    description: m('Opened; its files are being stored', { context: 'browser-download-page-state' }),
  },
  DONE: {
    label: m('Saved', { context: 'browser-download-page-state' }),
    tone: 'success',
    icon: CircleCheck,
    description: m('The page and its files are in the drive', { context: 'browser-download-page-state' }),
  },
  FAILED: {
    label: m('Failed', { context: 'browser-download-page-state' }),
    tone: 'danger',
    icon: CircleX,
    description: m('The page could not be opened or saved', { context: 'browser-download-page-state' }),
  },
  REPEATED: {
    label: m('Repeated', { context: 'browser-download-page-state' }),
    tone: 'neutral',
    icon: Repeat,
    description: m('The same text as a page saved before; not saved again', { context: 'browser-download-page-state' }),
  },
}, { context: 'browser-download-page-state' });

/** `BrowserDownloadFile.state`. */
export const BROWSER_DOWNLOAD_FILE_STATE = defineStatusMap<BrowserDownloadFileState>({
  PENDING: {
    label: m('Waiting', { context: 'browser-download-file-state' }),
    tone: 'neutral',
    icon: CircleDashed,
    description: m('Not transferred yet', { context: 'browser-download-file-state' }),
  },
  TRANSFERRING: {
    label: m('Transferring', { context: 'browser-download-file-state' }),
    tone: 'info',
    icon: LoaderCircle,
    description: m('The bytes are being written into the drive', { context: 'browser-download-file-state' }),
  },
  stored: {
    label: m('Stored', { context: 'browser-download-file-state' }),
    tone: 'success',
    icon: CircleCheck,
    description: m('In the drive and checked by the virus scan', { context: 'browser-download-file-state' }),
  },
  scanPending: {
    label: m('Scan pending', { context: 'browser-download-file-state' }),
    tone: 'warning',
    icon: Hourglass,
    description: m('In the drive; the virus scan has not answered yet, the file opens only after it', { context: 'browser-download-file-state' }),
  },
  duplicate: {
    label: m('Duplicate', { context: 'browser-download-file-state' }),
    tone: 'neutral',
    icon: Copy,
    description: m('The same bytes were already stored; the path points to that file', { context: 'browser-download-file-state' }),
  },
  locked: {
    label: m('Locked', { context: 'browser-download-file-state' }),
    tone: 'warning',
    icon: Lock,
    description: m('In the drive, but too large for the virus scan; it opens only after a scan with a higher limit', { context: 'browser-download-file-state' }),
  },
  quarantined: {
    label: m('Quarantined', { context: 'browser-download-file-state' }),
    tone: 'danger',
    icon: ShieldX,
    description: m('The virus scan found something; the file stays locked', { context: 'browser-download-file-state' }),
  },
  failed: {
    label: m('Failed', { context: 'browser-download-file-state' }),
    tone: 'danger',
    icon: CircleAlert,
    description: m('The file could not be fetched or stored', { context: 'browser-download-file-state' }),
  },
}, { context: 'browser-download-file-state' });

/** The state filters of the job list, in order (`ALL` = no filter). */
export const BROWSER_DOWNLOAD_STATE_FILTERS = ['ALL', 'RUNNING', 'DONE', 'STOPPED', 'STALLED', 'FAILED'] as const;
export type BrowserDownloadStateFilter = (typeof BROWSER_DOWNLOAD_STATE_FILTERS)[number];

/** The file states an operator filters by (`ALL` = no filter). */
export const BROWSER_DOWNLOAD_FILE_STATE_FILTERS = ['ALL', 'stored', 'scanPending', 'duplicate', 'locked', 'quarantined', 'failed'] as const;
export type BrowserDownloadFileStateFilter = (typeof BROWSER_DOWNLOAD_FILE_STATE_FILTERS)[number];

/** A job in one line: its start URL's host and path, else its drive folder, else `#id`. */
export const browserDownloadTitleOf = (download: Pick<BrowserDownload, 'id' | 'startUrl' | 'folderPath'>): string =>
  shortBrowserUrlOf(download.startUrl) ?? download.folderPath?.trim() ?? `#${download.id}`;

/** A running job can be stopped. */
export const isBrowserDownloadStoppable = (download: Pick<BrowserDownload, 'state'>): boolean => download.state === 'RUNNING';

/** A stopped or stalled job can be resumed where it stood. */
export const isBrowserDownloadResumable = (download: Pick<BrowserDownload, 'state'>): boolean =>
  download.state === 'STOPPED' || download.state === 'STALLED';

/** `done / count` of a job's pages or files, `null` when the job has none. */
export const browserDownloadProgressOf = (done: number | null | undefined, count: number | null | undefined): string | null =>
  count && count > 0 ? `${done ?? 0} / ${count}` : null;

/** `value` rounded half away from zero to `decimals` places, without trailing zeros (`1`, `1.5`, `1.07`). */
const roundedNumberOf = (value: number, decimals: number): string => {
  const factor = 10 ** decimals;
  return String(Math.round(value * factor) / factor);
};

/**
 * A size as the agent's texts and the drive's file lines write it (the server's `AgentDriveFile::formatSize`): binary
 * steps, KB and MB with at most one decimal, GB with at most two, no trailing zeros (`512 B`, `1.5 MB`, `256 MB`,
 * `1 GB`); `null` without a size.
 */
export const browserBytesLabelOf = (bytes: number | null | undefined): string | null => {
  if (bytes === null || bytes === undefined || bytes < 0) return null;
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${roundedNumberOf(bytes / 1024, 1)} KB`;
  if (bytes < 1024 * 1024 * 1024) return `${roundedNumberOf(bytes / (1024 * 1024), 1)} MB`;
  return `${roundedNumberOf(bytes / (1024 * 1024 * 1024), 2)} GB`;
};

/** Files an operator should look at first (the scan found something, the transfer failed). */
export const isNotableBrowserDownloadFile = (state: string | null | undefined): boolean => state === 'quarantined' || state === 'failed';
