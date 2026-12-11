import type { ReactNode } from 'react';
import { Platform, StyleSheet, View, type StyleProp, type ViewStyle } from 'react-native';

import { Colors, Radius } from '../constants/theme';
import { detectLiteLook } from '../lib/lite-look';
import { useTheme } from '../lib/theme';

/** Glassmorphism container (spec 7.3): translucent fill, blur on web, specular edge, soft navy shadow. Lite-look swaps to a solid surface of the same tint (7.9). */
export function GlassCard({ children, style }: { children: ReactNode; style?: StyleProp<ViewStyle> }) {
  const { theme, liteLook } = useTheme();
  const lite = liteLook || detectLiteLook();
  return (
    <View
      style={[
        styles.card,
        { backgroundColor: lite ? theme.surface : theme.glassFill, borderColor: lite ? theme.glassBorder : theme.glassBorder },
        Platform.OS === 'web' && !lite ? (stylesWebBlur as object) : null,
        style,
      ]}
    >
      <View pointerEvents="none" style={styles.specular} />
      {children}
    </View>
  );
}

const stylesWebBlur = { backdropFilter: 'blur(18px) saturate(150%)', WebkitBackdropFilter: 'blur(18px) saturate(150%)' };

const styles = StyleSheet.create({
  card: {
    borderRadius: Radius.card,
    borderWidth: 1,
    padding: 20,
    shadowColor: Colors.navy,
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
