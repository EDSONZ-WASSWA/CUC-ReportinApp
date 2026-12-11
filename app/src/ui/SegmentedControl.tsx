import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, Fonts, Radius } from '../constants/theme';
import { useTheme } from '../lib/theme';

export type Option = { value: string; label: string };

/** Pill radio group — yes/no, scope switch and small choices. Touch targets ≥44pt. */
export function SegmentedControl({
  options,
  value,
  onChange,
  disabled,
}: {
  options: Option[];
  value: string | null;
  onChange: (value: string) => void;
  disabled?: boolean;
}) {
  const { theme } = useTheme();
  return (
    <View style={styles.row}>
      {options.map((option) => {
        const active = option.value === value;
        return (
          <Pressable
            key={option.value}
            accessibilityRole="button"
            accessibilityState={{ selected: active, disabled: !!disabled }}
            disabled={disabled}
            onPress={() => onChange(option.value)}
            style={[styles.pill, { backgroundColor: theme.inputBg, borderColor: theme.glassBorder }, active && styles.pillActive, disabled && styles.dim]}
          >
            <Text style={[styles.text, { color: theme.text }, active && styles.textActive]}>{option.label}</Text>
          </Pressable>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  pill: {
    minHeight: 44,
    paddingHorizontal: 16,
    borderRadius: Radius.pill,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  pillActive: { backgroundColor: Colors.navy, borderColor: Colors.navy },
  text: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
  textActive: { color: Colors.white },
  dim: { opacity: 0.5 },
});
