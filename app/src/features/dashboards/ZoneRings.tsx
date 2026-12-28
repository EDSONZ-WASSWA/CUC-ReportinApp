import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { MiniRing } from '../../ui/MiniRing';
import type { Dashboard } from './api';

/** Submitted against expected, one ring per zone, under the status donut. */
export function ZoneRings({ zones }: { zones: NonNullable<Dashboard['submission_status']>['by_zone'] }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  if (zones.length === 0) return null;
  return (
    <View>
      <Text style={[styles.title, { color: theme.textSoft }]}>{t('dashboard.by_zone_title')}</Text>
      <View style={styles.rings}>
        {zones.map((z) => {
          const submitted = z.on_time + z.late;
          return (
            <View key={z.zone_id} style={styles.ring}>
              <MiniRing pct={z.expected > 0 ? (submitted / z.expected) * 100 : 0} color={theme.link} track={theme.skeleton} />
              <Text style={[styles.code, { color: theme.text }]}>{z.code}</Text>
              <Text style={[styles.meta, { color: theme.textSoft }]}>{submitted}/{z.expected}</Text>
            </View>
          );
        })}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi, marginTop: 8, marginBottom: 6, textTransform: 'uppercase' },
  rings: { flexDirection: 'row', flexWrap: 'wrap', gap: 14 },
  ring: { alignItems: 'center', width: 64 },
  code: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi, marginTop: 4 },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body },
});
