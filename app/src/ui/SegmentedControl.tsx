import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, Radius } from '../constants/theme';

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
  return (
    <View style={styles.row}>
      {options.map((option) => {
        const active = option.value === value;
        return (
          <Pressable
            key={option.value}
            accessibilityRole="button"
            disabled={disabled}
            onPress={() => onChange(option.value)}
            style={[styles.pill, active && styles.pillActive, disabled && styles.dim]}
          >
            <Text style={[styles.text, active && styles.textActive]}>{option.label}</Text>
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
    borderColor: 'rgba(0,51,101,0.2)',
    backgroundColor: Colors.neuBase,
    alignItems: 'center',
    justifyContent: 'center',
  },
  pillActive: { backgroundColor: Colors.navy, borderColor: Colors.navy },
  text: { color: Colors.ink, fontWeight: '600', fontSize: FontSize.sm },
  textActive: { color: Colors.white },
  dim: { opacity: 0.5 },
});
