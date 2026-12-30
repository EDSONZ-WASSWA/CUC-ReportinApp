import { useQueryClient } from '@tanstack/react-query';
import { router, useLocalSearchParams } from 'expo-router';
import { useEffect } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../../../constants/theme';
import { PaperViewer } from '../../../../features/forms/paper/PaperViewer';
import { useIntervention, useInterventionPaper } from '../../../../features/interventions/api';
import { placeLine, stateOf } from '../../../../features/interventions/model';
import { useNow } from '../../../../features/interventions/useNow';
import { useInterventionText } from '../../../../features/interventions/useText';
import { useLocaleParam } from '../../../../hooks/use-locale';
import { useTheme } from '../../../../lib/theme';
import { GlassCard } from '../../../../ui/GlassCard';
import { NeuButton } from '../../../../ui/NeuButton';
import { Screen } from '../../../../ui/Screen';
import { ErrorState, SkeletonBlock } from '../../../../ui/states';
import { withReference } from '../../../../lib/requestRef';

/** How often the grant is asked about, so that a revoke closes the view. It records no look. */
const CHECK_MS = 30_000;

/**
 * The technical view of one report (L245.3): the paper, members' names hidden by the server (D69), read-only,
 * with no print or export, and only while the grant lasts.
 */
export default function InterventionView() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const qc = useQueryClient();
  const id = Number(useLocalSearchParams<{ id: string }>().id);
  const locale = useLocaleParam();
  const now = useNow(1000);
  const { left, refusal } = useInterventionText();
  const grant = useIntervention(id, CHECK_MS);
  const state = grant.data ? stateOf(grant.data, now) : null;
  const live = state === 'live';
  const paper = useInterventionPaper(id, locale, live);
  const refused = (paper.error as { code?: string } | null)?.code === 'intervention_not_live';
  const ended = (state !== null && !live) || refused;

  // The report leaves the memory with the grant.
  useEffect(() => {
    if (ended) qc.removeQueries({ queryKey: ['intervention-paper', id] });
  }, [ended, qc, id]);

  const back = () => router.replace('/(app)/admin/interventions' as never);
  const s = grant.data?.submission;

  return (
    <Screen>
      <GlassCard style={styles.bar}>
        <View style={styles.barText}>
          <Text accessibilityRole="header" style={[styles.title, { color: theme.text }]}>{s ? s.form_display_name || s.form : t('access.view_title')}</Text>
          {s ? <Text style={[styles.meta, { color: theme.textSoft }]}>{[s.reference_no, placeLine(s), s.period].filter(Boolean).join(' · ')}</Text> : null}
          <Text style={[styles.meta, { color: theme.textSoft }]}>{t('access.view_rules')}</Text>
          {live && !ended ? <Text testID="time-left" style={[styles.left, { color: theme.warnText }]}>{left(grant.data?.expires_at, now)}</Text> : null}
        </View>
        <NeuButton title={t('access.close_view')} variant="secondary" onPress={back} />
      </GlassCard>
      {ended ? <Text accessibilityRole="alert" style={[styles.ended, { color: theme.text }]}>{t('access.ended')}</Text>
        : grant.isError && !grant.data ? <ErrorState message={withReference(t('access.not_found'), grant.error)} onRetry={() => void grant.refetch()} />
          : paper.error ? <ErrorState message={refusal(paper.error)} onRetry={() => void paper.refetch()} />
            : paper.data ? <PaperViewer paper={paper.data} readOnly />
              : <SkeletonBlock height={320} />}
    </Screen>
  );
}

const styles = StyleSheet.create({
  bar: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: 12, marginBottom: 12, padding: 14 },
  barText: { flexGrow: 1, flexShrink: 1, flexBasis: 240 },
  title: { fontFamily: Fonts.bodySemi, fontSize: FontSize.base },
  meta: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginTop: 2 },
  left: { fontFamily: Fonts.bodyBold, fontSize: FontSize.sm, marginTop: 4 },
  ended: { fontFamily: Fonts.bodySemi, fontSize: FontSize.base, textAlign: 'center', padding: 24 },
});
