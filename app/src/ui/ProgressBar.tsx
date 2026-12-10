import { StyleSheet, View } from 'react-native';

import { Colors } from '../constants/theme';

/** Completeness bar (spec 7.7 ProgressBar). */
export function ProgressBar({ pct, height = 8 }: { pct: number; height?: number }) {
  const clamped = Math.max(0, Math.min(100, pct));
  return (
    <View style={[styles.track, { height, borderRadius: height / 2 }]}>
      <View
        style={[
          styles.fill,
          { height, borderRadius: height / 2, width: `${clamped}%`, backgroundColor: clamped >= 100 ? Colors.success : Colors.teal },
        ]}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  track: { backgroundColor: 'rgba(0,51,101,0.10)', overflow: 'hidden', width: '100%' },
  fill: { backgroundColor: Colors.teal },
});
