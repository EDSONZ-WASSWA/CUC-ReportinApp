import { Image } from 'expo-image';
import { StyleSheet } from 'react-native';

/**
 * Conference logo (spec 7.8): the bundled placeholder until a conference sets
 * its own. The official SDA file must replace assets/brand/sda-logo.placeholder.*
 * before release — it is also served from api/resources/brand for PDFs/printouts.
 */
const PLACEHOLDER = require('../../assets/brand/sda-logo.placeholder.png');

export function BrandLogo({ size = 36, uri }: { size?: number; uri?: string | null }) {
  return (
    <Image
      source={uri ? { uri } : PLACEHOLDER}
      style={[styles.logo, { width: size, height: size, borderRadius: size * 0.18 }]}
      contentFit="contain"
      accessibilityLabel="SDA logo"
    />
  );
}

const styles = StyleSheet.create({
  logo: { backgroundColor: '#ffffff' },
});
