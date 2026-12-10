import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, Radius } from '../constants/theme';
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
  return (
    <View style={styles.empty}>
      <Text style={styles.emptyTitle}>{title}</Text>
      {hint ? <Text style={styles.emptyHint}>{hint}</Text> : null}
    </View>
  );
}

/** Error state (spec 7.9) — message plus retry. */
export function ErrorState({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <View style={styles.empty}>
      <Text style={[styles.emptyTitle, { color: Colors.danger }]}>Something went wrong</Text>
      <Text style={styles.emptyHint}>{message}</Text>
      {onRetry ? <NeuButton title="Try again" variant="secondary" onPress={onRetry} /> : null}
    </View>
  );
}

/** Offline banner (spec 7.9) — shown when a fetch failed with a network error. */
export function OfflineBanner() {
  return (
    <View style={styles.banner}>
      <Text style={styles.bannerText}>You are offline — showing the last saved data.</Text>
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
  emptyTitle: { fontSize: FontSize.lg, fontWeight: '700', color: Colors.navy, marginBottom: 6, textAlign: 'center' },
  emptyHint: { fontSize: FontSize.sm, color: Colors.inkSoft, textAlign: 'center' },
  banner: {
    backgroundColor: 'rgba(178,106,0,0.14)',
    borderWidth: 1,
    borderColor: 'rgba(178,106,0,0.35)',
    borderRadius: Radius.control,
    padding: 10,
    marginBottom: 12,
  },
  bannerText: { color: Colors.warning, fontSize: FontSize.sm, fontWeight: '600', textAlign: 'center' },
});
