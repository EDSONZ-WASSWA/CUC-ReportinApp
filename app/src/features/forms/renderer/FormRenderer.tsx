import { useEffect, useState, type ReactNode } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import type { TFunction } from 'i18next';

import { FontSize, Radius } from '../../../constants/theme';
import { useConfig } from '../../../lib/ConfigProvider';
import { formatDateTime } from '../../../lib/format';
import { useTheme } from '../../../lib/theme';
import { useViewportWidth } from '../../../lib/viewport';
import { useTerms } from '../../../i18n/useTerms';
import { tableTotals } from '../calc';
import { Icon } from '../../../ui/Icon';
import { NeuButton } from '../../../ui/NeuButton';
import { groupDigits } from '../numberFormat';
import { senderPreview, withAutoValue, type AutoValues } from '../autoValues';
import { fillLayout } from '../fillLayout';
import { markKey } from '../markConflicts';
import { AnalysisButton } from '../../treasury/live/AnalysisButton';
import { hasWeeklyRow, shownStatus, summaryOf, weeklyFigures, type ChurchRowStatus, type ChurchStatus } from '../churchStatus';
import { isNewPath } from '../newFields';
import { isVisible, visibleItems } from '../visibility';
import { confirmationText, type Confirmations } from '../signOff';
import { sectionHeadingText } from '../sectionLabel';
import { holdBlankRow, rowId, spareFor } from '../rowId';
import { label, type Answers, type FieldDef, type FormDefinition, type RowDef, type SectionDef } from '../types';
import type { Replaced, Rollups } from '../rollups';
import { FieldControl } from './FieldControl';
import { useAuth } from '../../../lib/auth';
import { CashBookPhone } from '../../treasury/live/CashBookPhone';
import { useTreasuryForm } from '../../treasury/live/context';
import { DepositSlips } from '../../treasury/live/DepositSlips';
import { giverColumn, localColumnLabel, localSlot } from '../../treasury/live/model';
import { OfficialUse } from '../../treasury/live/Receipt';

export type RendererProps = {
  definition: FormDefinition;
  answers: Answers;
  onChange?: (path: string, value: unknown) => void;
  onRemoveRow?: (sectionKey: string, index: number) => void;
  onAddRow?: (sectionKey: string) => void;
  readOnly?: boolean; // paper mode — show values, no controls affordance beyond text
  carryLocks?: Record<string, boolean>; // _meta.carry dotted keys
  errors?: Record<string, string>;
  missing?: Set<string>;
  naFlags?: Record<string, boolean>; // field_key → flagged N/A (server contract: keyed by field key)
  onToggleNa?: (path: string, fieldKey: string) => void;
  onlySectionKey?: string; // phone stepper renders one section at a time
  churches?: { id: number; name: string }[]; // for blocks/church_table labelling fallback
  senderName?: string; // the signed-in user: previewed on an auto field the print fills with the sender (a draft has none yet)
  autoValues?: AutoValues; // L135: values the server fills in for read-only auto fields ("<section>.<field>")
  newFields?: ReadonlySet<string>; // D45: paths the form's new version added to this draft (marked "New")
  /** L174: the form-level entry mode ("Whole district / Church by church"); when set, the sections follow it and show no switch of their own. */
  entryMode?: 'district' | 'per_church';
  /** L186: the server's church status after a save, and the answer paths typed since (those rows use the local rule). */
  churchRows?: ChurchRowStatus[];
  pendingPaths?: () => string[];
  /** L307.4: the figures the weekly reports fill, and those that replaced another figure, by answer path. */
  rollups?: Rollups;
  replaced?: Replaced;
  confirmations?: Confirmations; // sign_off sections: who confirmed, from the submission (the server stores no answers for them)
};

/**
 * Definition-driven form renderer (spec 9.2–9.6, 9.9). In paper/readOnly mode every
 * control renders as read-only text — the Preview and report detail reuse this.
 */
export function FormRenderer(props: RendererProps) {
  const sections = (props.definition.sections ?? []).filter(
    (s) => !s.review_panel && (!props.onlySectionKey || s.key === props.onlySectionKey) && isVisible(s.visible_if, undefined, props.answers),
  );
  return (
    <View>
      {sections.map((section) => (
        <SectionRenderer key={section.key} section={section} {...props} />
      ))}
    </View>
  );
}

function SectionRenderer({ section, ...props }: RendererProps & { section: SectionDef }) {
  const { theme } = useTheme();
  const answers = props.answers[section.key];
  const set = (fieldKey: string, value: unknown) => props.onChange?.(`${section.key}.${fieldKey}`, value);

  return (
    <View style={styles.section}>
      <View style={styles.titleRow}>
        <Text style={[styles.sectionTitle, { color: theme.accent }]}>{sectionHeadingText(section)}</Text>
        {isNewPath(props.newFields, section.key) ? <NewMark /> : null}
      </View>
      {section.instructions ? <Text style={[styles.instructions, { color: theme.textSoft }]}>{label(section.instructions)}</Text> : null}
      {section.layout === 'blocks' ? (
        <BlocksSection section={section} blockAnswers={answers ?? {}} {...props} />
      ) : (
        <SectionBody section={section} data={answers} set={set} prefix={section.key} {...props} />
      )}
    </View>
  );
}

/** The sender's name previewed on an auto field the print fills with the sender (a draft has none yet). */
function senderHint(f: FieldDef, path: string, props: Pick<RendererProps, 'autoValues' | 'senderName'>, t: TFunction): string | undefined {
  const name = senderPreview(f, props.autoValues, path, props.senderName);
  return name ? t('forms.auto_sender_preview', { name }) : undefined;
}

/** A totals figure as the cells show it: grouped by thousands, a dash when empty. */
function totalShown(v: unknown, lang?: string): string {
  return v === null || v === undefined || v === '' ? '—' : groupDigits(String(v), lang);
}

/** D45: the small "New" pill beside something the form's new version added. */
function NewMark() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <View testID="new-mark" style={[styles.newMark, { backgroundColor: theme.infoBg, borderColor: theme.accent }]}>
      <Text style={[styles.newMarkText, { color: theme.accent }]}>{t('fill.new_mark')}</Text>
    </View>
  );
}

/** A column or row label, with the "New" word when the new version added it. */
function newLabel(text: string, isNew: boolean, t: TFunction): string {
  return isNew ? `${text} · ${t('fill.new_mark')}` : text;
}

/** Field label + control, shared by every layout. */
function Field({
  field,
  value,
  onChange,
  prefix,
  readOnly,
  locked,
  errors,
  missing,
  na,
  onToggleNa,
  compact,
  hint,
  isNew,
  rollups,
  replaced,
}: {
  field: FieldDef;
  value: unknown;
  onChange: (v: unknown) => void;
  prefix: string;
} & Pick<RendererProps, 'readOnly' | 'errors' | 'missing' | 'rollups' | 'replaced'> & {
  locked?: boolean;
  na?: boolean;
  onToggleNa?: () => void;
  compact?: boolean;
  hint?: string;
  isNew?: boolean;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { can } = useAuth();
  const treasury = useTreasuryForm();
  const fieldLabel = label(field.label);
  const required = field.required === true;
  const slips = field.type === 'attachment' && treasury?.submission.definition?.sign_off_requires?.includes(`attachment:${field.key}`);
  const isMissing = missing?.has(`${prefix}.${field.key}`) === true;
  return (
    <View style={[styles.field, isNew && [styles.newField, { borderLeftColor: theme.accent, backgroundColor: theme.infoBg }]]}>
      {fieldLabel && field.type !== 'static_text' ? (
        <View style={styles.titleRow}>
          <Text style={[styles.fieldLabel, { color: theme.text }]}>
            {(field.no ? `${field.no}. ` : '') + fieldLabel}
            {required ? <Text style={[styles.required, { color: theme.danger }]}> *</Text> : null}
          </Text>
          {isNew ? <NewMark /> : null}
        </View>
      ) : null}
      {slips && treasury ? (
        <DepositSlips submission={treasury.submission} fieldKey={field.key} mayFill={can('reports.fill.church')} />
      ) : (
        <FieldControl
          field={field}
          draftKey={`${prefix}.${field.key}`}
          value={value}
          onChange={onChange}
          readOnly={readOnly}
          locked={locked}
          na={na}
          onToggleNa={onToggleNa}
          error={errors?.[`${prefix}.${field.key}`] ?? (isMissing ? t('common.required') : undefined)}
          compact={compact}
          hint={hint}
          {...filled({ rollups, replaced }, `${prefix}.${field.key}`)}
        />
      )}
    </View>
  );
}

function SectionBody({
  section,
  data,
  set,
  prefix,
  ...props
}: { section: SectionDef; data: any; set: (k: string, v: unknown) => void; prefix: string } & RendererProps) {
  const { t } = useTranslation();
  const hintFor = (f: FieldDef, path: string) => senderHint(f, path, props, t);
  switch (section.layout) {
    case 'fields':
    case 'narrative':
    case 'declaration':
      return (
        <View>
          {visibleItems(section.fields ?? [], data, props.answers).map((f) => (
            <Field
              key={f.key}
              field={f}
              value={withAutoValue(data?.[f.key], props.autoValues, `${prefix}.${f.key}`)}
              onChange={(v) => set(f.key, v)}
              prefix={prefix}
              readOnly={props.readOnly}
              locked={isLocked(props, prefix, f.key)}
              errors={props.errors}
              missing={props.missing}
              rollups={props.rollups}
              replaced={props.replaced}
              na={props.naFlags?.[markKey(prefix, f.key)]}
              onToggleNa={props.onToggleNa ? () => props.onToggleNa!(`${prefix}.${f.key}`, markKey(prefix, f.key)) : undefined}
              hint={hintFor(f, `${prefix}.${f.key}`)}
              isNew={isNewPath(props.newFields, `${prefix}.${f.key}`)}
            />
          ))}
        </View>
      );

    case 'two_column_items': {
      const items = visibleItems(section.items ?? [], data, props.answers);
      const left = items.filter((i) => i.column !== 'right');
      const right = items.filter((i) => i.column === 'right');
      return (
        <View style={styles.twoCol}>
          {[left, right].map((col, idx) => (
            <View key={idx} style={styles.twoColCell}>
              {col.map((f) => (
                <Field
                  key={f.key}
                  field={f}
                  value={withAutoValue(data?.[f.key], props.autoValues, `${prefix}.${f.key}`)}
                  onChange={(v) => set(f.key, v)}
                  prefix={prefix}
                  readOnly={props.readOnly}
                  locked={isLocked(props, prefix, f.key)}
                  errors={props.errors}
                  missing={props.missing}
                  rollups={props.rollups}
                  replaced={props.replaced}
                  na={props.naFlags?.[markKey(prefix, f.key)]}
                  onToggleNa={props.onToggleNa ? () => props.onToggleNa!(`${prefix}.${f.key}`, markKey(prefix, f.key)) : undefined}
                  hint={hintFor(f, `${prefix}.${f.key}`)}
              isNew={isNewPath(props.newFields, `${prefix}.${f.key}`)}
                />
              ))}
            </View>
          ))}
        </View>
      );
    }

    case 'table':
      return (
        <View>
          {visibleItems(section.rows ?? [], data, props.answers).map((row, rowIdx) => {
            if (row.type === 'heading' || row.type === 'blank') {
              return row.type === 'heading' ? (
                <TableHeading key={row.key ?? `heading-${rowIdx}`} row={row} />
              ) : (
                <View key={row.key ?? `blank-${rowIdx}`} style={{ height: 10 }} />
              );
            }
            return (
              <TableRow key={row.key} row={row} data={data} set={set} prefix={prefix} section={section} {...props} />
            );
          })}
        </View>
      );

    case 'sign_off':
      return <SignOff section={section} confirmations={props.confirmations} />;

    case 'matrix':
      return <GridTable section={section} data={data} set={set} prefix={prefix} {...props} />;

    case 'church_table':
      return <ChurchTable section={section} data={data} prefix={prefix} {...props} />;

    case 'repeating_table':
      return <RepeatingTable section={section} data={data} prefix={prefix} {...props} />;

    default:
      return null;
  }
}

/**
 * sign_off: the digital confirmations that replace the paper's signature lines (D3). The server keeps
 * no answers for this section; who confirmed comes from the submission (`confirmations`).
 */
function SignOff({ section, confirmations }: { section: SectionDef; confirmations?: Confirmations }) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const { config } = useConfig();
  const treasury = useTreasuryForm();
  const timeZone = config.signed_in?.calendar.timezone;
  return (
    <View>
      {(section.entries ?? []).map((e) => (
        <View key={e.role} style={[styles.signRow, { borderColor: theme.border }]}>
          <Text style={[styles.fieldLabel, { color: theme.textSoft }]}>{label(e.label) || e.role}</Text>
          {e.role === 'conference_receipt' && treasury ? (
            <OfficialUse submission={treasury.submission} />
          ) : (
            <Text style={[styles.signValue, { color: theme.text }]}>
              {confirmationText(confirmations?.[e.role], (iso) => formatDateTime(iso, i18n.language, timeZone)) ?? t('forms.not_confirmed')}
            </Text>
          )}
        </View>
      ))}
    </View>
  );
}

/** Bold sub-heading row inside a table layout. */
function TableHeading({ row }: { row: RowDef }) {
  const { theme } = useTheme();
  return <Text style={[styles.rowHeading, { color: theme.accent }]}>{label(row.label)}</Text>;
}

/** One labelled control row inside a table layout. */
function TableRow({ row, data, set, prefix, section, ...props }: { row: RowDef; data: any; set: (k: string, v: unknown) => void; prefix: string; section: SectionDef } & RendererProps) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <View style={styles.tableRow}>
      <View style={styles.tableRowLabel}>
        <Text style={[styles.fieldLabel, { color: theme.text }]}>
          {(row.no ? `${row.no}. ` : '') + label(row.label)}
          {row.required ? <Text style={[styles.required, { color: theme.danger }]}> *</Text> : null}
        </Text>
        {isNewPath(props.newFields, `${prefix}.${row.key}`) ? <NewMark /> : null}
      </View>
      <View style={styles.tableRowControl}>
        <FieldControl
          field={row}
          value={withAutoValue(data?.[row.key], props.autoValues, `${prefix}.${row.key}`)}
          draftKey={`${prefix}.${row.key}`}
          onChange={(v) => set(row.key, v)}
          readOnly={props.readOnly}
          na={props.naFlags?.[markKey(prefix, row.key)]}
          onToggleNa={props.onToggleNa ? () => props.onToggleNa!(`${prefix}.${row.key}`, markKey(prefix, row.key)) : undefined}
          locked={isLocked(props, prefix, row.key)}
          error={props.errors?.[`${prefix}.${row.key}`] ?? (props.missing?.has(`${prefix}.${row.key}`) ? t('common.required') : undefined)}
          hint={senderHint(row, `${prefix}.${row.key}`, props, t)}
          {...filled(props, `${prefix}.${row.key}`)}
          compact
        />
      </View>
    </View>
  );
}

/** Below the tablet width a table is a card per row (as the church cards): every column shows, none is cut off. */
function usePhone(): boolean {
  return fillLayout(useViewportWidth()).fixedChrome;
}

/** One labelled control inside a phone card. */
function CardField({ column, children }: { column: FieldDef; children: ReactNode }) {
  const { theme } = useTheme();
  return (
    <View style={styles.cardField}>
      <Text style={[styles.cardLabel, { color: theme.textSoft }]}>{(column.no ? `${column.no}. ` : '') + label(column.label)}</Text>
      {children}
    </View>
  );
}

/** L307.4: what a control needs when the weekly reports fill its path. */
function filled(props: Pick<RendererProps, 'rollups' | 'replaced'>, path: string) {
  const rollup = props.rollups?.[path];
  return rollup ? { rollup, replaced: props.replaced?.[path] } : {};
}

function isLocked(props: RendererProps, prefix: string, key: string): boolean {
  return props.carryLocks?.[`${prefix}.${key}`] === true;
}

function cellLocked(props: RendererProps, sectionKey: string, rowKey: string, colKey: string, readOnlyCol?: boolean): boolean {
  return readOnlyCol === true || props.carryLocks?.[`${sectionKey}.${rowKey}.${colKey}`] === true;
}

/** matrix + fixed-row grid. */
function GridTable({ section, data, set, prefix, ...props }: { section: SectionDef; data: any; set: (k: string, v: unknown) => void; prefix: string } & RendererProps) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const headColor = theme.accent;
  // A column rule is decided once per table, not per row (contract; matches the server).
  const columns = visibleItems(section.columns ?? [], undefined, props.answers);
  const rows = section.rows ?? [];
  const totalsRow = data?._totals;
  const hasTotals = columns.some((c) => c.total === 'sum' || c.calc);

  const phone = usePhone();
  const cell = (rowKey: string, column: FieldDef) => (
    <FieldControl
      field={column}
      value={data?.[rowKey]?.[column.key]}
      draftKey={`${prefix}.${rowKey}.${column.key}`}
      onChange={(v) => props.onChange?.(`${prefix}.${rowKey}.${column.key}`, v)}
      readOnly={props.readOnly}
      locked={cellLocked(props, section.key, rowKey, column.key, column.read_only)}
      {...filled(props, `${prefix}.${rowKey}.${column.key}`)}
      error={props.errors?.[`${prefix}.${rowKey}.${column.key}`]}
      compact={!phone}
    />
  );

  if (phone) {
    return (
      <View>
        {visibleItems(rows, undefined, props.answers).map((row) => (
          <View key={row.key} style={[styles.card, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
            <Text style={[styles.cardTitle, { color: headColor }]}>{label(row.label)}</Text>
            {columns.map((c) => <CardField key={c.key} column={c}>{cell(row.key, c)}</CardField>)}
          </View>
        ))}
        {hasTotals && totalsRow ? (
          <View style={[styles.card, styles.totalCard, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
            <Text style={[styles.cardTitle, { color: headColor }]}>{label(section.totals_label) || t('forms.total')}</Text>
            {columns.map((c) => (
              <CardField key={c.key} column={c}>
                <Text style={[styles.totalValue, { color: headColor }]}>{totalShown(totalsRow[c.key], i18n.language)}</Text>
              </CardField>
            ))}
          </View>
        ) : null}
      </View>
    );
  }

  return (
    <ScrollView horizontal>
      <View>
        <View style={styles.gridRow}>
          <Text style={[styles.gridHead, styles.gridRowLabel, { color: headColor, borderBottomColor: theme.border }]}>{label(section.row_label_column) || ' '}</Text>
          {columns.map((c) => (
            <Text key={c.key} style={[styles.gridHead, { color: headColor, borderBottomColor: theme.border }]}>{newLabel(label(c.label), isNewPath(props.newFields, `${prefix}.${c.key}`), t)}</Text>
          ))}
        </View>
        {visibleItems(rows, undefined, props.answers).map((row) => (
          <View key={row.key} style={styles.gridRow}>
            <Text style={[styles.gridRowLabel, styles.gridCell, { color: theme.text }]}>{newLabel(label(row.label), isNewPath(props.newFields, `${prefix}.${row.key}`), t)}</Text>
            {columns.map((c) => (
              <View key={c.key} style={styles.gridCellWrap}>{cell(row.key, c)}</View>
            ))}
          </View>
        ))}
        {hasTotals && totalsRow ? (
          <View style={styles.gridRow}>
            <Text style={[styles.gridRowLabel, styles.gridCell, styles.totalText, { color: headColor, borderBottomColor: theme.border }]}>{label(section.totals_label) || t('forms.total')}</Text>
            {columns.map((c) => (
              <View key={c.key} style={styles.gridCellWrap}>
                <Text style={[styles.totalText, { color: headColor, borderBottomColor: theme.border }]}>{totalShown(totalsRow[c.key], i18n.language)}</Text>
              </View>
            ))}
          </View>
        ) : null}
      </View>
    </ScrollView>
  );
}

/** church_table: sticky church-name column, two-row grouped header, totals row.
 *  Entry can happen per district (the grid) or per church — one church's column
 *  set as a vertical form with next/previous navigation. Both modes write the
 *  same cell paths, so the choice is a pure entry aid and never affects data. */
function ChurchTable({ section, data, prefix, ...props }: { section: SectionDef; data: any; prefix: string } & RendererProps) {
  const { t, i18n } = useTranslation();
  const terms = useTerms();
  const { theme } = useTheme();
  const headColor = theme.accent;
  const columns = visibleItems(section.columns ?? [], undefined, props.answers);
  const groups = section.column_groups ?? [];
  const grouped = new Set(groups.flatMap((g) => g.columns));
  const rowKeys = Object.keys(data ?? {}).filter((k) => k !== '_totals' && k !== '_meta');
  const totalsRow = data?._totals;
  const phone = usePhone();
  // A phone starts one church at a time: the district grid is wider than the screen.
  // L174: one switch for the whole form (in the fill screen); a section has none of its own.
  const mode = props.entryMode ?? (phone && !props.readOnly ? 'per_church' : 'district');
  const [selectedRow, setSelectedRow] = useState<string | null>(null);

  if (section.card_layout) {
    const inputs = columns.filter((c) => !c.calc);
    const calcs = columns.filter((c) => c.calc);
    return (
      <View>
        {rowKeys.map((rowKey) => {
          const row = data[rowKey];
          const name = row?._church_name ?? rowKey.replace(/^church_/, 'Church ');
          return (
            <View key={rowKey} style={[styles.card, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
              <Text style={[styles.cardTitle, { color: theme.accent }]}>{name}</Text>
              <View style={styles.cardGrid}>
                {inputs.map((c) => (
                  <View key={c.key} style={styles.cardCell}>
                    <Text style={[styles.cardLabel, { color: theme.textSoft }]}>{label(c.label)}</Text>
                    <FieldControl
                      field={c}
                      value={row?.[c.key]}
                      draftKey={`${prefix}.${rowKey}.${c.key}`}
                      onChange={(v) => props.onChange?.(`${prefix}.${rowKey}.${c.key}`, v)}
                      readOnly={props.readOnly}
                      locked={cellLocked(props, section.key, rowKey, c.key, c.read_only || c.carry_forward)}
                      {...filled(props, `${prefix}.${rowKey}.${c.key}`)}
                      error={props.errors?.[`${prefix}.${rowKey}.${c.key}`]}
                      compact
                    />
                  </View>
                ))}
              </View>
              {calcs.map((c) => (
                <View key={c.key} style={styles.cardCalc}>
                  <Text style={[styles.cardLabel, { color: theme.textSoft }]}>{label(c.label)}</Text>
                  <FieldControl
                    field={c}
                    value={row?.[c.key]}
                    draftKey={`${prefix}.${rowKey}.${c.key}`}
                    onChange={(v) => props.onChange?.(`${prefix}.${rowKey}.${c.key}`, v)}
                    readOnly={props.readOnly}
                    locked={cellLocked(props, section.key, rowKey, c.key, c.read_only || c.carry_forward)}
                    {...filled(props, `${prefix}.${rowKey}.${c.key}`)}
                    error={props.errors?.[`${prefix}.${rowKey}.${c.key}`]}
                  />
                </View>
              ))}
            </View>
          );
        })}
        {totalsRow ? (
          <View style={[styles.card, styles.totalCard, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
            <Text style={[styles.cardTitle, { color: theme.accent }]}>
              {label(section.totals_label) || t('forms.total')}
            </Text>
            <View style={styles.cardGrid}>
              {columns.map((c) => {
                const v = totalsRow[c.key];
                const shown = typeof v === 'number' ? v.toLocaleString('en-US', { maximumFractionDigits: 0 }) : v == null || v === '' ? '—' : String(v);
                return (
                  <View key={c.key} style={styles.cardCell}>
                    <Text style={[styles.cardLabel, { color: theme.textSoft }]}>{label(c.label)}</Text>
                    <Text style={[styles.totalValue, { color: theme.accent }]}>{shown}</Text>
                  </View>
                );
              })}
            </View>
          </View>
        ) : null}
      </View>
    );
  }

  const churchName = (rowKey: string) => data?.[rowKey]?._church_name ?? rowKey.replace(/^church_/, 'Church ');
  // L174: church by church shows the list of churches with a status each, then one church at a time.
  const activeRow = selectedRow && rowKeys.includes(selectedRow) ? selectedRow : null;
  const activeIdx = activeRow ? rowKeys.indexOf(activeRow) : -1;
  const statuses = Object.fromEntries(rowKeys.map((rk) => [rk, shownStatus(
    data?.[rk], columns, rk, props.churchRows, (props.pendingPaths?.() ?? []).some((p) => p.startsWith(`${prefix}.${rk}.`) || p === `${prefix}.${rk}`),
  )])) as Record<string, ChurchStatus>;
  // L316.3.1: a church whose figures come from its weekly reports says so, not "Not started".
  const weeklyOf = (rk: string) => weeklyFigures(rk, statuses[rk], props.churchRows);
  const summary = summaryOf(rowKeys.map((rk) => statuses[rk]), rowKeys.map((rk) => !!weeklyOf(rk)));
  const activeWeeks = activeRow ? weeklyOf(activeRow) : null;
  const weeksText = (w: { confirmed: number; expected: number }) => t('forms.weeks_confirmed', w);

  const grid = (
    <ScrollView horizontal>
      <View>
        {groups.length > 0 ? (
          <View style={styles.gridRow}>
            <View style={styles.gridRowLabel} />
            {groups.map((g, i) => (
              <Text key={i} style={[styles.gridHead, { width: g.columns.filter((k) => columns.some((c) => c.key === k)).length * 110, textAlign: 'center', color: headColor, borderBottomColor: theme.border }]}>
                {label(g.label)}
              </Text>
            ))}
            {columns.filter((c) => !grouped.has(c.key)).map((c) => (
              <Text key={c.key} style={styles.gridHead} />
            ))}
          </View>
        ) : null}
        <View style={styles.gridRow}>
          <Text style={[styles.gridHead, styles.gridRowLabel, { color: headColor, borderBottomColor: theme.border }]}>{terms.level('church')}</Text>
          {columns.map((c) => (
            <Text key={c.key} style={[styles.gridHead, { color: headColor, borderBottomColor: theme.border }]}>{newLabel(label(c.label), isNewPath(props.newFields, `${prefix}.${c.key}`), t)}</Text>
          ))}
        </View>
        {rowKeys.map((rowKey) => {
          const row = data[rowKey];
          const name = row?._church_name ?? rowKey.replace(/^church_/, 'Church ');
          return (
            <View key={rowKey} style={styles.gridRow}>
              <Text style={[styles.gridRowLabel, styles.gridCell, { color: theme.text }]} numberOfLines={1}>{name}</Text>
              {columns.map((c) => (
                <View key={c.key} style={styles.gridCellWrap}>
                  <FieldControl
                    field={c}
                    value={row?.[c.key]}
                    draftKey={`${prefix}.${rowKey}.${c.key}`}
                    onChange={(v) => props.onChange?.(`${prefix}.${rowKey}.${c.key}`, v)}
                    readOnly={props.readOnly}
                    locked={cellLocked(props, section.key, rowKey, c.key, c.read_only || c.carry_forward)}
                    {...filled(props, `${prefix}.${rowKey}.${c.key}`)}
                    error={props.errors?.[`${prefix}.${rowKey}.${c.key}`]}
                    compact
                  />
                </View>
              ))}
            </View>
          );
        })}
        {totalsRow ? (
          <View style={styles.gridRow}>
            <Text style={[styles.gridRowLabel, styles.gridCell, styles.totalText, { color: headColor, borderBottomColor: theme.border }]}>{label(section.totals_label) || t('forms.total')}</Text>
            {columns.map((c) => (
              <View key={c.key} style={styles.gridCellWrap}>
                <Text style={[styles.totalText, { color: headColor, borderBottomColor: theme.border }]}>{totalShown(totalsRow[c.key], i18n.language)}</Text>
              </View>
            ))}
          </View>
        ) : null}
      </View>
    </ScrollView>
  );

  const perChurch = activeRow ? (
    <View>
      <Pressable accessibilityRole="button" onPress={() => setSelectedRow(null)} style={styles.backToList}>
        <Text style={[styles.backToListText, { color: theme.link }]}>‹ {t('forms.all_churches')}</Text>
      </Pressable>
      <View style={styles.churchHead}>
        <Text style={[styles.churchTitle, { color: theme.text }]} numberOfLines={2}>{churchName(activeRow)}</Text>
        <StatusPill status={activeWeeks ? 'from_weekly' : statuses[activeRow]} />
      </View>
      {activeWeeks ? <Text style={[styles.churchCount, { color: theme.textSoft }]}>{weeksText(activeWeeks)}</Text> : null}
      <Text style={[styles.churchCount, { color: theme.textSoft }]}>
        {t('forms.church_n_of_m', { index: activeIdx + 1, total: rowKeys.length })}
      </Text>
      {columns.map((c) => {
        const cellPath = `${prefix}.${activeRow}.${c.key}`;
        return (
          <View key={c.key} style={styles.field}>
            <Text style={[styles.fieldLabel, { color: theme.text }]}>
              {(c.no ? `${c.no}. ` : '') + label(c.label)}
              {c.required ? <Text style={[styles.required, { color: theme.danger }]}> *</Text> : null}
            </Text>
            <FieldControl
              field={c}
              value={data?.[activeRow]?.[c.key]}
              draftKey={cellPath}
              onChange={(v) => props.onChange?.(cellPath, v)}
              readOnly={props.readOnly}
              locked={cellLocked(props, section.key, activeRow, c.key, c.read_only || c.carry_forward)}
              {...filled(props, `${prefix}.${activeRow}.${c.key}`)}
              error={props.errors?.[cellPath] ?? (props.missing?.has(cellPath) ? t('common.required') : undefined)}
            />
          </View>
        );
      })}
      {!props.readOnly ? (
        <View style={styles.churchNav}>
          <View style={{ flex: 1 }}>
            {activeIdx > 0 ? (
              <NeuButton title={`← ${churchName(rowKeys[activeIdx - 1])}`} variant="secondary" onPress={() => setSelectedRow(rowKeys[activeIdx - 1])} />
            ) : null}
          </View>
          {activeIdx < rowKeys.length - 1 ? (
            <View style={{ flex: 1 }}>
              <NeuButton title={`${t('common.next')}: ${churchName(rowKeys[activeIdx + 1])} →`} onPress={() => setSelectedRow(rowKeys[activeIdx + 1])} />
            </View>
          ) : null}
        </View>
      ) : null}
    </View>
  ) : (
    <View>
      <Text style={[styles.churchSummary, { color: theme.textSoft }]}>
        {t('forms.churches_filled', { filled: summary.filled, total: summary.total, count: summary.total })}
      </Text>
      {rowKeys.map((rk) => {
        const weeks = weeklyOf(rk);
        const status = weeks ? 'from_weekly' : statuses[rk];
        return (
          <Pressable
            key={rk}
            accessibilityRole="button"
            accessibilityLabel={`${churchName(rk)}: ${t(`forms.church_status_${status}`)}${weeks ? `, ${weeksText(weeks)}` : ''}`}
            onPress={() => setSelectedRow(rk)}
            style={({ pressed }) => [styles.churchRow, { borderColor: theme.border, backgroundColor: pressed ? theme.hover : theme.surface1 }]}
          >
            <View style={styles.churchRowName}>
              <Text style={[styles.churchRowText, { color: theme.text }]} numberOfLines={2}>{churchName(rk)}</Text>
              {weeks ? <Text style={[styles.churchRowWeeks, { color: theme.textSoft }]}>{weeksText(weeks)}</Text> : null}
            </View>
            <StatusPill status={status} />
            <Icon name="chevron-right" size={18} color={theme.textSoft} />
          </Pressable>
        );
      })}
      {hasWeeklyRow(props.churchRows) ? <AnalysisButton /> : null}
    </View>
  );

  return (
    <View>
      {mode === 'per_church' && !props.readOnly ? perChurch : grid}
    </View>
  );
}

/** A church's status: a word and a mark, never colour alone (L174). */
function StatusPill({ status }: { status: ChurchStatus | 'from_weekly' }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const tint = status === 'filled' || status === 'from_weekly' ? theme.report.pillGood : status === 'started' ? theme.report.pillWarn : status === 'needs_correction' ? theme.report.pillBad : { bg: theme.hover, fg: theme.textSoft };
  return (
    <View style={[styles.statusPill, { backgroundColor: tint.bg }]}>
      {status === 'filled' || status === 'from_weekly' ? <Icon name="check" size={13} color={tint.fg} /> : null}
      {status === 'needs_correction' ? <Icon name="alert" size={13} color={tint.fg} /> : null}
      <Text style={[styles.statusPillText, { color: tint.fg }]}>{t(`forms.church_status_${status}`)}</Text>
    </View>
  );
}

/** repeating_table: stored rows + add/remove; printed_rows are the paper's blank rows. */
function RepeatingTable({ section, data, prefix, ...props }: { section: SectionDef; data: unknown; prefix: string } & RendererProps) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const headColor = theme.accent;
  const treasury = useTreasuryForm();
  const rows: any[] = Array.isArray(data) ? data : [];
  const book = giverColumn(section) !== undefined;
  // A church's own local columns show their approved names; one with no fund and no amount is left out on screen.
  const columns = visibleItems(section.columns ?? [], undefined, props.answers)
    .filter((c) => !book || localSlot(c.key) === null || treasury?.funds?.some((f) => f.slot === localSlot(c.key) && f.status === 'approved') || rows.some((r) => r?.[c.key] != null && r[c.key] !== ''))
    .map((c) => (book ? localColumnLabel(c, treasury?.funds) : c))
    .map((c) => (section.seed_rows_from && c.read_only ? { ...c, seeded: true } : c));
  const printed = book ? 0 : section.printed_rows ?? 0;
  const shown = Math.max(rows.length, Math.min(printed, 1)); // at least one editable row
  // The printed blank row has its id before anything is typed in it, so its inputs stay when it becomes a row (L336).
  const [kept, setSpare] = useState(rowId);
  const spare = spareFor(kept, rows);
  if (spare !== kept) setSpare(spare);
  useEffect(() => holdBlankRow(spare), [spare]);
  const list = rows.length >= shown ? rows : [{ _row: spare }];
  /** The path of a cell: its row by id (L337), the printed blank row by the id it will have. */
  const cellPath = (i: number, key: string) => `${prefix}.${list[i]?._row ? `~${list[i]._row}` : i}.${key}`;
  const phone = usePhone();
  // L335: a row keeps its own inputs when rows above it come and go.
  const rowKey = (row: any, i: number) => row?._row ?? i;
  // L326.2: added up from the rows on the screen, so it follows each figure typed.
  const totals = tableTotals(section, rows);
  // L330.3: a totalled column with no figure keeps its place, blank.
  const totalled = columns.filter((c) => c.total === 'sum');
  const totalsLabel = label(section.totals_label) || t('forms.total');
  const totalsCard = totalled.length > 0 ? (
    <View testID="table-totals" style={[styles.card, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
      <Text style={[styles.cardTitle, { color: headColor }]}>{totalsLabel}</Text>
      {totalled.map((c) => (
        <View key={c.key} style={styles.totalLine}>
          <Text style={[styles.totalName, { color: theme.text }]}>{label(c.label)}</Text>
          <Text style={[styles.totalText, styles.totalFigure, { color: theme.text }]}>{totalShown(totals[c.key], i18n.language)}</Text>
        </View>
      ))}
    </View>
  ) : null;

  if (phone && book) {
    return (
      <CashBookPhone
        section={section}
        rows={rows}
        readOnly={props.readOnly}
        errors={props.errors}
        footer={totalsCard}
        onChange={(path, value) => props.onChange?.(path, value)}
        onAddRow={() => props.onAddRow?.(section.key)}
        onRemoveRow={(i) => props.onRemoveRow?.(section.key, i)}
      />
    );
  }

  if (phone) {
    return (
      <View>
        {list.map((row, i) => (
          <View key={rowKey(row, i)} style={[styles.card, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
            <View style={styles.cardHead}>
              <Text style={[styles.cardTitle, styles.cardHeadTitle, { color: headColor }]}>{t('forms.row_card', { n: i + 1 })}</Text>
              {!props.readOnly ? (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={`${t('forms.remove_row')} ${i + 1}`}
                  onPress={() => props.onRemoveRow?.(section.key, i)}
                  style={styles.removeRow}
                >
                  <Text style={[styles.removeRowText, { color: theme.danger }]}>×</Text>
                </Pressable>
              ) : null}
            </View>
            {columns.map((c) => (
              <CardField key={c.key} column={c}>
                <FieldControl
                  field={c}
                  value={row?.[c.key]}
                  draftKey={cellPath(i, c.key)}
                  onChange={(v) => props.onChange?.(cellPath(i, c.key), v)}
                  readOnly={props.readOnly}
                  locked={c.read_only || cellLocked(props, section.key, String(i), c.key)}
                  error={props.errors?.[`${prefix}.${i}.${c.key}`]}
                />
              </CardField>
            ))}
          </View>
        ))}
        {totalsCard}
        {!props.readOnly ? <NeuButton title={t('forms.add_row')} variant="secondary" onPress={() => props.onAddRow?.(section.key)} /> : null}
        {printed > 0 ? <Text style={[styles.printedNote, { color: theme.textSoft }]}>{t('forms.printed_rows', { count: printed })}</Text> : null}
      </View>
    );
  }

  return (
    <View>
      <ScrollView horizontal>
        <View>
          <View style={styles.gridRow}>
            <Text style={[styles.gridHead, { width: 40, color: headColor, borderBottomColor: theme.border }]}>{t('forms.col_no')}</Text>
            {columns.map((c) => (
              <Text key={c.key} style={[styles.gridHead, c.type === 'giver' && styles.giverCell, { color: headColor, borderBottomColor: theme.border }]}>{newLabel(label(c.label), isNewPath(props.newFields, `${prefix}.${c.key}`), t)}</Text>
            ))}
            {!props.readOnly ? <View style={{ width: 44 }} /> : null}
          </View>
          {list.map((row, i) => (
            <View key={rowKey(row, i)} style={styles.gridRow}>
              <Text style={[styles.gridCell, { width: 40, color: theme.text }]}>{i + 1}</Text>
              {columns.map((c) => (
                <View key={c.key} style={[styles.gridCellWrap, c.type === 'giver' && styles.giverCell]}>
                  <FieldControl
                    field={c}
                    value={row?.[c.key]}
                    draftKey={cellPath(i, c.key)}
                    onChange={(v) => props.onChange?.(cellPath(i, c.key), v)}
                    readOnly={props.readOnly}
                    locked={c.read_only || cellLocked(props, section.key, String(i), c.key)}
                    error={props.errors?.[`${prefix}.${i}.${c.key}`]}
                    compact
                  />
                </View>
              ))}
              {!props.readOnly ? (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={`${t('forms.remove_row')} ${i + 1}`}
                  onPress={() => props.onRemoveRow?.(section.key, i)}
                  style={styles.removeRow}
                >
                  <Text style={[styles.removeRowText, { color: theme.danger }]}>×</Text>
                </Pressable>
              ) : null}
            </View>
          ))}
          {totalled.length > 0 ? (
            <View testID="table-totals" style={styles.gridRow}>
              <View style={{ width: 40 }} />
              {columns.map((c, i) => (
                <View key={c.key} style={[styles.gridCellWrap, c.type === 'giver' && styles.giverCell]}>
                  <Text style={[styles.totalText, { color: headColor, borderBottomColor: theme.border }]}>
                    {c.total === 'sum' ? totalShown(totals[c.key], i18n.language) : i === 0 ? totalsLabel : ''}
                  </Text>
                </View>
              ))}
              {!props.readOnly ? <View style={{ width: 44 }} /> : null}
            </View>
          ) : null}
        </View>
      </ScrollView>
      {!props.readOnly ? (
        <NeuButton title={t('forms.add_row')} variant="secondary" onPress={() => props.onAddRow?.(section.key)} />
      ) : null}
      {printed > 0 ? <Text style={[styles.printedNote, { color: theme.textSoft }]}>{t('forms.printed_rows', { count: printed })}</Text> : null}
    </View>
  );
}

/** blocks: per-church blocks vs one district block, with the scope-switch radio pair. */
function BlocksSection({ section, blockAnswers, ...props }: { section: SectionDef; blockAnswers: Record<string, any> } & RendererProps) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const scope: 'per_church' | 'district' = props.entryMode ?? props.answers?._meta?.scope ?? 'district';
  const blockKeys = Object.keys(blockAnswers).filter((k) => k !== '_district' && !k.startsWith('_'));
  const hasKeptOtherMode = scope === 'district' ? blockKeys.length > 0 : Boolean(blockAnswers._district);

  return (
    <View>
      {hasKeptOtherMode ? (
        <Text style={[styles.switchWarn, { color: theme.warnText }]}>{t('forms.scope_warn')}</Text>
      ) : null}
      {scope === 'district' ? (
        <BlockBody section={section} block={blockAnswers._district ?? {}} prefix={`${section.key}._district`} {...props} />
      ) : (
        blockKeys.map((blockKey) => {
          const block = blockAnswers[blockKey] ?? {};
          const name = block._church_name ?? blockKey.replace(/^church_/, 'Church ');
          return (
            <View key={blockKey} style={[styles.blockCard, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
              <Text style={[styles.blockTitle, { color: theme.accent }]}>{name}</Text>
              <BlockBody section={section} block={block} prefix={`${section.key}.${blockKey}`} {...props} />
            </View>
          );
        })
      )}
    </View>
  );
}

function BlockBody({ section, block, prefix, ...props }: { section: SectionDef; block: Record<string, any>; prefix: string } & RendererProps) {
  const { theme } = useTheme();
  return (
    <View>
      {visibleItems(section.block_sections ?? [], undefined, block).map((inner) => (
        <View key={inner.key} style={{ marginTop: 10 }}>
          <Text style={[styles.blockSectionTitle, { color: theme.accent }]}>{sectionHeadingText(inner)}</Text>
          <SectionBody
            section={inner}
            data={block[inner.key]}
            set={(k, v) => props.onChange?.(`${prefix}.${inner.key}.${k}`, v)}
            prefix={`${prefix}.${inner.key}`}
            {...props}
            answers={block}
          />
        </View>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { marginBottom: 28 },
  sectionTitle: { fontSize: FontSize.lg, fontWeight: '800', marginBottom: 4 },
  instructions: { fontSize: FontSize.xs, marginBottom: 10, fontStyle: 'italic' },
  field: { marginBottom: 10 },
  titleRow: { flexDirection: 'row', alignItems: 'center', gap: 8, flexWrap: 'wrap' },
  newMark: { borderWidth: 1, borderRadius: 999, paddingHorizontal: 8, paddingVertical: 1, marginBottom: 4 },
  newMarkText: { fontSize: FontSize.xs, fontWeight: '700' },
  newField: { borderLeftWidth: 3, paddingLeft: 10, paddingVertical: 6, borderRadius: Radius.control },
  fieldLabel: { fontSize: FontSize.sm, fontWeight: '600', marginBottom: 4 },
  required: { },
  twoCol: { flexDirection: 'row', gap: 16, flexWrap: 'wrap' },
  twoColCell: { flex: 1, minWidth: 260 },
  signRow: { borderBottomWidth: 1, paddingVertical: 8, marginBottom: 4 },
  signValue: { fontSize: FontSize.sm, fontWeight: '600' },
  rowHeading: { fontSize: FontSize.base, fontWeight: '700', marginTop: 8, marginBottom: 4 },
  tableRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, marginBottom: 8 },
  tableRowLabel: { flex: 1, paddingTop: 10 },
  tableRowControl: { width: 200 },
  gridRow: { flexDirection: 'row', alignItems: 'flex-start' },
  gridHead: {
    width: 110,
    fontSize: FontSize.xs,
    fontWeight: '700',
    padding: 6,
    borderBottomWidth: 1,
    borderBottomColor: 'transparent',
  },
  gridRowLabel: { width: 180, paddingTop: 12 },
  gridCell: { fontSize: FontSize.sm, padding: 6, paddingLeft: 0 },
  gridCellWrap: { width: 110, padding: 2 },
  totalText: { fontWeight: '800', fontSize: FontSize.sm, padding: 6 },
  totalLine: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
  totalName: { flex: 1, fontSize: FontSize.sm },
  totalFigure: { fontVariant: ['tabular-nums'] },
  giverCell: { width: 220 },
  removeRow: {
    width: 44,
    minHeight: 44,
    alignItems: 'center',
    justifyContent: 'center',
  },
  removeRowText: { fontSize: 22, fontWeight: '700' },
  printedNote: { fontSize: FontSize.xs, fontStyle: 'italic' },
  scopeSwitch: { marginBottom: 12 },
  backToList: { minHeight: 44, justifyContent: 'center' },
  backToListText: { fontSize: FontSize.sm, fontWeight: '600' },
  churchHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10, marginBottom: 4 },
  churchTitle: { flex: 1, fontSize: FontSize.lg, fontWeight: '700' },
  churchSummary: { fontSize: FontSize.sm, marginBottom: 10 },
  churchRow: { minHeight: 56, flexDirection: 'row', alignItems: 'center', gap: 10, borderWidth: 1, borderRadius: Radius.control, paddingHorizontal: 14, paddingVertical: 8, marginBottom: 8 },
  churchRowName: { flex: 1 },
  churchRowText: { fontSize: FontSize.base, fontWeight: '600' },
  churchRowWeeks: { fontSize: FontSize.xs, marginTop: 2 },
  statusPill: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 10, paddingVertical: 4, borderRadius: Radius.pill },
  statusPillText: { fontSize: FontSize.xs, fontWeight: '600' },
  churchCount: { fontSize: FontSize.xs, marginTop: -6, marginBottom: 10 },
  churchNav: { flexDirection: 'row', gap: 10, marginTop: 8 },
  switchWarn: {
    marginTop: 8,
    fontSize: FontSize.xs,
    fontStyle: 'italic',
  },
  blockCard: {
    marginTop: 14,
    borderWidth: 1,
    borderRadius: Radius.card,
    padding: 14,
  },
  blockTitle: { fontSize: FontSize.base, fontWeight: '800', },
  blockSectionTitle: { fontSize: FontSize.sm, fontWeight: '800', textTransform: 'uppercase' },
  card: {
    marginBottom: 14,
    borderWidth: 1,
    borderRadius: Radius.card,
    padding: 14,
  },
  totalCard: { marginTop: 4 },
  cardTitle: { fontSize: FontSize.base, fontWeight: '800', marginBottom: 10 },
  cardGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  cardCell: { flexBasis: '47%', flexGrow: 1, minWidth: 140 },
  cardCalc: { marginTop: 10 },
  cardField: { marginBottom: 10 },
  cardHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  cardHeadTitle: { flex: 1, marginBottom: 6 },
  cardLabel: { fontSize: FontSize.xs, fontWeight: '600', marginBottom: 4 },
  totalValue: { fontSize: FontSize.sm, fontWeight: '700', paddingVertical: 8 },
});
