import type { ReactNode } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';

import { FontSize, Fonts } from '../constants/theme';
import { useTheme } from '../lib/theme';
import { BrandLogo } from './BrandLogo';
import { GlassCard } from './GlassCard';

/** A full page that stands in front of the app: maintenance, a needed update, the app lock. */
export function BlockingScreen({ title, lines, children }: { title: string; lines: string[]; children?: ReactNode }) {
  const { theme } = useTheme();
  return (
    <View style={[styles.root, { backgroundColor: theme.page }]}>
      <ScrollView contentContainerStyle={styles.scroll}>
        <View style={styles.logo}><BrandLogo size={56} /></View>
        <GlassCard style={styles.card}>
          <Text accessibilityRole="header" style={[styles.title, { color: theme.text }]}>{title}</Text>
          {lines.map((line, i) => (
            <Text key={i} style={[styles.line, { color: i === 0 ? theme.text : theme.textSoft }]}>{line}</Text>
          ))}
          {children ? <View style={styles.actions}>{children}</View> : null}
        </GlassCard>
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1 },
  scroll: { flexGrow: 1, alignItems: 'center', justifyContent: 'center', padding: 24 },
  logo: { marginBottom: 20 },
  card: { width: '100%', maxWidth: 440, padding: 24 },
  title: { fontFamily: Fonts.heading, fontSize: FontSize.xl, textAlign: 'center', marginBottom: 12 },
  line: { fontFamily: Fonts.body, fontSize: FontSize.base, textAlign: 'center', marginBottom: 10, lineHeight: 24 },
  actions: { marginTop: 8, gap: 8 },
});
