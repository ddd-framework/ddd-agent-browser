import {
  type ApiMutationHook,
  type ApiQueryHook,
  type InjectableBaseApi,
  type InjectedEndpointDefinition,
  type InjectedRequest,
  injectEndpointsOnce,
  type StaticQueryFailure,
  staticMutationHook,
  staticQueryHook,
  toQueryString,
  trimApiPrefix,
} from '@mgamadeus/ddd-admin-ui/logic/pure';
import type {
  BrowserDownloadFilesArg,
  BrowserDownloadFilesResponse,
  BrowserDownloadIdArg,
  BrowserDownloadResponse,
  BrowserDownloadsArg,
  BrowserDownloadsResponse,
  BrowserRendererResponse,
  BrowserSessionCloseArg,
  BrowserSessionEventsArg,
  BrowserSessionEventsResponse,
  BrowserSessionIdArg,
  BrowserSessionResponse,
  BrowserSessionsArg,
  BrowserSessionsResponse,
} from './types.ts';

/** The cache tag type of the browser operations (ids `LIST`, `DETAIL`, `RENDERER`, `DOWNLOADS`, `DOWNLOAD`). */
export const BROWSER_SESSIONS_TAG = 'AdminUiBrowserSessions';

/** The hooks `createBrowserApi` returns; the browser screens take them as their `api`. */
export interface BrowserApi {
  /** `GET /sessions?status&conversationId&accountId&limit&offset`: the sessions, newest first. */
  useBrowserSessionsQuery: ApiQueryHook<BrowserSessionsArg, BrowserSessionsResponse>;
  /** `GET /sessions/{browserSessionId}`: one session (404: unknown or not readable). */
  useBrowserSessionQuery: ApiQueryHook<BrowserSessionIdArg, BrowserSessionResponse>;
  /** `GET /sessions/{browserSessionId}/events?limit=`: the session's log, oldest first. */
  useBrowserSessionEventsQuery: ApiQueryHook<BrowserSessionEventsArg, BrowserSessionEventsResponse>;
  /** `GET /renderer`: every configured renderer deployment checked against the package. */
  useBrowserRendererQuery: ApiQueryHook<void, BrowserRendererResponse>;
  /** `POST /sessions/{browserSessionId}/close` (409: no longer open). */
  useCloseBrowserSessionMutation: ApiMutationHook<BrowserSessionCloseArg, BrowserSessionResponse>;
  /** `GET /downloads?state&conversationId&accountId&limit&offset`: the download jobs, newest first. */
  useBrowserDownloadsQuery: ApiQueryHook<BrowserDownloadsArg, BrowserDownloadsResponse>;
  /** `GET /downloads/{browserDownloadId}`: one job with its pages (404: unknown or not readable). */
  useBrowserDownloadQuery: ApiQueryHook<BrowserDownloadIdArg, BrowserDownloadResponse>;
  /** `GET /downloads/{browserDownloadId}/files?browserDownloadPageId&state&limit&offset`: the job's files, in order. */
  useBrowserDownloadFilesQuery: ApiQueryHook<BrowserDownloadFilesArg, BrowserDownloadFilesResponse>;
  /** `POST /downloads/{browserDownloadId}/stop` (409: not running); what is stored stays. */
  useStopBrowserDownloadMutation: ApiMutationHook<BrowserDownloadIdArg, BrowserDownloadResponse>;
  /** `POST /downloads/{browserDownloadId}/resume` (409: neither stopped nor stalled). */
  useResumeBrowserDownloadMutation: ApiMutationHook<BrowserDownloadIdArg, BrowserDownloadResponse>;
}

export interface CreateBrowserApiOptions {
  /** The host's RTK Query api (`createApi` with the React hooks module). */
  baseApi: InjectableBaseApi;
  /** Where the host mounts `BrowserSessionsControllerTrait`, without a trailing slash (`/api/admin/maintenance/browser`). */
  apiPrefix: string;
}

const sessionPath = (browserSessionId: number): string => `/sessions/${encodeURIComponent(String(browserSessionId))}`;
const downloadPath = (browserDownloadId: number): string => `/downloads/${encodeURIComponent(String(browserDownloadId))}`;

/** The request of every operation, on `apiPrefix`. Pure: no RTK runtime. */
export const buildBrowserRequests = (apiPrefix: string) => {
  const prefix = trimApiPrefix(apiPrefix);
  return {
    sessions: ({ status, conversationId, accountId, limit, offset }: BrowserSessionsArg = {}): InjectedRequest => ({
      url: `${prefix}/sessions${toQueryString({ status, conversationId, accountId, limit, offset })}`,
    }),
    session: ({ browserSessionId }: BrowserSessionIdArg): InjectedRequest => ({ url: `${prefix}${sessionPath(browserSessionId)}` }),
    events: ({ browserSessionId, limit }: BrowserSessionEventsArg): InjectedRequest => ({
      url: `${prefix}${sessionPath(browserSessionId)}/events${toQueryString({ limit })}`,
    }),
    renderer: (): InjectedRequest => ({ url: `${prefix}/renderer` }),
    close: ({ browserSessionId, reason }: BrowserSessionCloseArg): InjectedRequest => ({
      url: `${prefix}${sessionPath(browserSessionId)}/close`,
      method: 'POST',
      body: reason && reason.trim() !== '' ? { reason: reason.trim() } : {},
    }),
    downloads: ({ state, conversationId, accountId, limit, offset }: BrowserDownloadsArg = {}): InjectedRequest => ({
      url: `${prefix}/downloads${toQueryString({ state, conversationId, accountId, limit, offset })}`,
    }),
    download: ({ browserDownloadId }: BrowserDownloadIdArg): InjectedRequest => ({ url: `${prefix}${downloadPath(browserDownloadId)}` }),
    downloadFiles: ({ browserDownloadId, browserDownloadPageId, state, limit, offset }: BrowserDownloadFilesArg): InjectedRequest => ({
      url: `${prefix}${downloadPath(browserDownloadId)}/files${toQueryString({ browserDownloadPageId, state, limit, offset })}`,
    }),
    stopDownload: ({ browserDownloadId }: BrowserDownloadIdArg): InjectedRequest => ({ url: `${prefix}${downloadPath(browserDownloadId)}/stop`, method: 'POST', body: {} }),
    resumeDownload: ({ browserDownloadId }: BrowserDownloadIdArg): InjectedRequest => ({ url: `${prefix}${downloadPath(browserDownloadId)}/resume`, method: 'POST', body: {} }),
  };
};

const LIST = { type: BROWSER_SESSIONS_TAG, id: 'LIST' } as const;
const DETAIL = { type: BROWSER_SESSIONS_TAG, id: 'DETAIL' } as const;
const RENDERER = { type: BROWSER_SESSIONS_TAG, id: 'RENDERER' } as const;
const DOWNLOADS = { type: BROWSER_SESSIONS_TAG, id: 'DOWNLOADS' } as const;
const DOWNLOAD = { type: BROWSER_SESSIONS_TAG, id: 'DOWNLOAD' } as const;

/** The operations as injected. Closing a session invalidates the list and the details; stopping or resuming a job the jobs. */
export const browserEndpointDefinitions = (apiPrefix: string) => {
  const requests = buildBrowserRequests(apiPrefix);
  return {
    adminUiBrowserSessions: { kind: 'query', request: requests.sessions, providesTags: [LIST] },
    adminUiBrowserSession: { kind: 'query', request: requests.session, providesTags: [DETAIL] },
    adminUiBrowserSessionEvents: { kind: 'query', request: requests.events, providesTags: [DETAIL] },
    adminUiBrowserRenderer: { kind: 'query', request: requests.renderer, providesTags: [RENDERER] },
    adminUiCloseBrowserSession: { kind: 'mutation', request: requests.close, invalidatesTags: [LIST, DETAIL] },
    adminUiBrowserDownloads: { kind: 'query', request: requests.downloads, providesTags: [DOWNLOADS] },
    adminUiBrowserDownload: { kind: 'query', request: requests.download, providesTags: [DOWNLOAD] },
    adminUiBrowserDownloadFiles: { kind: 'query', request: requests.downloadFiles, providesTags: [DOWNLOAD] },
    adminUiStopBrowserDownload: { kind: 'mutation', request: requests.stopDownload, invalidatesTags: [DOWNLOADS, DOWNLOAD] },
    adminUiResumeBrowserDownload: { kind: 'mutation', request: requests.resumeDownload, invalidatesTags: [DOWNLOADS, DOWNLOAD] },
  } as const satisfies Record<string, InjectedEndpointDefinition<never>>;
};

/**
 * Injects the browser operations into the host's RTK Query api and returns their hooks. Call it once at module scope:
 * `export const browserApi = createBrowserApi({ baseApi: adminApi, apiPrefix: '/api/admin/maintenance/browser' });`
 */
export const createBrowserApi = ({ baseApi, apiPrefix }: CreateBrowserApiOptions): BrowserApi =>
  injectEndpointsOnce(baseApi, `browser:${trimApiPrefix(apiPrefix)}`, [BROWSER_SESSIONS_TAG], browserEndpointDefinitions(apiPrefix), hookOf => ({
    useBrowserSessionsQuery: hookOf('adminUiBrowserSessions') as BrowserApi['useBrowserSessionsQuery'],
    useBrowserSessionQuery: hookOf('adminUiBrowserSession') as BrowserApi['useBrowserSessionQuery'],
    useBrowserSessionEventsQuery: hookOf('adminUiBrowserSessionEvents') as BrowserApi['useBrowserSessionEventsQuery'],
    useBrowserRendererQuery: hookOf('adminUiBrowserRenderer') as BrowserApi['useBrowserRendererQuery'],
    useCloseBrowserSessionMutation: hookOf('adminUiCloseBrowserSession') as BrowserApi['useCloseBrowserSessionMutation'],
    useBrowserDownloadsQuery: hookOf('adminUiBrowserDownloads') as BrowserApi['useBrowserDownloadsQuery'],
    useBrowserDownloadQuery: hookOf('adminUiBrowserDownload') as BrowserApi['useBrowserDownloadQuery'],
    useBrowserDownloadFilesQuery: hookOf('adminUiBrowserDownloadFiles') as BrowserApi['useBrowserDownloadFilesQuery'],
    useStopBrowserDownloadMutation: hookOf('adminUiStopBrowserDownload') as BrowserApi['useStopBrowserDownloadMutation'],
    useResumeBrowserDownloadMutation: hookOf('adminUiResumeBrowserDownload') as BrowserApi['useResumeBrowserDownloadMutation'],
  }));

const refuseInPreview = (): never => {
  throw { status: 403, data: { error: 'Not available in this preview' } };
};

/** Fixed answers of a `createStaticBrowserApi`; a query without one stays loading. */
export interface StaticBrowserData {
  sessions?: (arg: BrowserSessionsArg) => BrowserSessionsResponse | StaticQueryFailure | undefined;
  session?: (arg: BrowserSessionIdArg) => BrowserSessionResponse | StaticQueryFailure | undefined;
  events?: (arg: BrowserSessionEventsArg) => BrowserSessionEventsResponse | StaticQueryFailure | undefined;
  renderer?: BrowserRendererResponse | StaticQueryFailure;
  downloads?: (arg: BrowserDownloadsArg) => BrowserDownloadsResponse | StaticQueryFailure | undefined;
  download?: (arg: BrowserDownloadIdArg) => BrowserDownloadResponse | StaticQueryFailure | undefined;
  downloadFiles?: (arg: BrowserDownloadFilesArg) => BrowserDownloadFilesResponse | StaticQueryFailure | undefined;
}

/** A `BrowserApi` answering fixed payloads, without a store or a request; closing, stopping and resuming are refused. */
export const createStaticBrowserApi = (data: StaticBrowserData): BrowserApi => ({
  useBrowserSessionsQuery: staticQueryHook(arg => data.sessions?.(arg ?? {})),
  useBrowserSessionQuery: staticQueryHook(arg => data.session?.(arg)),
  useBrowserSessionEventsQuery: staticQueryHook(arg => data.events?.(arg)),
  useBrowserRendererQuery: staticQueryHook(() => data.renderer),
  useCloseBrowserSessionMutation: staticMutationHook(refuseInPreview),
  useBrowserDownloadsQuery: staticQueryHook(arg => data.downloads?.(arg ?? {})),
  useBrowserDownloadQuery: staticQueryHook(arg => data.download?.(arg)),
  useBrowserDownloadFilesQuery: staticQueryHook(arg => data.downloadFiles?.(arg)),
  useStopBrowserDownloadMutation: staticMutationHook(refuseInPreview),
  useResumeBrowserDownloadMutation: staticMutationHook(refuseInPreview),
});
