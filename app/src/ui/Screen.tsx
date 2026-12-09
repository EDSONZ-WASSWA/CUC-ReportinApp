import { LinearGradient } from 'expo-linear-gradient';
import type { ReactNode } from 'react';
import { Platform, ScrollView, StyleSheet, View, type StyleProp, type ViewStyle } from 'react-native';

import { Colors } from '../constants/theme';

/**
 * Page background (spec 7.2): soft vertical gradient with two blurred colour orbs.
 * Blur is a web effect; on native the low-opacity circles read the same without it.
 */
export function Screen({ children, scroll = true, style }: { children: ReactNode; scroll?: boolean; style?: StyleProp<ViewStyle> }) {
  const orbs = (
    <View pointerEvents="none" style={StyleSheet.absoluteFill}>
      <View style={[styles.orb, styles.orbTeal]} />
      <View style={[styles.orb, styles.orbNavy]} />
    </View>
  );

  return (
    <LinearGradient colors={['#ffffff', '#eef0fa', Colors.mist]} style={styles.gradient}>
      {orbs}
      {scroll ? (
        <ScrollView contentContainerStyle={[styles.content, style]} keyboardShouldPersistTaps="handled">
          {children}
        </ScrollView>
      ) : (
        <View style={[styles.content, style]}>{children}</View>
      )}
    </LinearGradient>
  );
}

const styles = StyleSheet.create({
  gradient: { flex: 1 },
  content: { flexGrow: 1, padding: 20 },
  orb: {
    position: 'absolute',
    borderRadius: 999,
    ...(Platform.OS === 'web' ? { filter: 'blur(90px)' } : {}),
  } as never,
  orbTeal: {
    width: 420,
    height: 420,
    top: -120,
    right: -100,
    backgroundColor: 'rgba(44, 110, 138, 0.25)',
  },
  orbNavy: {
    width: 460,
    height: 460,
    bottom: -160,
    left: -140,
    backgroundColor: 'rgba(0, 51, 101, 0.15)',
  },
});
