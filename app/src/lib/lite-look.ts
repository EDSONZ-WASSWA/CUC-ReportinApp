import { Platform } from 'react-native';
import * as Device from 'expo-device';

/**
 * "Lite look" fallback detection (spec 7.9): where blur is expensive or
 * unsupported, glass collapses to a solid surface of the same tint. Detected
 * once per app run and cached.
 * Native heuristic: low-memory devices (<= 3 GB, where expo-device reports it)
 * get the solid look; blur is cheap enough elsewhere.
 */
let cached: boolean | null = null;

export function detectLiteLook(): boolean {
  if (cached !== null) return cached;
  if (Platform.OS === 'web') {
    cached = false; // the web implementation overrides this module
  } else {
    const memory = Device.totalMemory;
    cached = memory != null && memory > 0 && memory <= 3 * 1024 * 1024 * 1024;
  }
  return cached;
}
