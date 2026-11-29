// `@mgamadeus/ddd-agent-browser/screen`: the browser admin screens on the blocks of @mgamadeus/ddd-admin-ui — the
// session list with the renderer check, one session with its log, closing an open session, and the download jobs (list,
// one job with its pages and files, stop and resume).
export {
  BROWSER_SESSION_STATUS,
  BROWSER_SESSION_STATUS_FILTERS,
  browserEventIconOf,
  browserSessionTitleOf,
  failingDeploymentChecksOf,
  isNotableBrowserEvent,
  safeBrowserHrefOf,
  shortBrowserUrlOf,
} from './format.ts';
export type { BrowserSessionStatusFilter } from './format.ts';
export { BrowserConversationLink } from './BrowserConversationLink.tsx';
export type { BrowserConversationLinkProps } from './BrowserConversationLink.tsx';
export { BrowserRendererCard } from './BrowserRendererCard.tsx';
export type { BrowserRendererCardProps } from './BrowserRendererCard.tsx';
export { BrowserSessionsScreen } from './BrowserSessionsScreen.tsx';
export type { BrowserSessionsScreenProps } from './BrowserSessionsScreen.tsx';
export { BROWSER_SESSION_EVENTS_LIMIT, BrowserSessionDetailScreen } from './BrowserSessionDetailScreen.tsx';
export type { BrowserSessionDetailScreenProps } from './BrowserSessionDetailScreen.tsx';
export { BROWSER_CLOSE_REASON_MAX_LENGTH, useCloseBrowserSession } from './useCloseBrowserSession.tsx';
export type { CloseBrowserSession } from './useCloseBrowserSession.tsx';
export {
  BROWSER_DOWNLOAD_FILE_STATE,
  BROWSER_DOWNLOAD_FILE_STATE_FILTERS,
  BROWSER_DOWNLOAD_PAGE_STATE,
  BROWSER_DOWNLOAD_STATE,
  BROWSER_DOWNLOAD_STATE_FILTERS,
  browserBytesLabelOf,
  browserDownloadProgressOf,
  browserDownloadTitleOf,
  isBrowserDownloadResumable,
  isBrowserDownloadStoppable,
  isNotableBrowserDownloadFile,
} from './format.ts';
export type { BrowserDownloadFileStateFilter, BrowserDownloadStateFilter } from './format.ts';
export { BrowserDownloadsScreen, browserDownloadKindLabelOf } from './BrowserDownloadsScreen.tsx';
export type { BrowserDownloadsScreenProps } from './BrowserDownloadsScreen.tsx';
export { BROWSER_DOWNLOAD_FILES_PAGE_SIZE, BrowserDownloadDetailScreen } from './BrowserDownloadDetailScreen.tsx';
export type { BrowserDownloadDetailScreenProps } from './BrowserDownloadDetailScreen.tsx';
export { useBrowserDownloadActions } from './useBrowserDownloadActions.tsx';
export type { BrowserDownloadActions } from './useBrowserDownloadActions.tsx';
