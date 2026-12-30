import { useState, type ReactNode } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../../constants/theme';
import { useTheme } from '../../../lib/theme';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { FieldControl } from '../../forms/renderer/FieldControl';
import { label, type SectionDef } from '../../forms/types';
import { useTreasuryForm } from './context';
import { giverColumn, giverText, localColumnLabel, localSlot, moneyColumns, rowSum } from './model';
import { Line, useAmount } from './parts';

/**
 * The cash book on a phone (L311): one giver at a time. A list of the rows, each opening its own entry (name, receipt
 * number and the amounts by fund), and "Add a giver". The columns are the published definition's; a local column shows
 * only while the church has an approved fund for its slot or the row already has an amount there.
 */
export function CashBookPhone({ section, rows, readOnly, errors, footer, onChange, onAddRow, onRemoveRow }: {
  section: SectionDef;
  rows: Record<string, unknown>[];
  readOnly?: boolean;
  errors?: Record<string, string>;
  /** The table's totals, under the list. */
  footer?: ReactNode;
  onChange: (path: string, value: unknown) => void;
  onAddRow: () => void;
  onRemoveRow: (index: number) => void;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { money } = useAmount();
  const form = useTreasuryForm();
  // L335: the row open in the sheet is followed by its id, as rows above it may come and go.
  const [opened, setOpen] = useState<{ at: number; id?: string } | null>(null);
  const found = opened?.id ? rows.findIndex((r) => r?._row === opened.id) : opened?.at ?? -1;
  const open = found < 0 ? null : found;
  const openRow = (at: number) => setOpen({ at, id: rows[at]?._row as string | undefined });
  if (opened && !opened.id && rows[opened.at]?._row) setOpen({ at: opened.at, id: rows[opened.at]!._row as string });
  const giver = giverColumn(section)!;
  const columns = section.columns ?? [];
  const words = { loose: t('p11.givers.loose'), removed: t('p11.givers.removed') };
  const amounts = moneyColumns(section);
  const receipt = columns.find((c) => c.type === 'integer');
  const row = open === null ? undefined : rows[open] ?? {};
  const shownAmounts = amounts.filter((c) => {
    if (localSlot(c.key) === null) return true;
    const approved = form?.funds?.some((f) => f.slot === localSlot(c.key) && f.status === 'approved');
    return approved || row?.[c.key] !== undefined && row?.[c.key] !== null && row?.[c.key] !== '';
  });
  const control = (key: string) => {
    const column = localColumnLabel(columns.find((c) => c.key === key)!, form?.funds);
    // Written by the row's id (L337); errors stay keyed by the row's place.
    const path = `${section.key}.${row?._row ? `~${row._row as string}` : open}.${key}`;
    return (
      <View key={key} style={styles.field}>
        <Text style={[styles.label, { color: theme.text }]}>{label(column.label)}</Text>
        <FieldControl field={column} value={row?.[key]} onChange={(v) => onChange(path, v)} readOnly={readOnly} locked={column.read_only} error={errors?.[`${section.key}.${open}.${key}`]} draftKey={path} />
      </View>
    );
  };
  const add = () => { onAddRow(); setOpen({ at: rows.length }); };

  return (
    <View testID="cash-book-phone">
      {rows.map((r, i) => (
        <Pressable key={(r._row as string | undefined) ?? i} accessibilityRole="button" onPress={() => openRow(i)} style={[styles.row, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
          <Text style={[styles.number, { color: theme.textSoft }]}>{i + 1}</Text>
          <View style={styles.who}>
            <Text style={[styles.name, { color: theme.text }]} numberOfLines={1}>{giverText(r[giver.key], words) ?? t('p11.book.no_name')}</Text>
            {receipt && r[receipt.key] ? <Text style={{ color: theme.textSoft, fontSize: FontSize.xs }}>{`${label(receipt.label)} ${String(r[receipt.key])}`}</Text> : null}
          </View>
          <Text style={[styles.total, { color: theme.text }]}>{money(rowSum(section, r))}</Text>
        </Pressable>
      ))}
      {rows.length === 0 ? <Line soft>{t('p11.book.empty')}</Line> : footer}
      {!readOnly ? <NeuButton title={t('p11.book.add_giver')} onPress={add} /> : null}

      <Modal visible={open !== null} title={open === null ? '' : t('p11.book.row_title', { n: open + 1 })} onClose={() => setOpen(null)}>
        {open !== null ? (
          <View>
            {control(giver.key)}
            {receipt ? control(receipt.key) : null}
            {shownAmounts.map((c) => control(c.key))}
            <Line strong>{`${t('p11.book.row_total')}: ${money(rowSum(section, row!))}`}</Line>
            <View style={styles.actions}>
              <NeuButton title={t('p11.book.done')} onPress={() => setOpen(null)} />
              {!readOnly ? <NeuButton title={t('p11.book.add_next')} variant="secondary" onPress={add} /> : null}
              {!readOnly ? <NeuButton title={t('forms.remove_row')} variant="ghost" onPress={() => { onRemoveRow(open); setOpen(null); }} /> : null}
            </View>
          </View>
        ) : null}
      </Modal>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { minHeight: 56, flexDirection: 'row', alignItems: 'center', gap: 10, borderWidth: 1, borderRadius: Radius.control, paddingHorizontal: 12, paddingVertical: 8, marginBottom: 8 },
  number: { width: 24, fontSize: FontSize.sm },
  who: { flex: 1 },
  name: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi },
  total: { fontSize: FontSize.sm, fontFamily: Fonts.bodyBold, fontVariant: ['tabular-nums'] },
  field: { marginBottom: 8 },
  label: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginBottom: 4 },
  actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 12 },
});
