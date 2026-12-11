import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Fonts, Radius } from '../constants/theme';
import { useTheme } from '../lib/theme';
import { NeuButton } from './NeuButton';

/** Loading placeholder block (spec 7.9 skeleton state). */
export function SkeletonBlock({ height = 120, lines = 0 }: { height?: number; lines?: number }) {
  return (
    <View style={styles.wrap}>
      {lines > 0 ? (
        Array.from({ length: lines }).map((_, i) => (
          <View key={i} style={[styles.line, { width: `${90 - i * 12}%` }]} />
        ))
      ) : (
        <View style={[styles.block, { height }]}>
          <ActivityIndicator color={Colors.teal} />
        </View>
      )}
    </View>
  );
}

/** Empty state (spec 7.9). */
export function EmptyState({ title, hint }: { title: string; hint?: string }) {
  const { theme } = useTheme();
  return (
    <View style={styles.empty}>
      <Text style={[styles.emptyTitle, { color: theme.text }]}>{title}</Text>
      {hint ? <Text style={[styles.emptyHint, { color: theme.textSoft }]}>{hint}</Text> : null}
    </View>
  );
}

/** Error state (spec 7.9) — message plus retry. */
export function ErrorState({ message, onRetry }: { message: string; onRetry?: () => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <View style={styles.empty}>
      <Text style={[styles.emptyTitle, { color: Colors.danger }]}>{t('common.error_generic')}</Text>
      <Text style={[styles.emptyHint, { color: theme.textSoft }]}>{message}</Text>
      {onRetry ? <NeuButton title={t('states.try_again')} variant="secondary" onPress={onRetry} /> : null}
    </View>
  );
}

/** Offline banner (spec 7.9) — shown when a fetch failed with a network error. */
export function OfflineBanner() {
  const { t } = useTranslation();
  return (
    <View style={styles.banner}>
      <Text style={styles.bannerText}>{t('states.offline_banner')}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { marginBottom: 12 },
  block: {
    backgroundColor: 'rgba(0,51,101,0.06)',
    borderRadius: Radius.card,
    alignItems: 'center',
    justifyContent: 'center',
  },
  line: {
    height: 14,
    borderRadius: 7,
    backgroundColor: 'rgba(0,51,101,0.08)',
    marginBottom: 10,
  },
  empty: { alignItems: 'center', paddingVertical: 40, paddingHorizontal: 24 },
  emptyTitle: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 6, textAlign: 'center' },
  emptyHint: { fontSize: FontSize.sm, fontFamily: Fonts.body, textAlign: 'center' },
  banner: {
    backgroundColor: 'rgba(178,106,0,0.14)',
    borderWidth: 1,
    borderColor: 'rgba(178,106,0,0.35)',
    borderRadius: Radius.control,
    padding: 10,
    marginBottom: 12,
  },
  bannerText: { color: Colors.warning, fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, textAlign: 'center' },
});
