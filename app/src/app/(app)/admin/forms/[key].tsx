import { useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { useDesignForm } from '../../../../features/builder/api';
import { BuilderScreen } from '../../../../features/builder/BuilderScreen';
import { EmptyState, ErrorState, SkeletonBlock } from '../../../../ui/states';
import { Screen } from '../../../../ui/Screen';
import { withReference } from '../../../../lib/requestRef';

/** Form builder route: loads the form and hands the draft (else the published version) to the builder. */
export default function DesignEditor() {
  const { t } = useTranslation();
  const { key } = useLocalSearchParams<{ key: string }>();
  const detail = useDesignForm(key ?? null);
  const [discards, setDiscards] = useState(0);

  if (detail.isLoading) return <Screen><SkeletonBlock lines={5} /></Screen>;
  if (detail.isError || !detail.data) return <Screen><ErrorState message={withReference(t('admin.load_form_failed'), detail.error)} onRetry={() => detail.refetch()} /></Screen>;

  const source = detail.data.draft?.definition ?? detail.data.published?.definition ?? null;
  if (!source) return <Screen><EmptyState title={t('admin.nothing_to_edit')} hint={t('admin.nothing_to_edit_hint')} /></Screen>;

  // The builder starts over (local edits, tab, selection) only when the document under it changes: a publish
  // (a new published version) or a discard. Creating a draft by a first save, submitting or withdrawing keep
  // the screen as it is, so the tab, the selection and the issue list survive (R10).
  return (
    <BuilderScreen
      key={`${detail.data.key}:${detail.data.published_version ?? ''}:${discards}`}
      onDiscarded={() => setDiscards((n) => n + 1)}
      formKey={detail.data.key}
      detail={detail.data}
      initial={source}
    />
  );
}
