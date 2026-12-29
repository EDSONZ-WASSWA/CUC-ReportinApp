/** Who approved a reporting policy, and where it is written down (L256.15). */
import { StyleSheet, Text } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { DatePicker } from '../../ui/DatePicker';
import { NeuInput } from '../../ui/NeuInput';
import type { Approval } from './model';

export function ApprovalFields({ value, onChange, errors = {} }: { value: Approval; onChange: (v: Approval) => void; errors?: Record<string, string[]> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const today = useConfDate().today();
  const error = (key: keyof Approval) => errors[`approval.${key}`]?.join(' ');
  return (
    <>
      <Text accessibilityRole="header" style={[styles.title, { color: theme.text }]}>{t('reporting.approval')}</Text>
      <Text style={[styles.hint, { color: theme.textSoft }]}>{t('reporting.approval_hint')}</Text>
      <NeuInput label={t('reporting.approved_by')} value={value.by} onChangeText={(by) => onChange({ ...value, by })} maxLength={200} error={error('by')} />
      <NeuInput label={t('reporting.reference')} value={value.reference} onChangeText={(reference) => onChange({ ...value, reference })} maxLength={100} error={error('reference')} />
      <DatePicker label={t('reporting.approved_on')} value={value.on} onChange={(on) => onChange({ ...value, on })} max={today} error={error('on')} />
    </>
  );
}

const styles = StyleSheet.create({
  title: { fontFamily: Fonts.headingSemi, fontSize: FontSize.base, marginTop: 12, marginBottom: 4 },
  hint: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginBottom: 10 },
});
