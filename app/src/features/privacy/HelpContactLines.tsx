import { Linking, Pressable, StyleSheet, Text, View } from 'react-native';

import { FontSize, Fonts } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import type { HelpLine } from './model';

/** The help contact (L255): a phone number or an address opens the phone's own app. */
export function HelpContactLines({ lines }: { lines: HelpLine[] }) {
  const { theme } = useTheme();
  return (
    <View>
      {lines.map((l) =>
        l.href ? (
          <Pressable key={l.kind} accessibilityRole="link" onPress={() => void Linking.openURL(l.href!)} style={styles.tap}>
            <Text style={[styles.text, { color: theme.link }]}>{l.value}</Text>
          </Pressable>
        ) : (
          <Text key={l.kind} style={[styles.text, { color: theme.text }]}>{l.value}</Text>
        ),
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  tap: { minHeight: 44, justifyContent: 'center', alignSelf: 'flex-start' },
  text: { fontFamily: Fonts.body, fontSize: FontSize.sm },
});
