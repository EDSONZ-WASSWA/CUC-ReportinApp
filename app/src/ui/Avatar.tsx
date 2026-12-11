import { StyleSheet, Text, View } from 'react-native';

import { Colors, Fonts } from '../constants/theme';

type Props = {
  name: string;
  size?: number;
};

/** Initials disc (spec 7.7) — navy disc, white initials from the first two words. */
export function Avatar({ name, size = 40 }: Props) {
  const initials = name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0]?.toUpperCase())
    .join('');
  return (
    <View
      accessibilityLabel={name}
      style={[
        styles.disc,
        { width: size, height: size, borderRadius: size / 2 },
      ]}
    >
      <Text style={[styles.text, { fontSize: size * 0.38 }]}>{initials}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  disc: { backgroundColor: Colors.navy, alignItems: 'center', justifyContent: 'center' },
  text: { color: Colors.white, fontFamily: Fonts.heading },
});
