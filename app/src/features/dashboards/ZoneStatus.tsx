import { router } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Icon } from '../../ui/Icon';
import type { DistrictFormStatus } from './api';
import { formName } from '../../lib/formName';

/** Which forms a district has sent and which are missing (L177). Each state has a mark and a word, not colour alone. */
export function ZoneStatusCard({ rows }: { rows: DistrictFormStatus[] }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  if (rows.length === 0) return null;
  return (
    <GlassCard style={styles.card}>
      <Text style={[styles.title, { color: theme.text }]} accessibilityRole="header">{t('dashboard.zone_status_title')}</Text>
      {rows.map((r) => (
        <View key={r.district.id} style={[styles.district, { borderBottomColor: theme.border }]}>
          <Text style={[styles.name, { color: theme.text }]}>{r.district.name}</Text>
          <View style={styles.forms}>
            {r.forms.map((f) => {
              const sent = f.status === 'on_time' || f.status === 'late' || f.status === 'sent';
              const missing = f.status === 'missing';
              const tint = sent ? theme.report.pillGood : missing ? theme.report.pillBad : { bg: theme.hover, fg: theme.textSoft };
              const word = sent ? t('dashboard.zone_sent') : missing ? t('dashboard.missing') : t('dashboard.zone_not_due');
              return (
                <Pressable
                  key={f.key}
                  accessibilityRole={f.submission_id ? 'link' : 'text'}
                  accessibilityLabel={`${formName(f)}${f.period?.label ? ` ${f.period.label}` : ''}: ${word}`}
                  disabled={!f.submission_id}
                  onPress={() => router.push(`/(app)/reports/${f.submission_id}` as never)}
                  style={[styles.pill, { backgroundColor: tint.bg }]}
                >
                  <Icon name={sent ? 'check' : missing ? 'close' : 'calendar'} size={13} color={tint.fg} />
                  <Text style={[styles.pillText, { color: tint.fg }]} numberOfLines={1}>
                    {formName(f)}{f.period?.label ? ` · ${f.period.label}` : ''} · {word}
                  </Text>
                </Pressable>
              );
            })}
          </View>
        </View>
      ))}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 16 },
  title: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 8 },
  district: { paddingVertical: 10, borderBottomWidth: StyleSheet.hairlineWidth, gap: 6 },
  name: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi },
  forms: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  pill: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 10, paddingVertical: 5, borderRadius: Radius.pill, maxWidth: '100%', minHeight: 32 },
  pillText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi, flexShrink: 1 },
});
