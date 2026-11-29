// Payloads of the browser admin routes (`BrowserSessionsControllerTrait` of the Composer package
// mgamadeus/ddd-agent-browser). URLs, titles and log details are third-party text: shown as text only.

/** `BrowserSession.status`. */
export type BrowserSessionStatus = 'OPEN' | 'CLOSED' | 'GONE';

/** `BrowserSessionEvent.eventType`. */
export type BrowserSessionEventType =
  | 'NAVIGATED'
  | 'CLICKED'
  | 'TYPED'
  | 'SELECTED'
  | 'KEY_PRESSED'
  | 'TAB_CHANGED'
  | 'CONSENT_REQUIRED'
  | 'SUBMISSION_RELEASED'
  | 'REFUSED'
  | 'ASSET_STORED'
  | 'PAGE_SAVED'
  | 'CLOSED'
  | 'GONE';

export interface BrowserChangeHistory {
  createdTime?: string | null;
  modifiedTime?: string | null;
}

/** One browser session of an agent conversation. */
export interface BrowserSession {
  id: number;
  conversationId?: number | null;
  agentSpaceId?: number | null;
  accountId?: number | null;
  sessionKey?: string | null;
  status?: BrowserSessionStatus | null;
  currentUrl?: string | null;
  currentTitle?: string | null;
  navigationCount?: number | null;
  lastActionAt?: string | null;
  closedAt?: string | null;
  changeHistory?: BrowserChangeHistory | null;
}

/** One entry of a session's log. */
export interface BrowserSessionEvent {
  id?: number | null;
  browserSessionId?: number | null;
  eventType?: BrowserSessionEventType | string | null;
  toolName?: string | null;
  url?: string | null;
  detail?: string | null;
  changeHistory?: BrowserChangeHistory | null;
}

/** `GET /renderer`: the health answer of one deployment. */
export interface BrowserRendererHealth {
  status?: string | null;
  contractVersion?: string | null;
  chromeVersion?: string | null;
  role?: string | null;
  httpStatusCode?: number | null;
  failureReason?: string | null;
}

/** One configured deployment checked against the package. */
export interface BrowserRendererDeploymentCheck {
  /** `stateless`, `sessions` or `stateless+sessions`. */
  deployment?: string | null;
  baseUrl?: string | null;
  health?: BrowserRendererHealth | null;
  /** What does not fit; empty = healthy. */
  problems?: string[];
}

export interface BrowserElements<T> {
  elements?: T[];
}

export interface BrowserSessionsResponse {
  sessions: BrowserElements<BrowserSession>;
  hasMore: boolean;
  areSessionsEnabled: boolean;
  isConfigured: boolean;
}

export interface BrowserSessionResponse {
  session: BrowserSession;
}

export interface BrowserSessionEventsResponse {
  events: BrowserElements<BrowserSessionEvent>;
}

export interface BrowserRendererResponse {
  deploymentChecks: BrowserElements<BrowserRendererDeploymentCheck>;
  isHealthy: boolean;
  packageContractVersion: string;
  minimumContractVersion: string;
  areSessionsEnabled: boolean;
}

/** The filters and the page of the session list; a filter left out does not narrow. */
export interface BrowserSessionsArg {
  status?: BrowserSessionStatus;
  conversationId?: number;
  accountId?: number;
  limit?: number;
  offset?: number;
}

export interface BrowserSessionIdArg {
  browserSessionId: number;
}

export interface BrowserSessionEventsArg extends BrowserSessionIdArg {
  limit?: number;
}

export interface BrowserSessionCloseArg extends BrowserSessionIdArg {
  /** Written into the session's log. */
  reason?: string;
}

/** `BrowserDownload.kind`: one page, a site (crawl), or a list of files. */
export type BrowserDownloadKind = 'PAGE' | 'SITE' | 'FILES';

/** `BrowserDownload.state`. */
export type BrowserDownloadState = 'RUNNING' | 'DONE' | 'STOPPED' | 'STALLED' | 'FAILED';

/** `BrowserDownloadPage.state`. */
export type BrowserDownloadPageState = 'PENDING' | 'CAPTURED' | 'DONE' | 'FAILED' | 'REPEATED';

/**
 * `BrowserDownloadFile.state`: `stored` and `scanPending` are in the drive (`scanPending`: the virus scan has not
 * answered yet), `duplicate` = the same content was already stored, `locked` = stored, but too large for the virus
 * scan (nobody can open it until a scan with a higher limit releases it), `quarantined` = the scan found something.
 */
export type BrowserDownloadFileState = 'PENDING' | 'TRANSFERRING' | 'stored' | 'duplicate' | 'scanPending' | 'locked' | 'quarantined' | 'failed';

/** What a download job was asked for. */
export interface BrowserDownloadParameters {
  urls?: string[];
  parts?: string[];
  imageSelection?: string | null;
  device?: string | null;
  pathPrefix?: string | null;
  maxPages?: number | null;
  maxDepth?: number | null;
}

/** One download job of an agent: a page, a site or files into the drive. */
export interface BrowserDownload {
  id: number;
  kind?: BrowserDownloadKind | string | null;
  state?: BrowserDownloadState | string | null;
  conversationId?: number | null;
  agentSpaceId?: number | null;
  accountId?: number | null;
  toolName?: string | null;
  startUrl?: string | null;
  /** `url` (fetched by URL) or `session` (from the agent's open browser session). */
  via?: string | null;
  /** The drive folder the job writes into. */
  folderPath?: string | null;
  parameters?: BrowserDownloadParameters | null;
  pageCount?: number | null;
  pagesDone?: number | null;
  fileCount?: number | null;
  filesDone?: number | null;
  failedCount?: number | null;
  bytesStored?: number | null;
  /** Why the job stopped, stalled or failed. */
  reason?: string | null;
  lastProgressAt?: string | null;
  finishedAt?: string | null;
  reportedAt?: string | null;
  changeHistory?: BrowserChangeHistory | null;
}

/** One page of a download job. */
export interface BrowserDownloadPage {
  id: number;
  browserDownloadId?: number | null;
  url?: string | null;
  finalUrl?: string | null;
  depth?: number | null;
  state?: BrowserDownloadPageState | string | null;
  statusCode?: number | null;
  title?: string | null;
  folderPath?: string | null;
  reason?: string | null;
  changeHistory?: BrowserChangeHistory | null;
}

/** One file of a download job (an image, an asset, a document). */
export interface BrowserDownloadFile {
  id: number;
  browserDownloadId?: number | null;
  browserDownloadPageId?: number | null;
  sourceUrl?: string | null;
  /** What the file is on its page (image, asset, document …). */
  role?: string | null;
  name?: string | null;
  /** The type read from the bytes; `claimedType` is what the source said. */
  contentType?: string | null;
  claimedType?: string | null;
  sha256?: string | null;
  sizeBytes?: number | null;
  bytesTransferred?: number | null;
  /** The renderer holds the bytes (taken with the page), otherwise they are streamed by URL. */
  isHeld?: boolean;
  width?: number | null;
  height?: number | null;
  /** The alt text of an image (third-party text). */
  alt?: string | null;
  state?: BrowserDownloadFileState | string | null;
  /** Where the file lies in the drive. */
  drivePath?: string | null;
  reason?: string | null;
  changeHistory?: BrowserChangeHistory | null;
}

export interface BrowserDownloadsResponse {
  downloads: BrowserElements<BrowserDownload>;
  hasMore: boolean;
}

export interface BrowserDownloadResponse {
  download: BrowserDownload;
  pages: BrowserElements<BrowserDownloadPage>;
}

export interface BrowserDownloadFilesResponse {
  files: BrowserElements<BrowserDownloadFile>;
  hasMore: boolean;
}

/** The filters and the page of the job list; a filter left out does not narrow. */
export interface BrowserDownloadsArg {
  state?: BrowserDownloadState;
  conversationId?: number;
  accountId?: number;
  limit?: number;
  offset?: number;
}

export interface BrowserDownloadIdArg {
  browserDownloadId: number;
}

export interface BrowserDownloadFilesArg extends BrowserDownloadIdArg {
  browserDownloadPageId?: number;
  state?: BrowserDownloadFileState;
  limit?: number;
  offset?: number;
}
