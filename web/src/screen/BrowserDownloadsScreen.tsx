'use client';

import { normalizeDddError } from '@mgamadeus/ddd-web/contract';
import { ChevronLeft, ChevronRight, CirclePause, Play, RefreshCw } from 'lucide-react';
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
import { PageHeader } from '@mgamadeus/ddd-admin-ui/page';
import { Badge } from '@mgamadeus/ddd-admin-ui/primitives';
import { Button } from '@mgamadeus/ddd-admin-ui/primitives';
import { cn } from '@mgamadeus/ddd-admin-ui/primitives';
import { SegmentedControl } from '@mgamadeus/ddd-admin-ui/primitives';
import type { PageLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import type { BrowserApi } from '../api.ts';
import { BrowserConversationLink } from './BrowserConversationLink.tsx';
import {
  BROWSER_DOWNLOAD_STATE,
  type BrowserDownloadStateFilter,
  browserBytesLabelOf,
  browserDownloadProgressOf,
  browserDownloadTitleOf,
  isBrowserDownloadResumable,
  isBrowserDownloadStoppable,
} from './format.ts';
import type { BrowserDownload, BrowserDownloadState } from '../types.ts';
import { useBrowserDownloadActions } from './useBrowserDownloadActions.tsx';

export interface BrowserDownloadsScreenProps {
  /** `createBrowserApi(…)` of the host. */
  api: BrowserApi;
  /** Default "Downloads". */
  title?: ReactNode;
  description?: ReactNode;
  /** A link back (the session list), drawn left of the title. */
  backLink?: ReactNode;
  headerActions?: ReactNode;
  /** Opens a job's details (the host's route, e.g. `router.push(…)`). */
  onOpenDownload?: (browserDownloadId: number) => void;
  /** Only the jobs of this conversation (e.g. from the URL). */
  conversationId?: number;
  /** Only the jobs run for this account. */
  accountId?: number;
  /** The link of a conversation in the host's agent screens; `null` = no link. */
  buildConversationHref?: (conversationId: number) => string | null;
  /** The host's router link for the conversation link; default `AdminUiProvider.linkComponent`, else a plain `<a>`. */
  linkComponent?: PageLinkComponent;
  /** Jobs per page (default 50, at most 200). */
  pageSize?: number;
}

const STATE_OPTIONS = [
  { value: 'ALL', label: m('All', { context: 'browser-download-filter' }), context: 'browser-download-filter' },
  { value: 'RUNNING', label: m('Running', { context: 'browser-download-filter' }), context: 'browser-download-filter' },
  { value: 'DONE', label: m('Done', { context: 'browser-download-filter' }), context: 'browser-download-filter' },
  { value: 'STOPPED', label: m('Stopped', { context: 'browser-download-filter' }), context: 'browser-download-filter' },
  { value: 'STALLED', label: m('Stalled', { context: 'browser-download-filter' }), context: 'browser-download-filter' },
  { value: 'FAILED', label: m('Failed', { context: 'browser-download-filter' }), context: 'browser-download-filter' },
] as const satisfies readonly { value: BrowserDownloadStateFilter; label: string; context: string }[];

/** `PAGE` / `SITE` / `FILES` as a label. */
export const browserDownloadKindLabelOf = (kind: string | null | undefined, t: (text: string, options?: { context?: string }) => string): string => {
  switch (kind) {
    case 'SITE':
      return t('Site', { context: 'browser-download-kind' });
    case 'FILES':
      return t('Files', { context: 'browser-download-kind' });
    default:
      return t('Page', { context: 'browser-download-kind' });
  }
};

/**
 * The agents' download jobs (a page, a site or files into the drive), newest first: start URL and drive folder, kind,
 * state, pages and files done, failures, bytes stored, conversation, start, last progress; filter by state, page
 * through, stop a running job, resume a stopped or stalled one. URLs are third-party text and shown as text only.
 */
export const BrowserDownloadsScreen = ({
  api,
  title,
  description,
  backLink,
  headerActions,
  onOpenDownload,
  conversationId,
  accountId,
  buildConversationHref,
  linkComponent,
  pageSize = 50,
}: BrowserDownloadsScreenProps) => {
  const { t } = useTranslate();
  const [stateFilter, setStateFilter] = useState<BrowserDownloadStateFilter>('ALL');
  const [offset, setOffset] = useState(0);
  const listQuery = api.useBrowserDownloadsQuery({
    state: stateFilter === 'ALL' ? undefined : stateFilter,
    conversationId,
    accountId,
    limit: pageSize,
    offset,
  });
  const actions = useBrowserDownloadActions(api);
  const downloads = listQuery.data?.downloads?.elements ?? [];

  const columns: EntityListColumn<BrowserDownload>[] = [
    {
      id: 'job',
      header: t('Download', { context: 'browser-download' }),
      width: '3fr',
      cell: download => (
        <span className="min-w-0">
          <span className="flex min-w-0 items-center gap-2">
            <span className="truncate font-semibold" title={download.startUrl ?? undefined}>
              {browserDownloadTitleOf(download)}
            </span>
            <Badge variant="outline" className="shrink-0">
              {browserDownloadKindLabelOf(download.kind, t)}
            </Badge>
          </span>
          <span className="block truncate font-mono text-xs text-muted-foreground" title={download.folderPath ?? undefined}>
            {download.folderPath ?? `#${download.id}`}
          </span>
        </span>
      ),
    },
    {
      id: 'state',
      header: t('State', { context: 'browser-download' }),
      width: 'content',
      cell: download => (
        <span className="flex min-w-0 flex-col gap-0.5" title={download.reason ?? undefined}>
          <StatusBadge value={(download.state ?? null) as BrowserDownloadState | null} map={BROWSER_DOWNLOAD_STATE} />
        </span>
      ),
    },
    {
      id: 'pages',
      header: t('Pages', { context: 'browser-download' }),
      width: 'content',
      align: 'end',
      cell: download => <span className="tabular-nums">{browserDownloadProgressOf(download.pagesDone, download.pageCount) ?? <EmptyValue />}</span>,
    },
    {
      id: 'files',
      header: t('Files', { context: 'browser-download' }),
      width: 'content',
      align: 'end',
      cell: download => <span className="tabular-nums">{browserDownloadProgressOf(download.filesDone, download.fileCount) ?? <EmptyValue />}</span>,
    },
    {
      id: 'failed',
      header: t('Failed', { context: 'browser-download' }),
      width: 'content',
      align: 'end',
      cell: download => (
        <span className={cn('tabular-nums', (download.failedCount ?? 0) > 0 && 'font-semibold text-warning')}>{download.failedCount ?? 0}</span>
      ),
    },
    {
      id: 'stored',
      header: t('Stored', { context: 'browser-download' }),
      width: 'content',
      align: 'end',
      cell: download => <span className="tabular-nums whitespace-nowrap">{browserBytesLabelOf(download.bytesStored) ?? <EmptyValue />}</span>,
    },
    {
      id: 'conversation',
      header: t('Conversation', { context: 'browser-download' }),
      width: 'content',
      cell: download => {
        if (!download.conversationId) return <EmptyValue />;
        const href = buildConversationHref?.(download.conversationId) ?? null;
        return (
          <span data-row-action-ignore>
            <BrowserConversationLink conversationId={download.conversationId} href={href} linkComponent={linkComponent} />
          </span>
        );
      },
    },
    { id: 'started', header: t('Started', { context: 'browser-download' }), width: 'content', cell: download => <DateCell value={download.changeHistory?.createdTime ?? null} /> },
    { id: 'progress', header: t('Last progress', { context: 'browser-download' }), width: 'content', cell: download => <DateCell value={download.lastProgressAt ?? null} /> },
    {
      id: 'actions',
      header: <span className="sr-only">{t('Actions', { context: 'table-column' })}</span>,
      width: 'content',
      pin: 'end',
      cell: download => {
        if (isBrowserDownloadStoppable(download)) {
          return (
            <Button
              type="button"
              variant="ghost"
              size="icon-sm"
              data-row-action-ignore
              disabled={actions.isPending}
              aria-label={t('Stop the download %name%', { replacements: { name: browserDownloadTitleOf(download) } })}
              title={t('Stop download', { context: 'browser-action' })}
              onClick={() => actions.askStop(download)}
            >
              <CirclePause />
            </Button>
          );
        }
        if (isBrowserDownloadResumable(download)) {
          return (
            <Button
              type="button"
              variant="ghost"
              size="icon-sm"
              data-row-action-ignore
              disabled={actions.isPending}
              aria-label={t('Resume the download %name%', { replacements: { name: browserDownloadTitleOf(download) } })}
              title={t('Resume download', { context: 'browser-action' })}
              onClick={() => void actions.resume(download)}
            >
              <Play />
            </Button>
          );
        }
        return null;
      },
    },
  ];

  const hasMore = listQuery.data?.hasMore ?? false;

  return (
    <div className="space-y-6">
      <PageHeader
        leading={backLink}
        title={title ?? t('Downloads', { context: 'browser-download' })}
        description={
          description ?? t('Pages, sites and files the agents save into the drive, as jobs in the background. Every file is stored, nothing is run; URLs are third-party text.')
        }
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {headerActions}
            <Button type="button" variant="outline" onClick={() => void listQuery.refetch?.()} disabled={listQuery.isFetching}>
              <RefreshCw className={cn(listQuery.isFetching && 'animate-spin')} />
              {t('Refresh')}
            </Button>
          </div>
        }
      />
      <EntityListCard
        label={m('Downloads', { context: 'browser-download' })}
        isRefetching={listQuery.isFetching && !listQuery.isLoading}
        toolbar={
          <EntityListToolbar
            trailing={
              <SegmentedControl
                value={stateFilter}
                onValueChange={value => {
                  setStateFilter(value);
                  setOffset(0);
                }}
                options={STATE_OPTIONS}
                aria-label={t('Download state', { context: 'browser-download-filter' })}
              />
            }
          />
        }
      >
        <EntityListBody
          displayMode="table"
          columns={columns}
          items={downloads}
          getRowKey={download => String(download.id)}
          rowAction={onOpenDownload ? download => () => onOpenDownload(download.id) : undefined}
          isLoading={listQuery.isLoading}
          emptyMessage={stateFilter === 'ALL' ? t('No download yet: a job starts when an agent saves a page, a site or files.') : t('No download in this state.')}
          loadingMessage={t('Loading the downloads')}
          error={listQuery.isError ? normalizeDddError(listQuery.error, t('The downloads could not be loaded.')).message : undefined}
        />
      </EntityListCard>
      {(offset > 0 || hasMore) && (
        <div className="flex items-center justify-end gap-2">
          <Button type="button" variant="outline" size="sm" disabled={offset === 0 || listQuery.isFetching} onClick={() => setOffset(Math.max(0, offset - pageSize))}>
            <ChevronLeft />
            {t('Newer', { context: 'browser-pagination' })}
          </Button>
          <Button type="button" variant="outline" size="sm" disabled={!hasMore || listQuery.isFetching} onClick={() => setOffset(offset + pageSize)}>
            {t('Older', { context: 'browser-pagination' })}
            <ChevronRight />
          </Button>
        </div>
      )}
      {actions.dialog}
    </div>
  );
};
