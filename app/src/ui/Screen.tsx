import { LinearGradient } from 'expo-linear-gradient';
import { useEffect, useState, type ReactNode } from 'react';
import {
  Animated,
  Easing,
  Platform,
  ScrollView,
  StyleSheet,
  View,
  type StyleProp,
  type ViewStyle,
} from 'react-native';

import { useReducedMotion } from '../hooks/use-reduced-motion';
import { detectLiteLook } from '../lib/lite-look';
import { useTheme } from '../lib/theme';

const LIGHT_GRADIENT = ['#ffffff', '#eef0fa', '#c8cee9'] as const;

/**
 * Page background (spec 7.2): soft vertical gradient with two large blurred
 * colour orbs (teal ~25% top right, navy ~15% bottom left) drifting slowly —
 * transform/opacity only, and stopped entirely under reduce-motion (7.6).
 * Under lite-look the whole thing collapses to a solid surface (7.9).
 */
export function Screen({ children, scroll = true, style }: { children: ReactNode; scroll?: boolean; style?: StyleProp<ViewStyle> }) {
  const { theme, resolved, liteLook } = useTheme();
  const reduceMotion = useReducedMotion();
  const lite = liteLook || detectLiteLook();
  const [drift] = useState(() => new Animated.Value(0));

  useEffect(() => {
    if (reduceMotion || lite) return undefined;
    const loop = Animated.loop(
      Animated.sequence([
        Animated.timing(drift, { toValue: 1, duration: 14_000, easing: Easing.inOut(Easing.quad), useNativeDriver: true }),
        Animated.timing(drift, { toValue: 0, duration: 14_000, easing: Easing.inOut(Easing.quad), useNativeDriver: true }),
      ]),
    );
    loop.start();
    return () => loop.stop();
  }, [reduceMotion, lite, drift]);

  const dim = resolved === 'dark';
  const tealOpacity = dim ? 0.16 : 0.25;
  const navyOpacity = dim ? 0.1 : 0.15;
  const driftX = drift.interpolate({ inputRange: [0, 1], outputRange: [0, 16] });
  const driftY = drift.interpolate({ inputRange: [0, 1], outputRange: [0, -14] });

  const orbs = lite ? null : (
    // overflow hidden keeps the off-canvas orbs from widening the page on web.
    <View pointerEvents="none" style={[StyleSheet.absoluteFill, styles.orbClip]}>
      <Animated.View
        style={[
          styles.orb,
          styles.orbTeal,
          { opacity: tealOpacity, transform: [{ translateX: driftX }, { translateY: driftY }] },
        ]}
      />
      <Animated.View
        style={[
          styles.orb,
          styles.orbNavy,
          { opacity: navyOpacity, transform: [{ translateX: driftY }, { translateY: driftX }] },
        ]}
      />
    </View>
  );

  const inner = scroll ? (
    <ScrollView contentContainerStyle={[styles.content, style]} keyboardShouldPersistTaps="handled">
      {children}
    </ScrollView>
  ) : (
    <View style={[styles.content, style]}>{children}</View>
  );

  if (lite) {
    return <View style={[styles.gradient, { backgroundColor: theme.background }]}>{inner}</View>;
  }

  const colors = dim ? ([theme.background, theme.gradientEnd, theme.surface] as const) : LIGHT_GRADIENT;
  return (
    <LinearGradient colors={colors} style={styles.gradient}>
      {orbs}
      {inner}
    </LinearGradient>
  );
}

const styles = StyleSheet.create({
  gradient: { flex: 1 },
  content: { flexGrow: 1, padding: 20 },
  orbClip: { overflow: 'hidden' },
  orb: {
    position: 'absolute',
    borderRadius: 999,
    ...(Platform.OS === 'web' ? { filter: 'blur(90px)' } : {}),
  } as never,
  orbTeal: { width: 320, height: 320, top: -60, right: -40, backgroundColor: '#2c6e8a' },
  orbNavy: { width: 420, height: 420, bottom: -120, left: -80, backgroundColor: '#003365' },
});
