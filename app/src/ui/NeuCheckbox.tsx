import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, Fonts, Spacing } from '../constants/theme';
import { useTheme } from '../lib/theme';

type Props = {
  label: string;
  value: boolean;
  onChange: (value: boolean) => void;
  disabled?: boolean;
  error?: string;
};

/** Neumorphic checkbox (spec 7.4): soft inset box, navy check, 44pt touch row. */
export function NeuCheckbox({ label, value, onChange, disabled, error }: Props) {
  const { theme } = useTheme();
  return (
    <View style={styles.wrap}>
      <Pressable
        accessibilityRole="checkbox"
        accessibilityState={{ checked: value, disabled: !!disabled }}
        disabled={disabled}
        onPress={() => onChange(!value)}
        style={styles.row}
      >
        <View style={[styles.box, { backgroundColor: theme.inputBg, borderColor: error ? Colors.danger : theme.glassBorder }, value && styles.boxOn, disabled && styles.dim]}>
          {value ? <Text style={styles.tick}>✓</Text> : null}
        </View>
        <Text style={[styles.label, { color: theme.text }]}>{label}</Text>
      </Pressable>
      {error ? <Text style={styles.error}>{error}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { marginBottom: Spacing(2) },
  row: { flexDirection: 'row', alignItems: 'center', minHeight: 44, gap: 12 },
  box: {
    width: 26,
    height: 26,
    borderRadius: 8,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  boxOn: { backgroundColor: Colors.navy, borderColor: Colors.navy },
  tick: { color: Colors.white, fontSize: 16, fontWeight: '800', lineHeight: 20 },
  label: { fontSize: FontSize.base, fontFamily: Fonts.body, flex: 1 },
  error: { color: Colors.danger, fontSize: FontSize.xs, marginTop: 2, fontFamily: Fonts.body },
  dim: { opacity: 0.5 },
});
