import { useContext, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius, type Theme } from '../../../constants/theme';
import { useTheme } from '../../../lib/theme';
import { useViewportWidth } from '../../../lib/viewport';
import { Combobox } from '../../../ui/Combobox';
import { fieldBox } from '../../../ui/field';
import { NeuCheckbox } from '../../../ui/NeuCheckbox';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { choiceMode, displayNumber, fieldIssue, maskMonth, normType, orderedSelection, ratingMode, ratingScale, toggleOption } from '../fieldValue';
import { fillLayout } from '../fillLayout';
import { groupDigits } from '../numberFormat';
import { label, type FieldDef } from '../types';
import { FieldFocus } from '../fieldFocus';
import { UnfinishedInput } from '../unfinished';
import { draftAfterBlur, halfTypedKey, numericText, shownDraft, typedValue, type Draft } from '../typedInput';
import type { RollupMeta } from '../rollups';
import { GiverCell } from '../../treasury/live/GiverCell';

export type ControlProps = {
  /** Where the value lives, so half-typed text is kept while the field is off the screen (L337). */
  draftKey?: string;
  field: FieldDef;
  value: unknown;
  onChange: (value: unknown) => void;
  onToggleNa?: () => void;
  na?: boolean;
  locked?: boolean;
  readOnly?: boolean;
  error?: string;
  compact?: boolean;
  /** A line under a read-only value (the sender's name preview on an auto field, L135). */
  hint?: string;
  /** L307.4: the server fills this figure from the confirmed weekly reports; it cannot be typed. */
  rollup?: RollupMeta;
  /** The different figure that was here before the weekly reports' figure took its place. */
  replaced?: unknown;
};

const NUMERIC = new Set(['integer', 'decimal', 'percent', 'currency']);
/** Types whose half-typed text is not yet a value (L335.4). */
const HELD = new Set([...NUMERIC, 'date', 'month']);

/** One control per field type (spec 9.2). Neumorphic inset input, 1px border, error style. */
export function FieldControl({ field, value, onChange, onToggleNa, na, locked, readOnly, error, compact, hint, rollup, replaced, draftKey }: ControlProps) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const [focused, setFocused] = useState(false);
  // The text as typed, and the value it stands over: a value that arrives from elsewhere replaces it.
  const unfinished = useContext(UnfinishedInput);
  const [draft, setDraft] = useState<Draft>(() => (draftKey && unfinished?.get(draftKey)) || null);
  const cursor = useContext(FieldFocus);
  const width = useViewportWidth();
  const layout = fillLayout(width);
  const type = normType(field.type);
  const inputHeight = compact && !layout.fixedChrome ? 40 : layout.inputMinHeight;
  const issue = !error ? fieldIssue(field, value) : null;
  const isCalculated = Boolean(field.calc) || type === 'auto' || field.read_only === true;
  const disabled = readOnly || locked || na === true || isCalculated;
  const showValue = value === null || value === undefined || value === '' ? '' : String(value);
  const typing = shownDraft(draft, focused, showValue);
  const halfTyped = !focused && typing !== null ? halfTypedKey(type, typing) : null;
  const shownError = error ?? (halfTyped ? t(halfTyped) : issue ? t(issue.key, issue.params ?? {}) : undefined);

  if (rollup?.locked) {
    // The report's own figure: on a sent report it stays as sent, while `rollup` holds what the weeks add up to today.
    const figure = showValue === '' ? '—' : displayNumber(field, type, showValue, i18n.language);
    const today = rollup.value === null ? null : String(Number(rollup.value));
    const moved = today !== null && showValue !== '' && Number(today) !== Number(showValue);
    return (
      <View style={styles.wrap}>
        <View accessible accessibilityLabel={`${label(field.label) || field.key}: ${figure}`} style={[fieldBox(theme, {}), styles.input, styles.readonly, { backgroundColor: theme.hover, borderColor: theme.border }, compact && styles.compact]}>
          <Text style={[styles.readonlyText, { color: theme.text }]}>{figure}</Text>
        </View>
        <Text style={[styles.lockHint, { color: theme.textSoft }]}>{t('p11.rollup.from_weekly', { n: rollup.weeks_final, m: rollup.weeks_expected })}</Text>
        {moved ? <Text style={[styles.lockHint, { color: theme.textSoft }]}>{t('p11.rollup.today', { value: displayNumber(field, type, today, i18n.language) })}</Text> : null}
        {replaced !== undefined ? <Text accessibilityRole="alert" style={[styles.lockHint, { color: theme.text }]}>{t('p11.rollup.replaced', { value: displayNumber(field, type, String(replaced), i18n.language) })}</Text> : null}
        {shownError ? <Text accessibilityRole="alert" style={[styles.error, { color: theme.danger }]}>{shownError}</Text> : null}
      </View>
    );
  }

  if (type === 'yes_no' || type === 'declaration') {
    const strVal = value === true || value === 'yes' || value === 'true' ? 'yes' : value === false || value === 'no' || value === 'false' ? 'no' : null;
    return (
      <View style={styles.wrap}>
        <SegmentedControl
          options={[
            { value: 'yes', label: type === 'declaration' ? t('forms.certify') : t('common.yes') },
            { value: 'no', label: t('common.no') },
          ]}
          value={strVal}
          disabled={disabled}
          minHeight={layout.inputMinHeight}
          onChange={(v) => onChange(v === 'yes')}
        />
        {naPill(field, na, onToggleNa, theme)}
        {shownError ? <Text accessibilityRole="alert" style={[styles.error, { color: theme.danger }]}>{shownError}</Text> : null}
      </View>
    );
  }

  if (type === 'attachment') {
    // Files upload via the preview screen (multipart endpoint) — the stored
    // value is the attachment id; show state here.
    return (
      <View style={styles.wrap}>
        <Text style={[styles.attachHint, { color: theme.textSoft }]}>
          {showValue ? t('forms.photo_attached') : t('forms.attach_hint')}
        </Text>
        {shownError ? <Text accessibilityRole="alert" style={[styles.error, { color: theme.danger }]}>{shownError}</Text> : null}
      </View>
    );
  }

  if (type === 'giver') {
    return (
      <View style={styles.wrap}>
        <GiverCell value={value} onChange={onChange} readOnly={readOnly || locked} label={label(field.label) || field.key} error={error} />
      </View>
    );
  }

  if (type === 'static_text') {
    return <Text style={[styles.staticText, { color: theme.textSoft }]}>{label(field.text) || label(field.label)}</Text>;
  }

  if (type === 'single_choice' || type === 'multi_choice' || type === 'checkbox_group') {
    const options = (field.options ?? []).map((o) => ({ value: o.value, label: label(o.label) }));
    const name = label(field.label) || field.key;
    const errorText = shownError ? <Text accessibilityRole="alert" style={[styles.error, { color: theme.danger }]}>{shownError}</Text> : null;
    if (readOnly || isCalculated) {
      const picked = Array.isArray(value) ? value.map(String) : showValue ? [showValue] : [];
      const text = picked.map((v) => options.find((o) => o.value === v)?.label ?? v).join(', ');
      return (
        <View style={styles.wrap}>
          <Text style={[styles.readonlyText, { color: theme.text }]}>{text || '—'}</Text>
        </View>
      );
    }
    if (type === 'checkbox_group') {
      const picked = Array.isArray(value) ? value.map(String) : [];
      return (
        <View style={styles.wrap} accessibilityRole="group" accessibilityLabel={name}>
          {options.map((o) => (
            <NeuCheckbox
              key={o.value}
              label={o.label}
              value={picked.includes(o.value)}
              disabled={disabled}
              onChange={() => {
                const next = orderedSelection(field.options, toggleOption(picked, o.value));
                onChange(next.length > 0 ? next : null);
              }}
            />
          ))}
          {naPill(field, na, onToggleNa, theme)}
          {errorText}
        </View>
      );
    }
    if (type === 'multi_choice') {
      const picked = Array.isArray(value) ? value.map(String) : [];
      return (
        <View style={styles.wrap}>
          <Combobox
            multiple
            hideLabel
            label={name}
            options={options}
            value={picked}
            disabled={disabled}
            error={shownError}
            onChange={(next) => onChange(next.length > 0 ? orderedSelection(field.options, next) : null)}
          />
          {naPill(field, na, onToggleNa, theme)}
        </View>
      );
    }
    if (choiceMode(field.options) === 'segmented') {
      return (
        <View style={styles.wrap}>
          <SegmentedControl options={options} value={showValue || null} disabled={disabled} accessibilityLabel={name} appearance="joined" minHeight={layout.inputMinHeight} onChange={(v) => onChange(v)} />
          {naPill(field, na, onToggleNa, theme)}
          {errorText}
        </View>
      );
    }
    return (
      <View style={styles.wrap}>
        <Combobox hideLabel label={name} options={options} value={showValue || null} disabled={disabled} clearable={!field.required} error={shownError} onChange={(v) => onChange(v)} />
        {naPill(field, na, onToggleNa, theme)}
      </View>
    );
  }

  if (type === 'rating' && !isCalculated && !readOnly) {
    const scale = ratingScale(field).map((n) => ({ value: String(n), label: String(n) }));
    return (
      <View style={styles.wrap}>
        <SegmentedControl options={scale} value={showValue || null} disabled={disabled} accessibilityLabel={label(field.label) || field.key} appearance={ratingMode(scale.length)} minHeight={layout.inputMinHeight} onChange={(v) => onChange(Number(v))} />
        {field.labels?.min || field.labels?.max ? (
          <View style={styles.endLabels}>
            <Text style={[styles.endLabel, { color: theme.textSoft }]}>{label(field.labels?.min)}</Text>
            <Text style={[styles.endLabel, { color: theme.textSoft, textAlign: 'right' }]}>{label(field.labels?.max)}</Text>
          </View>
        ) : null}
        {naPill(field, na, onToggleNa, theme)}
        {shownError ? <Text accessibilityRole="alert" style={[styles.error, { color: theme.danger }]}>{shownError}</Text> : null}
      </View>
    );
  }

  if (isCalculated || readOnly) {
    return (
      <View style={styles.wrap}>
        <View style={[fieldBox(theme, {}), styles.input, styles.readonly, { backgroundColor: theme.hover, borderColor: theme.border }, compact && styles.compact]}>
          <Text style={[styles.readonlyText, { color: theme.text }]}>
            {showValue === '' ? '—' : displayNumber(field, type, showValue, i18n.language)}
          </Text>
        </View>
        {hint ? <Text style={[styles.lockHint, { color: theme.textSoft }]}>{hint}</Text> : null}
        {locked && !field.seeded ? <Text style={[styles.lockHint, { color: theme.textSoft }]}>{t('forms.carried_forward')}</Text> : null}
      </View>
    );
  }

  return (
    <View style={styles.wrap}>
      <View style={styles.row}>
        <TextInput
          // Thousand separators while reading; the raw digits while editing. The stored value stays a plain number.
          value={typing !== null ? typing : NUMERIC.has(type) && !focused ? groupDigits(showValue, i18n.language) : showValue}
          editable={!disabled}
          onChangeText={(text) => {
            if (!HELD.has(type)) {
              onChange(text);
              return;
            }
            // The field shows what is typed; the form gets it once it is complete and valid.
            const shown = NUMERIC.has(type) ? numericText(type, text) : type === 'month' ? maskMonth(text) : text;
            if (shown === null) return;
            setDraft({ text: shown });
            const next = typedValue(type, shown);
            if (draftKey) {
              if (next === undefined) unfinished?.set(draftKey, { text: shown, over: showValue });
              else unfinished?.delete(draftKey);
            }
            if (next !== undefined) onChange(next);
          }}
          keyboardType={type === 'integer' ? 'number-pad' : NUMERIC.has(type) ? 'decimal-pad' : type === 'month' ? 'number-pad' : 'default'}
          inputMode={type === 'integer' ? 'numeric' : NUMERIC.has(type) ? 'decimal' : type === 'month' ? 'numeric' : undefined}
          maxLength={type === 'month' ? 7 : undefined}
          multiline={type === 'long_text'}
          placeholder={type === 'date' ? 'YYYY-MM-DD' : type === 'month' ? 'YYYY-MM' : ''}
          placeholderTextColor={theme.textSoft}
          accessibilityLabel={label(field.label) || field.key}
          onFocus={() => {
            setFocused(true);
            // The fill screen learns which field has the cursor: the call that follows only names it.
            if (cursor) {
              cursor(true);
              onChange(value);
            }
          }}
          onBlur={() => {
            setFocused(false);
            // Half-typed text stays in the field, with its error, until it is a value or is cleared.
            setDraft((d) => draftAfterBlur(type, d, showValue));
            cursor?.(false);
          }}
          style={[
            fieldBox(theme, { focused, error: !!shownError, disabled }),
            styles.input,
            { color: theme.text, minHeight: inputHeight, fontSize: layout.inputFontSize },
            compact && styles.compact,
            type === 'long_text' && styles.longText,
          ]}
        />
        {naPill(field, na, onToggleNa, theme)}
      </View>
      {locked ? <Text style={[styles.lockHint, { color: theme.textSoft }]}>{t('forms.read_only')}</Text> : null}
      {shownError ? <Text accessibilityRole="alert" style={[styles.error, { color: theme.danger }]}>{shownError}</Text> : null}
    </View>
  );
}

function naPill(field: FieldDef, na: boolean | undefined, onToggleNa: (() => void) | undefined, theme: Theme) {
  if (!field.na || !onToggleNa) return null;
  return (
    <Pressable
      accessibilityRole="button"
      onPress={onToggleNa}
      style={[styles.naPill, { borderColor: theme.borderStrong }, na && { backgroundColor: theme.accent, borderColor: theme.accent }]}
    >
      <Text style={[styles.naText, { color: theme.textSoft }, na && { color: theme.onAccent }]}>N/A</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  wrap: { marginBottom: 4 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  input: {
    minHeight: 44,
    flex: 1,
    // Web: a native <input> refuses to shrink below its intrinsic width
    // (flexbox min-width:auto), so inside narrow grid cells it overflowed and
    // neighbouring cells hit-tested on top of it — taps never reached the input.
    minWidth: 0,
    fontSize: FontSize.base,
    fontFamily: Fonts.body,
  },
  compact: { paddingHorizontal: 8 },
  longText: { minHeight: 88, textAlignVertical: 'top', paddingTop: 10 },
  readonly: { justifyContent: 'center' },
  staticText: { fontSize: FontSize.sm, fontFamily: Fonts.body, lineHeight: 20, paddingVertical: 4 },
  endLabels: { flexDirection: 'row', justifyContent: 'space-between', gap: 12, marginTop: 4 },
  endLabel: { flex: 1, fontSize: FontSize.xs, fontFamily: Fonts.body },
  readonlyText: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  error: { fontSize: FontSize.xs, marginTop: 4, fontFamily: Fonts.bodySemi },
  attachHint: { fontSize: FontSize.xs, fontStyle: 'italic', paddingVertical: 8, fontFamily: Fonts.body },
  lockHint: { fontSize: FontSize.xs, marginTop: 2, fontStyle: 'italic', fontFamily: Fonts.body },
  naPill: {
    minHeight: 44,
    paddingHorizontal: 12,
    borderRadius: Radius.pill,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  naText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
});
