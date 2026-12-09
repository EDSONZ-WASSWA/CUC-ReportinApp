import type { ReactNode } from 'react';
import { Platform, StyleSheet, View, type StyleProp, type ViewStyle } from 'react-native';

import { LightTheme, Radius } from '../constants/theme';

/** Glassmorphism container (spec 7.3): translucent fill, blur on web, specular edge, soft navy shadow. */
export function GlassCard({ children, style }: { children: ReactNode; style?: StyleProp<ViewStyle> }) {
  return (
    <View style={[styles.card, Platform.OS === 'web' && (stylesWebBlur as object), style]}>
      <View pointerEvents="none" style={styles.specular} />
      {children}
    </View>
  );
}

const stylesWebBlur = { backdropFilter: 'blur(18px) saturate(150%)', WebkitBackdropFilter: 'blur(18px) saturate(150%)' };

const styles = StyleSheet.create({
  card: {
    backgroundColor: LightTheme.glassFill,
    borderRadius: Radius.card,
    borderWidth: 1,
    borderColor: LightTheme.glassBorder,
    padding: 20,
    shadowColor: '#003365',
    shadowOpacity: 0.12,
    shadowRadius: 32,
    shadowOffset: { width: 0, height: 8 },
    elevation: 4,
    overflow: 'hidden',
  },
  specular: {
    position: 'absolute',
    top: 0,
    left: 0,
    right: 0,
    height: 1,
    backgroundColor: 'rgba(255, 255, 255, 0.8)',
  },
});
