import { useEffect } from 'react';
import { Pressable, StyleSheet, Text } from 'react-native';

import { Colors, FontSize, Fonts, Radius } from '../constants/theme';
import { useTheme } from '../lib/theme';

type Props = {
  visible: boolean;
  message: string;
  kind?: 'info' | 'success' | 'error';
  onHide?: () => void;
  /** Auto-hide delay, ms. 0 = manual dismiss only. */
  duration?: number;
};

const KIND_COLOR = { info: Colors.navy, success: Colors.success, error: Colors.danger } as const;

/** Glass toast (spec 7.3/7.7) — transient status line above content. */
export function Toast({ visible, message, kind = 'info', onHide, duration = 3500 }: Props) {
  const { theme } = useTheme();

  useEffect(() => {
    if (!visible || !duration || !onHide) return undefined;
    const timer = setTimeout(onHide, duration);
    return () => clearTimeout(timer);
  }, [visible, duration, onHide]);

  if (!visible) return null;
  return (
    <Pressable
      accessibilityRole="alert"
      accessibilityLiveRegion="polite"
      onPress={onHide}
      style={[styles.toast, { backgroundColor: theme.surface, borderColor: theme.glassBorder }]}
    >
      <Text style={[styles.dot, { color: KIND_COLOR[kind] }]}>●</Text>
      <Text style={[styles.text, { color: theme.text }]}>{message}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  toast: {
    position: 'absolute',
    bottom: 24,
    alignSelf: 'center',
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    borderRadius: Radius.pill,
    borderWidth: 1,
    paddingHorizontal: 18,
    paddingVertical: 10,
    shadowColor: Colors.navy,
    shadowOpacity: 0.2,
    shadowRadius: 16,
    shadowOffset: { width: 0, height: 4 },
    elevation: 6,
    zIndex: 50,
  },
  dot: { fontSize: 10 },
  text: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
});
