import { StyleSheet, Text } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { formatDateTime } from '../../lib/format';
import { useConfig } from '../../lib/ConfigProvider';
import { useTheme } from '../../lib/theme';
import { hasProvenance, provenance } from './provenance';
import type { Submission } from './types';

/** "Filled by … · Sent by … on …" under the title of the fill and report screens (D24, L174). */
export function ProvenanceLine({ submission }: { submission: Submission }) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const { config } = useConfig();
  const tz = config.signed_in?.calendar.timezone;
  const p = provenance(submission);
  if (!hasProvenance(p)) return null;
  const parts: string[] = [];
  if (p.filledBy.length > 0) parts.push(t('fill.filled_by', { names: p.filledBy.join(', ') }));
  if (p.sentBy) parts.push(t('fill.sent_by', { name: p.sentBy, date: formatDateTime(p.sentAt, i18n.language, tz) }));
  if (p.firstBy) parts.push(t('fill.first_sent_by', { name: p.firstBy, date: formatDateTime(p.firstAt, i18n.language, tz) }));
  if (p.editedBy) parts.push(t('fill.edited_by', { name: p.editedBy, date: formatDateTime(p.editedAt, i18n.language, tz) }));
  return <Text style={[styles.line, { color: theme.textSoft }]} testID="provenance">{parts.join(' · ')}</Text>;
}

const styles = StyleSheet.create({
  line: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginBottom: 8 },
});
