import { useRouter } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useAuth } from '../../lib/auth';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { useCardCounts } from './api';

/** L245.4, L258.1: on My Reports and the officers' Home, while a request waits or a grant is open. */
export function AccessRequestsCard() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { can } = useAuth();
  const router = useRouter();
  const { waiting, live } = useCardCounts(can('interventions.decide'));
  if (waiting === 0 && live === 0) return null;
  return (
    <Pressable accessibilityRole="link" onPress={() => router.push('/(app)/access-requests' as never)}>
      <GlassCard style={styles.card}>
        <View style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={[styles.title, { color: theme.text }]}>{t('access.requests_title')}</Text>
            {waiting > 0 ? <Text style={[styles.hint, { color: theme.warnText }]}>{t('access.waiting_card', { count: waiting })}</Text> : null}
            {live > 0 ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('access.live_card', { count: live })}</Text> : null}
          </View>
          <Text style={[styles.arrow, { color: theme.link }]}>›</Text>
        </View>
      </GlassCard>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 16 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  title: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi },
  hint: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 2 },
  arrow: { fontSize: 24, fontFamily: Fonts.bodyBold },
});
