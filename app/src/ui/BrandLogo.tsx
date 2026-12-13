import { Image } from 'expo-image';
import { StyleSheet } from 'react-native';

/**
 * Conference logo (spec 7.8): the official SDA mark bundled as the default;
 * a conference-level upload (admin settings) overrides it via `uri`.
 * api/resources/brand serves the same file for PDFs/printouts.
 */
const DEFAULT_LOGO = require('../../assets/brand/sda-logo.png');

export function BrandLogo({ size = 36, uri }: { size?: number; uri?: string | null }) {
  return (
    <Image
      source={uri ? { uri } : DEFAULT_LOGO}
      style={[styles.logo, { width: size, height: size, borderRadius: size * 0.18 }]}
      contentFit="contain"
      accessibilityLabel="SDA logo"
    />
  );
}

const styles = StyleSheet.create({
  logo: { backgroundColor: '#ffffff' },
});
