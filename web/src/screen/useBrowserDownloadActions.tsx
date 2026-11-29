'use client';

import { normalizeDddError } from '@mgamadeus/ddd-web/contract';
import { type ReactNode, useCallback, useState } from 'react';

import { FormDialog } from '@mgamadeus/ddd-admin-ui/form';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { notify } from '@mgamadeus/ddd-admin-ui/logic';
import type { BrowserApi } from '../api.ts';
import { browserDownloadTitleOf } from './format.ts';
import type { BrowserDownload } from '../types.ts';

export interface BrowserDownloadActions {
  /** Opens the stop dialog for a running job. */
  askStop: (download: BrowserDownload) => void;
  /** Resumes a stopped or stalled job at once (nothing is lost, so no dialog). */
  resume: (download: BrowserDownload) => Promise<void>;
  isPending: boolean;
  /** The stop dialog; render it once in the screen. */
  dialog: ReactNode;
}

/**
 * Stopping and resuming a download job by an operator. Stopping keeps every stored page and file and can be undone
 * with resume, which continues where the job stood; the agent gets the report when the job ends.
 */
export const useBrowserDownloadActions = (api: BrowserApi): BrowserDownloadActions => {
  const { t } = useTranslate();
  const [stopDownload, stopState] = api.useStopBrowserDownloadMutation();
  const [resumeDownload, resumeState] = api.useResumeBrowserDownloadMutation();
  const [download, setDownload] = useState<BrowserDownload | null>(null);

  const askStop = useCallback((next: BrowserDownload) => setDownload(next), []);

  const resume = async (next: BrowserDownload) => {
    try {
      await resumeDownload({ browserDownloadId: next.id }).unwrap();
      notify.success(t('Download resumed.'));
    } catch (error) {
      notify.error(normalizeDddError(error, t('The download could not be resumed.')).message);
    }
  };

  const dialog = (
    <FormDialog
      open={download !== null}
      onOpenChange={open => !open && setDownload(null)}
      title={download ? t('Stop the download %name%?', { replacements: { name: browserDownloadTitleOf(download) } }) : ''}
      description={t('The job stops after the current step. Every page and file stored so far stays in the drive, and the job can be resumed later.')}
      submitLabel={t('Stop download', { context: 'browser-action' })}
      pendingLabel={t('Stopping…', { context: 'browser-action' })}
      submitVariant="destructive"
      isPending={stopState.isLoading}
      onSubmit={async event => {
        event.preventDefault();
        if (!download) return;
        try {
          await stopDownload({ browserDownloadId: download.id }).unwrap();
          notify.success(t('Download stopped.'));
          setDownload(null);
        } catch (error) {
          notify.error(normalizeDddError(error, t('The download could not be stopped.')).message);
        }
      }}
    >
      {download && (
        <p className="text-[13px] text-muted-foreground">
          {t('So far: %pages% pages and %files% files stored.', {
            replacements: { pages: String(download.pagesDone ?? 0), files: String(download.filesDone ?? 0) },
          })}
        </p>
      )}
    </FormDialog>
  );

  return { askStop, resume, isPending: stopState.isLoading || resumeState.isLoading, dialog };
};
