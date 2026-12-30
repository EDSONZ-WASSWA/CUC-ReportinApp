import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../../constants/theme';
import { useTheme } from '../../../lib/theme';
import { Icon } from '../../../ui/Icon';
import { useTreasuryForm } from './context';
import { GiverPickerDialog } from './GiverDialogs';
import { giverText, type GiverCellValue } from './model';

/** A cash-book "Name" cell: the giver's name (or "Loose cash"), picked from the church's list. */
export function GiverCell({ value, onChange, readOnly, label, error }: { value: unknown; onChange: (v: GiverCellValue) => void; readOnly?: boolean; label: string; error?: string }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const form = useTreasuryForm();
  const [open, setOpen] = useState(false);
  const text = giverText(value, { loose: t('p11.givers.loose'), removed: t('p11.givers.removed') });
  if (readOnly || !form?.churchId) {
    return <Text style={[styles.value, { color: theme.text }]}>{text ?? '—'}</Text>;
  }
  return (
    <View>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={`${label}: ${text ?? t('p11.givers.choose')}`}
        onPress={() => setOpen(true)}
        style={[styles.field, { borderColor: error ? theme.danger : theme.borderStrong, backgroundColor: theme.field }]}
      >
        <Text style={[styles.value, { color: text ? theme.text : theme.textSoft }]} numberOfLines={1}>{text ?? t('p11.givers.choose')}</Text>
        <Icon name="chevron-right" size={18} color={theme.textSoft} />
      </Pressable>
      {error ? <Text accessibilityRole="alert" style={{ color: theme.danger, fontSize: FontSize.xs }}>{error}</Text> : null}
      <GiverPickerDialog church={form.churchId} known={form.known} visible={open} onPick={onChange} onClose={() => setOpen(false)} />
    </View>
  );
}

const styles = StyleSheet.create({
  field: { minHeight: 44, flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 10, borderWidth: 1, borderRadius: Radius.control },
  value: { flex: 1, fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
});
