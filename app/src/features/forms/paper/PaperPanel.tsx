import { useState, type ReactNode } from 'react';
import { View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { deviceOnline } from '../../../lib/deviceOnline';
import { ApiError } from '../../../lib/api';
import { notStored } from '../../../lib/loadState';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { ErrorState, OfflineBanner, SkeletonBlock } from '../../../ui/states';
import { usePaper } from './api';
import { PaperViewer } from './PaperViewer';
import type { PaperModel } from './types';

/**
 * A report shown as the paper (D30): the paper view by default for every role, with one tap to the structured
 * details view. `details` is the existing read-only form render; `actions` sit beside the zoom buttons.
 */
export function PaperPanel({ submissionId, locale, details, actions, cut }: {
  /** Shows a part of the paper; the whole of it when it answers null. */
  cut?: (paper: PaperModel) => PaperModel | null;
  submissionId: number;
  locale?: string;
  details: ReactNode;
  actions?: ReactNode;
}) {
  const { t } = useTranslation();
  const [view, setView] = useState<'paper' | 'details'>('paper');
  const paper = usePaper(view === 'paper' ? submissionId : null, { locale });

  // Offline the paper model is not cached, but the submission is: fall back to the details view.
  const paperOffline = view === 'paper' && (notStored(paper) || (paper.error instanceof ApiError && paper.error.status === 0 && !deviceOnline()));
  const shown = paperOffline ? 'details' : view;

  return (
    <View style={{ gap: 12 }}>
      <View accessibilityLabel={t('paper.view_switch')}>
        <SegmentedControl
          options={[{ value: 'paper', label: t('paper.view_paper') }, { value: 'details', label: t('paper.view_details') }]}
          value={shown}
          onChange={(v) => setView(v as 'paper' | 'details')}
        />
      </View>
      {paperOffline ? <OfflineBanner /> : null}
      {shown === 'details' ? details : paper.isLoading ? (
        <SkeletonBlock height={320} />
      ) : paper.error ? (
        <ErrorState message={paper.error instanceof ApiError && paper.error.status === 0 ? t('auth.server_unavailable') : paper.error.message} onRetry={() => void paper.refetch()} />
      ) : paper.data ? (
        <PaperViewer paper={cut?.(paper.data) ?? paper.data} actions={actions} />
      ) : null}
    </View>
  );
}
