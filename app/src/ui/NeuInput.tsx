import { StyleSheet, Text, TextInput, View, type TextInputProps } from 'react-native';

import { Colors, FontSize, LightTheme, Radius, Spacing } from '../constants/theme';

type Props = TextInputProps & {
  label: string;
  error?: string;
};

/** Inset neumorphic input (spec 7.4) with visible border, label and error text. */
export function NeuInput({ label, error, ...inputProps }: Props) {
  return (
    <View style={styles.wrap}>
      <Text style={styles.label}>{label}</Text>
      <TextInput
        placeholderTextColor={Colors.inkSoft}
        style={[styles.input, error ? styles.inputError : null]}
        {...inputProps}
      />
      {error ? <Text style={styles.error}>{error}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { marginBottom: Spacing(3) },
  label: {
    fontSize: FontSize.sm,
    fontWeight: '600',
    color: LightTheme.textSoft,
    marginBottom: 6,
  },
  input: {
    minHeight: 48,
    borderRadius: Radius.control,
    backgroundColor: Colors.neuBase,
    borderWidth: 1,
    borderColor: 'rgba(0, 51, 101, 0.18)',
    paddingHorizontal: 16,
    fontSize: FontSize.base,
    color: LightTheme.text,
  },
  inputError: { borderColor: Colors.danger },
  error: { color: Colors.danger, fontSize: FontSize.xs, marginTop: 4 },
});
