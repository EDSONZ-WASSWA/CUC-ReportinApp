import { StyleSheet, Text, TextInput, View, type TextInputProps } from 'react-native';

import { Colors, FontSize, Fonts, Radius, Spacing } from '../constants/theme';
import { useTheme } from '../lib/theme';

type Props = TextInputProps & {
  label: string;
  error?: string;
};

/** Multi-line inset input (spec 7.4): same border/focus/error affordances as NeuInput. */
export function NeuTextArea({ label, error, ...inputProps }: Props) {
  const { theme } = useTheme();
  return (
    <View style={styles.wrap}>
      <Text style={[styles.label, { color: theme.textSoft }]}>{label}</Text>
      <TextInput
        multiline
        placeholderTextColor={theme.textSoft}
        style={[styles.input, { backgroundColor: theme.inputBg, color: theme.text }, error ? styles.inputError : null]}
        textAlignVertical="top"
        {...inputProps}
      />
      {error ? <Text style={styles.error}>{error}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { marginBottom: Spacing(3) },
  label: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginBottom: 6 },
  input: {
    minHeight: 110,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: 'rgba(0, 51, 101, 0.18)',
    paddingHorizontal: 16,
    paddingVertical: 12,
    fontSize: FontSize.base,
    fontFamily: Fonts.body,
  },
  inputError: { borderColor: Colors.danger },
  error: { color: Colors.danger, fontSize: FontSize.xs, marginTop: 4, fontFamily: Fonts.body },
});
