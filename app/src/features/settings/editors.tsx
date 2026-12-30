import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius, Spacing } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { NeuSelect } from '../../ui/NeuSelect';
import { labelStyle, errorStyle, helperStyle } from '../../ui/field';
import { label } from '../forms/types';
import { asFunds, cleanFunds, fundProblem, FUND_KINDS, MAX_FUNDS, moveFund, type Fund } from './funds';
import { Tag, ToggleChip } from './parts';
import {
  figureFieldsOf, figureFieldText, figureForms, figureOptions, normaliseDenominations, parseDenomination, pickFigureForm,
  type FigureOption, type FigureSource, type SettingItem,
} from './model';

/** Denominations per currency: `{CODE: [number...]}`; highest first, no repeats. */
export function DenominationsEditor({ label, value, currencies, onChange, error }: {
  label: string; value: Record<string, number[]>; currencies: string[]; onChange: (v: Record<string, number[]>) => void; error?: string;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [raw, setRaw] = useState<Record<string, string>>({});
  const [bad, setBad] = useState<string | null>(null);
  const codes = Object.keys(value);
  const addable = currencies.filter((c) => !(c in value));

  const add = (code: string) => {
    const n = parseDenomination(raw[code] ?? '');
    if (n === null) { setBad(code); return; }
    setBad(null);
    onChange({ ...value, [code]: normaliseDenominations([...(value[code] ?? []), n]) });
    setRaw((r) => ({ ...r, [code]: '' }));
  };
  return (
    <View style={styles.block}>
      <Text style={labelStyle(theme)}>{label}</Text>
      {codes.length === 0 ? <Text style={[styles.note, { color: theme.textSoft }]}>{t('settings.denominations_none')}</Text> : null}
      {codes.map((code) => (
        <View key={code} style={[styles.card, { borderColor: theme.border }]}>
          <Text style={[styles.code, { color: theme.text }]}>{code}</Text>
          <View style={styles.chips}>
            {value[code].map((d) => (
              <Pressable
                key={d}
                accessibilityRole="button"
                accessibilityLabel={t('settings.remove_denomination', { value: d, code })}
                onPress={() => onChange({ ...value, [code]: value[code].filter((x) => x !== d) })}
                style={[styles.denom, { borderColor: theme.borderStrong, backgroundColor: theme.inputBg }]}
              >
                <Text style={[styles.denomText, { color: theme.text }]}>{d.toLocaleString('en-US')}  ✕</Text>
              </Pressable>
            ))}
          </View>
          <View style={styles.addRow}>
            <View style={{ flex: 1 }}>
              <NeuInput
                label={t('settings.add_denomination', { code })}
                value={raw[code] ?? ''}
                onChangeText={(v) => setRaw((r) => ({ ...r, [code]: v }))}
                keyboardType="number-pad"
                error={bad === code ? t('settings.denomination_invalid') : undefined}
                onSubmitEditing={() => add(code)}
              />
            </View>
            <NeuButton title={t('common.add')} variant="secondary" onPress={() => add(code)} />
          </View>
          <Pressable accessibilityRole="button" onPress={() => { const { [code]: _gone, ...rest } = value; void _gone; onChange(rest); }}>
            <Text style={[styles.remove, { color: theme.danger }]}>{t('settings.remove_currency', { code })}</Text>
          </Pressable>
        </View>
      ))}
      {addable.length > 0 ? (
        <View style={styles.chips}>
          {addable.map((c) => (
            <ToggleChip key={c} label={t('settings.add_currency', { code: c })} on={false} onPress={() => onChange({ ...value, [c]: [] })} />
          ))}
        </View>
      ) : null}
      {error ? <Text accessibilityRole="alert" style={errorStyle(theme)}>{error}</Text> : null}
    </View>
  );
}

/** The fund list (D91): each fund on or off, its names, kind, group and order. A saved key never changes. */
export function FundColumnsEditor({ label: title, value, saved, onChange, error }: {
  label: string; value: unknown; saved: unknown; onChange: (v: Fund[]) => void; error?: string;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const funds = asFunds(value);
  const known = new Set(asFunds(saved).map((f) => f.key));
  const set = (i: number, change: Partial<Fund>) => onChange(cleanFunds(funds.map((f, at) => (at === i ? { ...f, ...change } : f))));
  return (
    <View style={styles.block}>
      <Text style={labelStyle(theme)}>{title}</Text>
      <Text style={helperStyle(theme)}>{t('settings.fund_columns_note')}</Text>
      {funds.length === 0 ? <Text style={[styles.note, { color: theme.textSoft }]}>{t('settings.fund_columns_none')}</Text> : null}
      {funds.map((f, i) => {
        const problem = fundProblem(funds, i);
        const name = f.label.en || f.key || String(i + 1);
        return (
          <View key={i} testID={`fund-${f.key}`} style={[styles.card, { borderColor: theme.border }]}>
            <View style={styles.chips}>
              <ToggleChip label={`${name}: ${f.active ? t('settings.fund_on') : t('settings.fund_off')}`} on={f.active} onPress={() => set(i, { active: !f.active })} />
              <NeuButton title="↑" size="sm" variant="secondary" accessibilityLabel={t('settings.fund_up', { name })} disabled={i === 0} onPress={() => onChange(moveFund(funds, i, -1))} />
              <NeuButton title="↓" size="sm" variant="secondary" accessibilityLabel={t('settings.fund_down', { name })} disabled={i === funds.length - 1} onPress={() => onChange(moveFund(funds, i, 1))} />
              {!known.has(f.key) ? <NeuButton title={t('settings.fund_remove')} size="sm" variant="ghost" onPress={() => onChange(cleanFunds(funds.filter((_, at) => at !== i)))} /> : null}
            </View>
            {known.has(f.key)
              ? <Text style={[styles.note, { color: theme.textSoft }]}>{`${t('settings.fund_key')}: ${f.key}`}</Text>
              : <NeuInput label={t('settings.fund_key')} value={f.key} autoCapitalize="none" onChangeText={(key) => set(i, { key })} />}
            <NeuInput label={t('settings.fund_name_en')} value={f.label.en} onChangeText={(en) => set(i, { label: { ...f.label, en } })} />
            <NeuInput label={t('settings.fund_name_lg')} value={f.label.lg ?? ''} onChangeText={(lg) => set(i, { label: { ...f.label, lg } })} />
            <NeuSelect label={t('settings.fund_kind')} value={f.kind} options={FUND_KINDS.map((k) => ({ value: k, label: t(`p11.kind.${k}`) }))} onChange={(kind) => set(i, { kind: kind as Fund['kind'] })} />
            {f.kind === 'combined' ? <NeuInput label={t('settings.fund_group')} value={f.group ?? ''} autoCapitalize="none" onChangeText={(group) => set(i, { group })} /> : null}
            {problem ? <Text accessibilityRole="alert" style={errorStyle(theme)}>{t(`settings.fund_problem.${problem}`)}</Text> : null}
          </View>
        );
      })}
      {funds.length < MAX_FUNDS ? (
        <NeuButton title={t('settings.fund_add')} variant="secondary" onPress={() => onChange(cleanFunds([...funds, { key: '', label: { en: '' }, kind: 'local', order: funds.length + 1, active: true }]))} />
      ) : null}
      {error ? <Text accessibilityRole="alert" style={errorStyle(theme)}>{error}</Text> : null}
    </View>
  );
}

function FigureRow({ option, source, onChange, error }: {
  option: FigureOption; source: FigureSource | undefined; onChange: (s: FigureSource) => void; error?: string;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { figure, kind } = option;
  const formKey = source?.form_key ?? '';
  const forms = figureForms(option).map((f) => ({ value: f.form_key, label: `${f.form_name} (${f.form_key})` }));
  // A saved form that is no longer eligible stays visible, so it is never silently dropped.
  if (formKey && !forms.some((f) => f.value === formKey)) forms.push({ value: formKey, label: formKey });
  const fields = figureFieldsOf(option, formKey).map((f) => ({ value: f.field_key, label: figureFieldText(f, label) }));
  const current = source?.field_key;
  if (current && !fields.some((f) => f.value === current)) fields.push({ value: current, label: current });
  const kindLabel = t(`settings.figure_kind.${kind}`, { defaultValue: String(kind) });
  return (
    <View style={[styles.card, { borderColor: error ? theme.danger : theme.border }]}>
      <View style={styles.figHead}>
        <Text style={[styles.code, { color: theme.text }]}>{t(`settings.figures.${figure}`, { defaultValue: figure })}</Text>
        <Tag label={kindLabel} tone="info" />
      </View>
      <NeuSelect
        label={t('settings.figure_form')}
        value={formKey || null}
        placeholder={t('settings.figure_no_form')}
        options={[{ value: '', label: t('settings.figure_no_form') }, ...forms]}
        onChange={(v) => onChange(pickFigureForm(source, v))}
      />
      {kind !== 'report' && formKey ? (
        <NeuSelect
          label={t('settings.figure_field')}
          value={current ?? null}
          placeholder={t('settings.figure_pick_field')}
          options={fields}
          onChange={(v) => onChange({ ...(source as FigureSource), field_key: v })}
        />
      ) : null}
      {error ? <Text accessibilityRole="alert" style={errorStyle(theme)}>{error}</Text> : null}
    </View>
  );
}

/** Dashboard figure sources: per figure a form, then a field; the server lists what fits (L55). */
export function FiguresEditor({ item, value, onChange, errors }: {
  item: SettingItem; value: Record<string, FigureSource>; onChange: (v: Record<string, FigureSource>) => void;
  errors: { own?: string; sub: Record<string, string> };
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const figures = figureOptions(item.options);
  return (
    <View style={styles.block}>
      <Text style={helperStyle(theme)}>{t('settings.figures_note')}</Text>
      {figures.map((f) => (
        <FigureRow
          key={f.figure}
          option={f}
          source={value[f.figure]}
          error={errors.sub[f.figure]}
          onChange={(s) => onChange({ ...value, [f.figure]: s })}
        />
      ))}
      {errors.own ? <Text accessibilityRole="alert" style={errorStyle(theme)}>{errors.own}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  block: { marginBottom: Spacing(4) },
  card: { borderWidth: 1, borderRadius: Radius.tile, padding: 12, marginBottom: 10 },
  code: { fontFamily: Fonts.headingSemi, fontSize: FontSize.base, marginBottom: 6 },
  figHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8, flexWrap: 'wrap' },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 8 },
  denom: { borderWidth: 1, borderRadius: Radius.pill, paddingHorizontal: 12, minHeight: 36, justifyContent: 'center' },
  denomText: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
  addRow: { flexDirection: 'row', alignItems: 'flex-end', gap: 8 },
  remove: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm, paddingVertical: 8 },
  note: { fontFamily: Fonts.body, fontSize: FontSize.sm, marginVertical: 4 },
  fundRow: { flexDirection: 'row', alignItems: 'center', gap: 8, borderBottomWidth: 1, paddingVertical: 8 },
  fundName: { fontFamily: Fonts.bodyMedium, fontSize: FontSize.sm, flex: 1 },
});
