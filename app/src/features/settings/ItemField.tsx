import type { ReactElement } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Spacing } from '../../constants/theme';
import { isIsoDate } from '../../lib/calendar';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { useTerms } from '../../i18n/useTerms';
import { DatePicker } from '../../ui/DatePicker';
import { NeuCheckbox } from '../../ui/NeuCheckbox';
import { NeuInput } from '../../ui/NeuInput';
import { NeuSelect } from '../../ui/NeuSelect';
import { labelStyle, helperStyle } from '../../ui/field';
import { HistoryButton } from './history';
import { DenominationsEditor, FiguresEditor, FundColumnsEditor } from './editors';
import { Banner, ToggleChip } from './parts';
import { TimezonePicker } from './TimezonePicker';
import { choicesOf, controlFor, dateText, dateValue, localizedOf, localizedValue, type FigureSource, type SettingItem } from './model';

export const itemId = (key: string) => key.replace(/\./g, '_');

/** Month names in the active language, for the fiscal year start. */
function monthName(month: number, locale: string): string {
  try {
    return new Intl.DateTimeFormat(locale === 'lg' ? 'en' : locale, { month: 'long' }).format(new Date(2026, month - 1, 1));
  } catch {
    return String(month);
  }
}

export type ItemErrors = { own?: string; sub: Record<string, string> };

/** Splits `byKey` errors into the one for this item and those below it (`dashboard.figures.membership`). */
export function errorsFor(byKey: Record<string, string>, key: string): ItemErrors {
  const out: ItemErrors = { sub: {} };
  for (const [k, v] of Object.entries(byKey)) {
    if (k === key) out.own = v;
    else if (k.startsWith(`${key}.`)) out.sub[k.slice(key.length + 1).split('.')[0]] = v;
  }
  return out;
}

function formatForNote(value: unknown): string {
  if (Array.isArray(value)) return value.join(', ');
  if (value && typeof value === 'object') return JSON.stringify(value);
  return String(value ?? '');
}

/**
 * One setting, rendered by its `type` (control chosen in model.controlFor). The label and help
 * text come from the bundled labels (`settings.items.<key>`); the key list itself is the server's.
 */
export function ItemField({ item, value, onChange, errors }: {
  item: SettingItem; value: unknown; onChange: (v: unknown) => void; errors: ItemErrors;
}) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const cd = useConfDate();
  const terms = useTerms();
  const id = itemId(item.key);
  const label = t(`settings.items.${id}.label`, { defaultValue: item.key });
  const help = t(`settings.items.${id}.help`, { defaultValue: '' });
  const nextPeriod = item.applies === 'next_period';
  const control = controlFor(item);
  const helper = [help, nextPeriod ? t('settings.applies_next') : ''].filter(Boolean).join(' ');
  const err = errors.own;
  const optionLabel = (v: string, own?: string) => own ?? t(`settings.opt.${v}`, { defaultValue: v });

  const pending = item.pending ? (
    <Banner tone="info">
      {t('settings.pending', { value: typeof item.pending.value === 'string' ? optionLabel(item.pending.value) : formatForNote(item.pending.value), date: item.pending.applies_from })}
    </Banner>
  ) : null;

  let body: ReactElement;
  switch (control) {
    case 'text':
    case 'email':
    case 'url':
    case 'multiline':
      body = (
        <NeuInput
          label={label}
          value={String(value ?? '')}
          onChangeText={onChange}
          error={err}
          helper={helper || undefined}
          multiline={control === 'multiline'}
          autoCapitalize="none"
          autoCorrect={false}
          keyboardType={control === 'email' ? 'email-address' : control === 'url' ? 'url' : 'default'}
        />
      );
      break;
    case 'number': {
      const isMonth = item.key.endsWith('fiscal_year_start_month');
      if (isMonth) {
        body = (
          <NeuSelect
            label={label}
            value={String(value ?? '')}
            options={Array.from({ length: 12 }, (_, i) => ({ value: String(i + 1), label: `${i + 1} · ${monthName(i + 1, i18n.language)}` }))}
            onChange={(v) => onChange(Number(v))}
            error={err}
            helper={helper || undefined}
          />
        );
      } else {
        body = (
          <NeuInput
            label={label}
            value={String(value ?? '')}
            onChangeText={(v) => onChange(/^\d+$/.test(v.trim()) ? Number(v.trim()) : v)}
            keyboardType="number-pad"
            error={err}
            helper={helper || undefined}
          />
        );
      }
      break;
    }
    case 'timezone':
      body = <TimezonePicker label={label} value={String(value ?? '')} onChange={onChange} error={err} helper={helper || undefined} extra={choicesOf(item.options).map((c) => c.value)} />;
      break;
    case 'select': {
      const choices = choicesOf(item.options);
      const current = String(value ?? '');
      const list = choices.some((c) => c.value === current) ? choices : [...choices, { value: current }];
      body = (
        <NeuSelect
          label={label}
          value={current || null}
          options={list.map((c) => ({ value: c.value, label: optionLabel(c.value, c.label) }))}
          onChange={onChange}
          error={err}
          helper={helper || undefined}
        />
      );
      break;
    }
    case 'roles': {
      const selected = Array.isArray(value) ? (value as unknown[]).map(String) : [];
      const choices = choicesOf(item.options).map((c) => c.value);
      body = (
        <View accessibilityRole="group" accessibilityLabel={label}>
          <Text style={labelStyle(theme)}>{label}</Text>
          {choices.map((role) => (
            <NeuCheckbox
              key={role}
              label={terms.role(role)}
              value={selected.includes(role)}
              onChange={(on) => onChange(choices.filter((r) => (r === role ? on : selected.includes(r))))}
            />
          ))}
          {err ? <Text accessibilityRole="alert" style={[helperStyle(theme), { color: theme.danger }]}>{err}</Text> : helper ? <Text style={helperStyle(theme)}>{helper}</Text> : null}
        </View>
      );
      break;
    }
    case 'localized': {
      const text = localizedOf(value);
      body = (
        <View>
          <NeuInput label={t('settings.in_english', { label })} value={text.en} onChangeText={(en) => onChange(localizedValue(en, text.lg))} variant="multiline" maxLength={20000} error={err ?? errors.sub.en} helper={helper || undefined} />
          <NeuInput label={t('settings.in_luganda', { label })} value={text.lg} onChangeText={(lg) => onChange(localizedValue(text.en, lg))} variant="multiline" maxLength={20000} error={errors.sub.lg} />
        </View>
      );
      break;
    }
    case 'multi': {
      const selected = Array.isArray(value) ? (value as unknown[]).map(String) : [];
      let choices = choicesOf(item.options);
      if (choices.length === 0) {
        const pool = new Set<string>([...selected, ...(Array.isArray(item.default) ? (item.default as unknown[]).map(String) : [])]);
        choices = [...pool].map((v) => ({ value: v }));
      }
      body = (
        <View accessibilityRole="group" accessibilityLabel={label}>
          <Text style={labelStyle(theme)}>{label}</Text>
          <View style={styles.chips}>
            {choices.map((c) => {
              const on = selected.includes(c.value);
              return (
                <ToggleChip
                  key={c.value}
                  label={optionLabel(c.value, c.label)}
                  on={on}
                  onPress={() => onChange(on ? selected.filter((s) => s !== c.value) : choices.map((x) => x.value).filter((v) => v === c.value || selected.includes(v)))}
                />
              );
            })}
          </View>
          {err ? <Text accessibilityRole="alert" style={[helperStyle(theme), { color: theme.danger }]}>{err}</Text> : helper ? <Text style={helperStyle(theme)}>{helper}</Text> : null}
        </View>
      );
      break;
    }
    case 'date': {
      const text = dateText(value);
      body = (
        <DatePicker
          label={label}
          value={text}
          onChange={(v) => onChange(dateValue(v))}
          error={err}
          helper={[helper, isIsoDate(text) ? t('settings.date_set', { date: cd.day(text, true) }) : ''].filter(Boolean).join(' ') || undefined}
          clearable
        />
      );
      break;
    }
    case 'denominations': {
      const currencies = choicesOf(item.options).map((c) => c.value);
      body = (
        <DenominationsEditor
          label={label}
          value={(value && typeof value === 'object' ? value : {}) as Record<string, number[]>}
          currencies={currencies}
          onChange={onChange}
          error={err}
        />
      );
      break;
    }
    case 'fund_columns':
      body = <FundColumnsEditor label={label} value={value} saved={item.value} onChange={onChange} error={err} />;
      break;
    case 'figures':
      body = <FiguresEditor item={item} value={(value && typeof value === 'object' ? value : {}) as Record<string, FigureSource>} onChange={onChange} errors={errors} />;
      break;
    default:
      body = (
        <View>
          <Text style={labelStyle(theme)}>{label}</Text>
          <Text style={[styles.readonly, { color: theme.textSoft }]}>{formatForNote(item.value) || '—'}</Text>
        </View>
      );
  }
  return (
    <View style={styles.item}>
      {body}
      {pending}
      <HistoryButton settingKey={item.key} label={label} />
    </View>
  );
}

const styles = StyleSheet.create({
  item: { marginBottom: Spacing(2) },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 6 },
  readonly: { fontFamily: Fonts.body, fontSize: FontSize.sm },
});
