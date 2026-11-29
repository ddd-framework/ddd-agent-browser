'use client';

import { normalizeDddError } from '@mgamadeus/ddd-web/contract';
import { ChevronLeft, ChevronRight, CirclePause, ExternalLink, Play, RefreshCw, X } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { DateCell } from '@mgamadeus/ddd-admin-ui/list';
import { EmptyValue } from '@mgamadeus/ddd-admin-ui/list';
import { EntityListBody } from '@mgamadeus/ddd-admin-ui/list';
import { EntityListCard } from '@mgamadeus/ddd-admin-ui/list';
import type { EntityListColumn } from '@mgamadeus/ddd-admin-ui/list';
import { EntityListToolbar } from '@mgamadeus/ddd-admin-ui/list';
import { StatusBadge } from '@mgamadeus/ddd-admin-ui/list';
import { DefinitionList } from '@mgamadeus/ddd-admin-ui/page';
import { PageHeader } from '@mgamadeus/ddd-admin-ui/page';
import { SectionHeader } from '@mgamadeus/ddd-admin-ui/page';
import { StatusCallout } from '@mgamadeus/ddd-admin-ui/page';
import { Badge } from '@mgamadeus/ddd-admin-ui/primitives';
import { Button } from '@mgamadeus/ddd-admin-ui/primitives';
import { Card, CardContent } from '@mgamadeus/ddd-admin-ui/primitives';
import { cn } from '@mgamadeus/ddd-admin-ui/primitives';
import { SegmentedControl } from '@mgamadeus/ddd-admin-ui/primitives';
import { Skeleton } from '@mgamadeus/ddd-admin-ui/primitives';
import type { PageLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import type { BrowserApi } from '../api.ts';
import { BrowserConversationLink } from './BrowserConversationLink.tsx';
import { browserDownloadKindLabelOf } from './BrowserDownloadsScreen.tsx';
import {
  BROWSER_DOWNLOAD_FILE_STATE,
  BROWSER_DOWNLOAD_PAGE_STATE,
  BROWSER_DOWNLOAD_STATE,
  type BrowserDownloadFileStateFilter,
  browserBytesLabelOf,
  browserDownloadProgressOf,
  browserDownloadTitleOf,
  isBrowserDownloadResumable,
  isBrowserDownloadStoppable,
  isNotableBrowserDownloadFile,
  safeBrowserHrefOf,
  shortBrowserUrlOf,
} from './format.ts';
import type { BrowserDownload, BrowserDownloadFile, BrowserDownloadFileState, BrowserDownloadPage, BrowserDownloadPageState, BrowserDownloadState } from '../types.ts';
import { useBrowserDownloadActions } from './useBrowserDownloadActions.tsx';

/** Files per page of the file list. */
export const BROWSER_DOWNLOAD_FILES_PAGE_SIZE = 50;

const errorText = (error: unknown, fallback: string) => normalizeDddError(error, fallback).message;

const FILE_STATE_OPTIONS = [
  { value: 'ALL', label: m('All', { context: 'browser-download-file-filter' }), context: 'browser-download-file-filter' },
  { value: 'stored', label: m('Stored', { context: 'browser-download-file-filter' }), context: 'browser-download-file-filter' },
  { value: 'scanPending', label: m('Scan pending', { context: 'browser-download-file-filter' }), context: 'browser-download-file-filter' },
  { value: 'duplicate', label: m('Duplicate', { context: 'browser-download-file-filter' }), context: 'browser-download-file-filter' },
  { value: 'locked', label: m('Locked', { context: 'browser-download-file-filter' }), context: 'browser-download-file-filter' },
  { value: 'quarantined', label: m('Quarantined', { context: 'browser-download-file-filter' }), context: 'browser-download-file-filter' },
  { value: 'failed', label: m('Failed', { context: 'browser-download-file-filter' }), context: 'browser-download-file-filter' },
] as const satisfies readonly { value: BrowserDownloadFileStateFilter; label: string; context: string }[];

/** A URL as monospace text, with an outgoing link icon for http(s) only. */
const UrlText = ({ url, label }: { url: string | null | undefined; label: string }) => {
  if (!url) return <EmptyValue />;
  const href = safeBrowserHrefOf(url);
  return (
    <span className="flex min-w-0 items-center gap-2">
      <span className="break-all font-mono text-xs">{url}</span>
      {href && (
        <a href={href} target="_blank" rel="noopener noreferrer nofollow" aria-label={label} className="shrink-0 text-muted-foreground hover:text-foreground" data-row-action-ignore>
          <ExternalLink className="size-3.5" />
        </a>
      )}
    </span>
  );
};

/** The callout of a job that ended without finishing (its reason), or of one whose files wait for the virus scan. */
const DownloadStateCallout = ({ download, scanPendingCount }: { download: BrowserDownload; scanPendingCount: number }) => {
  const { t } = useTranslate();
  if (download.state === 'FAILED') {
    return <StatusCallout tone="destructive" title={t('The download failed.')} description={download.reason ?? t('No reason was recorded.')} />;
  }
  if (download.state === 'STALLED') {
    return (
      <StatusCallout
        tone="warning"
        title={t('The download stalled.')}
        description={download.reason ?? t('No progress for a long time. Resume continues where the job stood.')}
      />
    );
  }
  if (download.state === 'STOPPED') {
    return <StatusCallout tone="info" title={t('The download was stopped.')} description={download.reason ?? t('What is stored stays. Resume continues where the job stood.')} />;
  }
  if (scanPendingCount > 0) {
    return (
      <StatusCallout
        tone="info"
        title={t('%count% files wait for the virus scan.', { replacements: { count: scanPendingCount } })}
        description={t('They are in the drive and open only after the scan; the list below shows the result of each file.')}
      />
    );
  }
  return null;
};

const PagesList = ({ pages, selectedPageId, onSelectPage }: { pages: BrowserDownloadPage[]; selectedPageId: number | null; onSelectPage: (pageId: number) => void }) => {
  const { t } = useTranslate();
  const columns: EntityListColumn<BrowserDownloadPage>[] = [
    {
      id: 'page',
      header: t('Page', { context: 'browser-download-page' }),
      width: '3fr',
      cell: page => (
        <span className="min-w-0">
          <span className="block truncate font-semibold" title={page.title ?? undefined}>
            {page.title?.trim() || (shortBrowserUrlOf(page.finalUrl ?? page.url) ?? `#${page.id}`)}
          </span>
          <span className="block truncate font-mono text-xs text-muted-foreground" title={page.finalUrl ?? page.url ?? undefined}>
            {page.finalUrl ?? page.url}
          </span>
        </span>
      ),
    },
    {
      id: 'state',
      header: t('State', { context: 'browser-download-page' }),
      width: 'content',
      cell: page => (
        <span title={page.reason ?? undefined}>
          <StatusBadge value={(page.state ?? null) as BrowserDownloadPageState | null} map={BROWSER_DOWNLOAD_PAGE_STATE} />
        </span>
      ),
    },
    { id: 'depth', header: t('Depth', { context: 'browser-download-page' }), width: 'content', align: 'end', cell: page => <span className="tabular-nums">{page.depth ?? 0}</span> },
    {
      id: 'status',
      header: t('HTTP', { context: 'browser-download-page' }),
      width: 'content',
      align: 'end',
      cell: page => (page.statusCode ? <span className={cn('tabular-nums', page.statusCode >= 400 && 'text-warning')}>{page.statusCode}</span> : <EmptyValue />),
    },
    {
      id: 'folder',
      header: t('Drive folder', { context: 'browser-download-page' }),
      width: '2fr',
      cell: page =>
        page.folderPath ? (
          <span className="block truncate font-mono text-xs" title={page.folderPath}>
            {page.folderPath}
          </span>
        ) : (
          <EmptyValue />
        ),
    },
    {
      id: 'reason',
      header: t('Reason', { context: 'browser-download-page' }),
      width: '2fr',
      cell: page =>
        page.reason ? (
          <span className="block truncate text-muted-foreground" title={page.reason}>
            {page.reason}
          </span>
        ) : (
          <EmptyValue />
        ),
    },
  ];
  return (
    <EntityListCard label={m('Pages', { context: 'browser-download' })}>
      <EntityListBody
        displayMode="table"
        columns={columns}
        items={pages}
        getRowKey={page => String(page.id)}
        rowAction={page => () => onSelectPage(page.id)}
        rowClassName={page => (page.id === selectedPageId ? 'bg-accent/60' : undefined)}
        emptyMessage={t('This job has no pages.')}
      />
    </EntityListCard>
  );
};

const FilesList = ({
  api,
  browserDownloadId,
  selectedPage,
  onClearPage,
}: {
  api: BrowserApi;
  browserDownloadId: number;
  selectedPage: BrowserDownloadPage | null;
  onClearPage: () => void;
}) => {
  const { t } = useTranslate();
  const [stateFilter, setStateFilter] = useState<BrowserDownloadFileStateFilter>('ALL');
  const [offset, setOffset] = useState(0);
  const filesQuery = api.useBrowserDownloadFilesQuery({
    browserDownloadId,
    browserDownloadPageId: selectedPage?.id,
    state: stateFilter === 'ALL' ? undefined : stateFilter,
    limit: BROWSER_DOWNLOAD_FILES_PAGE_SIZE,
    offset,
  });
  const files = filesQuery.data?.files?.elements ?? [];
  const hasMore = filesQuery.data?.hasMore ?? false;

  const columns: EntityListColumn<BrowserDownloadFile>[] = [
    {
      id: 'file',
      header: t('File', { context: 'browser-download-file' }),
      width: '3fr',
      cell: file => (
        <span className="min-w-0">
          <span className="flex min-w-0 items-center gap-2">
            <span className={cn('truncate font-semibold', isNotableBrowserDownloadFile(file.state) && 'text-destructive')} title={file.name ?? undefined}>
              {file.name ?? `#${file.id}`}
            </span>
            {file.role && (
              <Badge variant="outline" className="shrink-0 font-mono">
                {file.role}
              </Badge>
            )}
          </span>
          <span className="block truncate font-mono text-xs text-muted-foreground" title={file.sourceUrl ?? undefined}>
            {file.sourceUrl}
          </span>
        </span>
      ),
    },
    {
      id: 'state',
      header: t('State', { context: 'browser-download-file' }),
      width: 'content',
      cell: file => (
        <span title={file.reason ?? undefined}>
          <StatusBadge value={(file.state ?? null) as BrowserDownloadFileState | null} map={BROWSER_DOWNLOAD_FILE_STATE} />
        </span>
      ),
    },
    {
      id: 'type',
      header: t('Type', { context: 'browser-download-file' }),
      width: 'content',
      cell: file => (
        <span className="min-w-0 font-mono text-xs">
          <span className="block">{file.contentType ?? <EmptyValue />}</span>
          {file.claimedType && file.claimedType !== file.contentType && (
            <span className="block text-warning" title={t('The type the source claimed', { context: 'browser-download-file' })}>
              {file.claimedType}
            </span>
          )}
        </span>
      ),
    },
    {
      id: 'size',
      header: t('Size', { context: 'browser-download-file' }),
      width: 'content',
      align: 'end',
      cell: file => (
        <span className="min-w-0 tabular-nums whitespace-nowrap">
          <span className="block">{browserBytesLabelOf(file.sizeBytes ?? file.bytesTransferred) ?? <EmptyValue />}</span>
          {file.width && file.height ? (
            <span className="block text-xs text-muted-foreground">
              {file.width} × {file.height}
            </span>
          ) : null}
        </span>
      ),
    },
    {
      id: 'drivePath',
      header: t('In the drive', { context: 'browser-download-file' }),
      width: '2fr',
      cell: file =>
        file.drivePath ? (
          <span className="block truncate font-mono text-xs" title={file.drivePath}>
            {file.drivePath}
          </span>
        ) : (
          <EmptyValue />
        ),
    },
    {
      id: 'reason',
      header: t('Reason', { context: 'browser-download-file' }),
      width: '2fr',
      cell: file =>
        file.reason ? (
          <span className="block truncate text-muted-foreground" title={file.reason}>
            {file.reason}
          </span>
        ) : (
          <EmptyValue />
        ),
    },
  ];

  return (
    <>
      <EntityListCard
        label={m('Files', { context: 'browser-download' })}
        isRefetching={filesQuery.isFetching && !filesQuery.isLoading}
        toolbar={
          <EntityListToolbar
            trailing={
              <div className="flex flex-wrap items-center gap-2">
                {selectedPage && (
                  <Badge variant="secondary" className="max-w-80 gap-1">
                    <span className="truncate">
                      {t('Page: %name%', { replacements: { name: selectedPage.title?.trim() || (shortBrowserUrlOf(selectedPage.url) ?? `#${selectedPage.id}`) } })}
                    </span>
                    <button
                      type="button"
                      className="shrink-0 rounded-sm hover:text-foreground"
                      aria-label={t('Show the files of every page')}
                      onClick={() => {
                        onClearPage();
                        setOffset(0);
                      }}
                    >
                      <X className="size-3" />
                    </button>
                  </Badge>
                )}
                <SegmentedControl
                  value={stateFilter}
                  onValueChange={value => {
                    setStateFilter(value);
                    setOffset(0);
                  }}
                  options={FILE_STATE_OPTIONS}
                  aria-label={t('File state', { context: 'browser-download-file-filter' })}
                />
              </div>
            }
          />
        }
      >
        <EntityListBody
          displayMode="table"
          columns={columns}
          items={files}
          getRowKey={file => String(file.id)}
          isLoading={filesQuery.isLoading}
          emptyMessage={stateFilter === 'ALL' && !selectedPage ? t('This job has no files yet.') : t('No file matches.')}
          loadingMessage={t('Loading the files')}
          error={filesQuery.isError ? errorText(filesQuery.error, t('The files could not be loaded.')) : undefined}
        />
      </EntityListCard>
      {(offset > 0 || hasMore) && (
        <div className="flex items-center justify-end gap-2">
          <Button
            type="button"
            variant="outline"
            size="sm"
            disabled={offset === 0 || filesQuery.isFetching}
            onClick={() => setOffset(Math.max(0, offset - BROWSER_DOWNLOAD_FILES_PAGE_SIZE))}
          >
            <ChevronLeft />
            {t('Previous', { context: 'browser-pagination' })}
          </Button>
          <Button type="button" variant="outline" size="sm" disabled={!hasMore || filesQuery.isFetching} onClick={() => setOffset(offset + BROWSER_DOWNLOAD_FILES_PAGE_SIZE)}>
            {t('Next', { context: 'browser-pagination' })}
            <ChevronRight />
          </Button>
        </div>
      )}
    </>
  );
};

/** What the job was asked for, in one line each (pages and depth caps, path prefix, parts, images, device). */
const ParametersList = ({ download }: { download: BrowserDownload }) => {
  const { t } = useTranslate();
  const parameters = download.parameters;
  if (!parameters) return null;
  const urls = parameters.urls ?? [];
  const parts = parameters.parts ?? [];
  return (
    <DefinitionList
      items={[
        {
          id: 'urls',
          label: t('URLs', { context: 'browser-download-parameters' }),
          value:
            urls.length > 0 ? (
              <span className="flex flex-col gap-0.5">
                {urls.slice(0, 20).map(url => (
                  <span key={url} className="break-all font-mono text-xs">
                    {url}
                  </span>
                ))}
                {urls.length > 20 && <span className="text-xs text-muted-foreground">{t('and %count% more', { replacements: { count: urls.length - 20 } })}</span>}
              </span>
            ) : null,
        },
        { id: 'parts', label: t('Parts', { context: 'browser-download-parameters' }), value: parts.length > 0 ? <span className="font-mono text-xs">{parts.join(', ')}</span> : null },
        { id: 'images', label: t('Images', { context: 'browser-download-parameters' }), value: parameters.imageSelection ? <span className="font-mono text-xs">{parameters.imageSelection}</span> : null },
        { id: 'device', label: t('Device', { context: 'browser-download-parameters' }), value: parameters.device ? <span className="font-mono text-xs">{parameters.device}</span> : null },
        { id: 'pathPrefix', label: t('Path prefix', { context: 'browser-download-parameters' }), value: parameters.pathPrefix ? <span className="font-mono text-xs">{parameters.pathPrefix}</span> : null },
        { id: 'maxPages', label: t('At most pages', { context: 'browser-download-parameters' }), value: parameters.maxPages ?? null },
        { id: 'maxDepth', label: t('At most depth', { context: 'browser-download-parameters' }), value: parameters.maxDepth ?? null },
      ]}
    />
  );
};

export interface BrowserDownloadDetailScreenProps {
  api: BrowserApi;
  browserDownloadId: number;
  /** A link back (the job list), drawn left of the title. */
  backLink?: ReactNode;
  headerActions?: ReactNode;
  /** The link of a conversation in the host's agent screens; `null` = no link. */
  buildConversationHref?: (conversationId: number) => string | null;
  /** The host's router link for the conversation link; default `AdminUiProvider.linkComponent`, else a plain `<a>`. */
  linkComponent?: PageLinkComponent;
}

/**
 * One download job: its facts (state with the reason, kind, start URL, drive folder, conversation, progress, bytes,
 * start, last progress, end, report), what it was asked for, its pages (a click shows the page's files) and its files
 * with their state (stored, scan pending, duplicate, locked, quarantined, failed), type from the bytes and the claimed one,
 * size and drive path. A running job can be stopped, a stopped or stalled one resumed. Third-party text only as text.
 */
export const BrowserDownloadDetailScreen = ({ api, browserDownloadId, backLink, headerActions, buildConversationHref, linkComponent }: BrowserDownloadDetailScreenProps) => {
  const { t } = useTranslate();
  const downloadQuery = api.useBrowserDownloadQuery({ browserDownloadId });
  const scanPendingQuery = api.useBrowserDownloadFilesQuery({ browserDownloadId, state: 'scanPending', limit: 200 });
  const actions = useBrowserDownloadActions(api);
  const [selectedPageId, setSelectedPageId] = useState<number | null>(null);
  const download = downloadQuery.data?.download;
  const pages = downloadQuery.data?.pages?.elements ?? [];

  if (downloadQuery.isLoading) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-12 w-80" />
        <Skeleton className="h-32 w-full rounded-2xl" />
      </div>
    );
  }
  if (!download) {
    return (
      <div className="space-y-4">
        <PageHeader title={`#${browserDownloadId}`} leading={backLink} />
        <StatusCallout
          tone="destructive"
          title={t('This download was not found.')}
          description={downloadQuery.isError ? errorText(downloadQuery.error, t('The download could not be loaded.')) : undefined}
        />
      </div>
    );
  }

  const conversationHref = download.conversationId ? (buildConversationHref?.(download.conversationId) ?? null) : null;
  const selectedPage = pages.find(page => page.id === selectedPageId) ?? null;
  const scanPendingCount = scanPendingQuery.data?.files?.elements?.length ?? 0;
  return (
    <div className="space-y-6">
      <PageHeader
        leading={backLink}
        title={browserDownloadTitleOf(download)}
        description={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono text-xs">#{download.id}</span>
            <Badge variant="outline">{browserDownloadKindLabelOf(download.kind, t)}</Badge>
          </span>
        }
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {headerActions}
            <Button type="button" variant="outline" onClick={() => void downloadQuery.refetch?.()} disabled={downloadQuery.isFetching}>
              <RefreshCw className={cn(downloadQuery.isFetching && 'animate-spin')} />
              {t('Refresh')}
            </Button>
            {isBrowserDownloadStoppable(download) && (
              <Button
                type="button"
                variant="outline"
                className="border-destructive/40 text-destructive hover:bg-destructive/10 hover:text-destructive"
                disabled={actions.isPending}
                onClick={() => actions.askStop(download)}
              >
                <CirclePause />
                {t('Stop download', { context: 'browser-action' })}
              </Button>
            )}
            {isBrowserDownloadResumable(download) && (
              <Button type="button" variant="outline" disabled={actions.isPending} onClick={() => void actions.resume(download)}>
                <Play />
                {t('Resume download', { context: 'browser-action' })}
              </Button>
            )}
          </div>
        }
      />
      <DownloadStateCallout download={download} scanPendingCount={scanPendingCount} />
      <Card>
        <CardContent className="pt-6">
          <DefinitionList
            items={[
              {
                id: 'state',
                label: t('State', { context: 'browser-download' }),
                value: <StatusBadge value={(download.state ?? null) as BrowserDownloadState | null} map={BROWSER_DOWNLOAD_STATE} />,
              },
              { id: 'startUrl', label: t('Start URL', { context: 'browser-download' }), value: download.startUrl ? <UrlText url={download.startUrl} label={t('Open the page in a new tab')} /> : null },
              {
                id: 'via',
                label: t('Taken', { context: 'browser-download' }),
                value: download.via === 'session' ? t('From the open browser session', { context: 'browser-download-via' }) : t('By URL', { context: 'browser-download-via' }),
              },
              { id: 'folder', label: t('Drive folder', { context: 'browser-download' }), value: download.folderPath ? <span className="break-all font-mono text-xs">{download.folderPath}</span> : null },
              {
                id: 'conversation',
                label: t('Conversation', { context: 'browser-download' }),
                value: download.conversationId ? <BrowserConversationLink conversationId={download.conversationId} href={conversationHref} linkComponent={linkComponent} /> : null,
              },
              { id: 'space', label: t('Agent space', { context: 'browser-download' }), value: download.agentSpaceId ? <span className="font-mono text-xs">#{download.agentSpaceId}</span> : null },
              { id: 'account', label: t('Account', { context: 'browser-download' }), value: download.accountId ? <span className="font-mono text-xs">#{download.accountId}</span> : null },
              { id: 'tool', label: t('Tool', { context: 'browser-download' }), value: download.toolName ? <span className="font-mono text-xs">{download.toolName}</span> : null },
              { id: 'pages', label: t('Pages', { context: 'browser-download' }), value: browserDownloadProgressOf(download.pagesDone, download.pageCount) },
              { id: 'files', label: t('Files', { context: 'browser-download' }), value: browserDownloadProgressOf(download.filesDone, download.fileCount) },
              { id: 'failed', label: t('Failed', { context: 'browser-download' }), value: download.failedCount ?? 0 },
              { id: 'stored', label: t('Stored', { context: 'browser-download' }), value: browserBytesLabelOf(download.bytesStored) },
              { id: 'started', label: t('Started', { context: 'browser-download' }), value: <DateCell value={download.changeHistory?.createdTime ?? null} /> },
              { id: 'progress', label: t('Last progress', { context: 'browser-download' }), value: download.lastProgressAt ? <DateCell value={download.lastProgressAt} /> : null },
              { id: 'finished', label: t('Ended', { context: 'browser-download' }), value: download.finishedAt ? <DateCell value={download.finishedAt} /> : null },
              { id: 'reported', label: t('Reported to the agent', { context: 'browser-download' }), value: download.reportedAt ? <DateCell value={download.reportedAt} /> : null },
            ]}
          />
        </CardContent>
      </Card>
      {download.parameters && (
        <section className="space-y-4">
          <SectionHeader title={t('Asked for', { context: 'browser-download' })} />
          <Card>
            <CardContent className="pt-6">
              <ParametersList download={download} />
            </CardContent>
          </Card>
        </section>
      )}
      {pages.length > 0 && (
        <section className="space-y-4">
          <SectionHeader title={t('Pages', { context: 'browser-download' })} description={t('A click on a page shows only its files.')} />
          <PagesList pages={pages} selectedPageId={selectedPageId} onSelectPage={setSelectedPageId} />
        </section>
      )}
      <section className="space-y-4">
        <SectionHeader title={t('Files', { context: 'browser-download' })} />
        <FilesList key={selectedPageId ?? 'all'} api={api} browserDownloadId={download.id} selectedPage={selectedPage} onClearPage={() => setSelectedPageId(null)} />
      </section>
      {actions.dialog}
    </div>
  );
};
