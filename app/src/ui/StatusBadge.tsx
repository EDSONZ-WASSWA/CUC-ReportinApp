import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../constants/theme';
import type { DisplayStatus } from '../features/forms/types';
import { statusBadge } from '../features/forms/status';

export function StatusBadge({ status }: { status: DisplayStatus }) {
  const { t } = useTranslation();
  const meta = statusBadge(status);
  return (
    <View style={[styles.badge, { backgroundColor: meta.bg }]}>
      <Text style={[styles.text, { color: meta.fg }]}>{t(`status.${status}`, meta.label)}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  badge: { borderRadius: Radius.pill, paddingHorizontal: 10, paddingVertical: 4, alignSelf: 'flex-start' },
  text: { fontSize: FontSize.xs, fontFamily: Fonts.bodyBold },
});
