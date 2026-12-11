import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, Fonts, Radius, Spacing } from '../constants/theme';
import { useTheme } from '../lib/theme';

type Props = {
  label: string;
  value: boolean;
  onChange: (value: boolean) => void;
  disabled?: boolean;
  hint?: string;
};

/** Soft toggle switch (spec 7.4) — a labelled neumorphic on/off control. */
export function NeuToggle({ label, value, onChange, disabled, hint }: Props) {
  const { theme } = useTheme();
  return (
    <View style={styles.wrap}>
      <Pressable
        accessibilityRole="switch"
        accessibilityState={{ checked: value, disabled: !!disabled }}
        disabled={disabled}
        onPress={() => onChange(!value)}
        style={styles.row}
      >
        <View style={[styles.track, { backgroundColor: theme.inputBg, borderColor: theme.glassBorder }, value && styles.trackOn, disabled && styles.dim]}>
          <View style={[styles.thumb, value && styles.thumbOn]} />
        </View>
        <Text style={[styles.label, { color: theme.text }]}>{label}</Text>
      </Pressable>
      {hint ? <Text style={[styles.hint, { color: theme.textSoft }]}>{hint}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { marginBottom: Spacing(3) },
  row: { flexDirection: 'row', alignItems: 'center', minHeight: 44, gap: 12 },
  track: {
    width: 52,
    height: 30,
    borderRadius: Radius.pill,
    borderWidth: 1,
    padding: 2,
    justifyContent: 'center',
  },
  trackOn: { backgroundColor: Colors.navy, borderColor: Colors.navy },
  thumb: {
    width: 24,
    height: 24,
    borderRadius: 12,
    backgroundColor: Colors.white,
    shadowColor: Colors.navy,
    shadowOpacity: 0.25,
    shadowRadius: 6,
    shadowOffset: { width: 1, height: 2 },
    elevation: 2,
  },
  thumbOn: { alignSelf: 'flex-end' },
  label: { fontSize: FontSize.base, fontFamily: Fonts.bodyMedium, flex: 1 },
  hint: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginLeft: 64, marginTop: 2 },
  dim: { opacity: 0.5 },
});
