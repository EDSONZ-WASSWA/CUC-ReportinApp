import { useEffect, useState, type ReactNode } from 'react';
import { Animated, Platform, StyleSheet, Text, View, type GestureResponderEvent } from 'react-native';
import Svg, { Polyline } from 'react-native-svg';

import { Colors, FontSize, Fonts } from '../constants/theme';
import { useReducedMotion } from '../hooks/use-reduced-motion';
import { useTheme } from '../lib/theme';
import { GlassCard } from './GlassCard';

type Props = {
  label: string;
  value: number | string | null;
  unit?: string | null;
  /** Previous-period value — drives the trend arrow and "was N". */
  previous?: number | null;
  /** Mini series for the sparkline. */
  spark?: number[];
  /** Delta line rendered instead of "was N" — e.g. "▲ 2.1% on Q3". */
  delta?: string | null;
  /** Extra content under the footer row (e.g. a ProgressBar). */
  footer?: ReactNode;
};

/**
 * KPI tile (spec 7.5/7.6/7.7): count-up number, trend arrow, sparkline, and a
 * ≤8° pointer tilt with a moving gloss on web. All motion is transform/opacity
 * and stops under reduce-motion.
 */
export function KpiCard({ label, value, unit, previous, spark, delta, footer }: Props) {
  const { theme, resolved } = useTheme();
  const reduceMotion = useReducedMotion();
  const parsed = typeof value === 'number' ? value : value == null ? null : Number(value);
  const numeric = parsed != null && Number.isFinite(parsed) ? parsed : null;
  const [display, setDisplay] = useState(numeric ?? 0);
  const [tiltX] = useState(() => new Animated.Value(0));
  const [tiltY] = useState(() => new Animated.Value(0));

  // When the target changes, snap directly (render-phase adjustment) so a skipped
  // animation never leaves a stale number; the effect below animates the rest.
  const [seenNumeric, setSeenNumeric] = useState(numeric);
  if (numeric !== seenNumeric) {
    setSeenNumeric(numeric);
    if (numeric == null || reduceMotion) setDisplay(numeric ?? 0);
  }

  // Count-up (7.6) — skipped when the user asked for less motion.
  useEffect(() => {
    if (numeric == null || reduceMotion) return undefined;
    const anim = new Animated.Value(0);
    const id = anim.addListener(({ value: v }) => setDisplay(Math.round(v)));
    Animated.timing(anim, { toValue: numeric, duration: 600, useNativeDriver: false }).start();
    return () => anim.removeListener(id);
  }, [numeric, reduceMotion]);

  const onMove = Platform.OS === 'web' && !reduceMotion
    ? (e: GestureResponderEvent) => {
        const ne = e.nativeEvent as unknown as { offsetX?: number; offsetY?: number; currentTarget?: { offsetWidth?: number; offsetHeight?: number } };
        const w = ne.currentTarget?.offsetWidth ?? 1;
        const h = ne.currentTarget?.offsetHeight ?? 1;
        const x = ((ne.offsetX ?? 0) / w - 0.5) * 2;
        const y = ((ne.offsetY ?? 0) / h - 0.5) * 2;
        tiltX.setValue(Math.max(-8, Math.min(8, -y * 8)));
        tiltY.setValue(Math.max(-8, Math.min(8, x * 8)));
      }
    : undefined;
  const onLeave = Platform.OS === 'web'
    ? () => {
        Animated.parallel([
          Animated.spring(tiltX, { toValue: 0, useNativeDriver: true }),
          Animated.spring(tiltY, { toValue: 0, useNativeDriver: true }),
        ]).start();
      }
    : undefined;

  const rotateX = tiltX.interpolate({ inputRange: [-8, 8], outputRange: ['-8deg', '8deg'] });
  const rotateY = tiltY.interpolate({ inputRange: [-8, 8], outputRange: ['-8deg', '8deg'] });
  const up = numeric != null && previous != null && numeric >= Number(previous);

  const sparkPoints = spark && spark.length > 1
    ? spark.map((v, i) => {
        const min = Math.min(...spark);
        const max = Math.max(...spark);
        const span = max - min || 1;
        return `${(i / (spark.length - 1)) * 96},${26 - ((v - min) / span) * 22}`;
      }).join(' ')
    : null;

  return (
    // RN Web maps onMouseMove/onMouseLeave to pointer handlers; RN types don't know them.
    <View style={styles.wrap} {...({ onMouseMove: onMove, onMouseLeave: onLeave } as Record<string, unknown>)}>
      <Animated.View style={Platform.OS === 'web' ? { transform: [{ perspective: 800 }, { rotateX }, { rotateY }] } : undefined}>
        <GlassCard style={styles.card}>
          <Text style={[styles.label, { color: theme.textSoft }]}>{label}</Text>
          <Text style={[styles.value, { color: theme.text }]}>
            {numeric == null ? (value ?? '—') : display.toLocaleString()}
            {unit ? <Text style={styles.unit}> {unit}</Text> : null}
          </Text>
          <View style={styles.footer}>
            {delta ? (
              <Text style={[styles.trend, { color: up ? Colors.success : Colors.danger }]}>{delta}</Text>
            ) : previous != null && numeric != null ? (
              <Text style={[styles.trend, { color: up ? Colors.success : Colors.danger }]}>
                {up ? '▲' : '▼'} was {Number(previous).toLocaleString()}
              </Text>
            ) : (
              <View />
            )}
            {sparkPoints ? (
              <Svg width={96} height={28}>
                <Polyline points={sparkPoints} fill="none" stroke={resolved === 'dark' ? Colors.mist : Colors.teal} strokeWidth={2} />
              </Svg>
            ) : null}
          </View>
          {footer}
        </GlassCard>
      </Animated.View>
    </View>
  );
}

const styles = StyleSheet.create({
  // The outer tilt wrapper carries the flex sizing so every card in a row is equal width.
  wrap: { flexGrow: 1, flexBasis: 170, minWidth: 150 },
  card: { flex: 1 },
  label: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginBottom: 4 },
  value: { fontSize: FontSize.xl, fontFamily: Fonts.heading },
  unit: { fontSize: FontSize.sm, fontFamily: Fonts.body },
  footer: { flexDirection: 'row', alignItems: 'flex-end', justifyContent: 'space-between', marginTop: 8, minHeight: 28 },
  trend: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
});
