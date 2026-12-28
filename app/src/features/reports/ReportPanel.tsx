import { router } from 'expo-router';
import { Platform, StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { ApiError } from '../../lib/api';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { ErrorState, SkeletonBlock } from '../../ui/states';
import { usePaper } from '../forms/paper/api';
import { PaperViewer } from '../forms/paper/PaperViewer';

/** A report beside the tree on a wide screen (L199): the paper view, with the full report one tap away. */
export function ReportPanel({ id, onClose }: { id: number; onClose: () => void }) {
  const { t } = useTranslation();
  const paper = usePaper(id);
  return (
    <GlassCard style={[styles.card, Platform.OS === 'web' && ({ position: 'sticky', top: 8 } as object)]}>
      <View style={styles.bar}>
        <NeuButton title={t('reports.open_full_report')} size="sm" onPress={() => router.push(`/(app)/reports/${id}` as never)} />
        <NeuButton title={t('common.close')} size="sm" variant="secondary" onPress={onClose} />
      </View>
      {paper.isLoading ? <SkeletonBlock height={320} /> : null}
      {paper.error ? (
        // The list beside it shows the one banner (L216.5).
        <ErrorState
          message={paper.error instanceof ApiError && paper.error.status === 0 ? t('states.offline_banner') : paper.error.message}
          onRetry={() => void paper.refetch()}
        />
      ) : null}
      {paper.data ? <PaperViewer key={id} paper={paper.data} /> : null}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { padding: 12, alignSelf: 'flex-start', width: '100%' },
  bar: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 10 },
});
