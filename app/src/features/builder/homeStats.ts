/**
 * Home statistics of a form (D41, L149, API_CONTRACT.md "Builder"): which fields can be chosen, and the
 * rows that go to the server. A mirror of `MetricFields::of` on the server, which stays the judge:
 * numeric fields only, table columns only with a "sum" total, and never a field of a giving section (D2).
 */
import type { FormDefinition } from '../forms/types';
import { labelParts } from './labels';
import type { HomeKind, HomeStat, HomeTotal } from './api';

const NUMERIC = ['integer', 'decimal', 'percent', 'currency', 'calculated', 'rating'];
const TABLES = ['matrix', 'church_table', 'repeating_table'];
const SKIP_TYPES = ['heading', 'blank', 'static_text'];

export const HOME_KINDS: readonly HomeKind[] = ['kpi', 'line', 'bars_zone', 'bars_district', 'donut', 'ratio'];
export const HOME_TOTALS: readonly HomeTotal[] = ['sum', 'average', 'latest'];
export const MAX_HOME_STATS = 20;

export type HomeFieldOption = {
  /** `<section>.<field>` or `<section>.<column>`: the metric key; `<section>.<row>.<column>` for a matrix cell. */
  value: string;
  label: string;
  section: string;
  /** Why it cannot be chosen, or null. */
  blocked: 'no_total_row' | null;
  /** A matrix cell, which only a `ratio` may read. */
  cell?: boolean;
};

type Obj = Record<string, unknown>;
const list = (v: unknown): Obj[] => (Array.isArray(v) ? v.filter((x): x is Obj => typeof x === 'object' && x !== null) : []);

/** The metric fields a Home statistic may be built on: numeric, not in a giving section. */
export function homeFields(def: FormDefinition): HomeFieldOption[] {
  const out: HomeFieldOption[] = [];
  for (const raw of def.sections ?? []) {
    const section = raw as unknown as Obj;
    const key = section.key;
    if (typeof key !== 'string' || section.review_panel || section.layout === 'blocks' || section.personal_data === 'giving') continue;
    const table = TABLES.includes(String(section.layout));
    const items = table ? list(section.columns) : [...list(section.rows), ...list(section.fields), ...list(section.items)];
    const sectionName = labelParts(section.title).en || key;
    for (const item of items) {
      if (typeof item.key !== 'string' || SKIP_TYPES.includes(String(item.type))) continue;
      let type = typeof item.type === 'string' ? item.type : 'integer';
      if (item.calc && !NUMERIC.includes(type)) type = 'calculated';
      if (!NUMERIC.includes(type)) continue;
      out.push({
        value: `${key}.${item.key}`,
        label: labelParts(item.label).en || item.key,
        section: sectionName,
        blocked: table && item.total !== 'sum' ? 'no_total_row' : null,
      });
    }
  }
  return out;
}

/** The number cells of the matrices (L198): a `ratio` may divide two of them, e.g. invested over members of one club. */
export function homeCells(def: FormDefinition): HomeFieldOption[] {
  const out: HomeFieldOption[] = [];
  for (const [value, f] of statFields([def])) {
    if (f.read === 'cell' && f.numeric && !f.giving) out.push({ value, label: f.label, section: f.section, blocked: null, cell: true });
  }
  return out;
}

export type StatField = { read: 'scalar' | 'total' | 'cell' | null; numeric: boolean; giving: boolean; label: string; section: string };

/**
 * Every metric field and matrix cell of some definitions, newest first, as the server reads them (`HomeStats::fieldsFrom`):
 * the first definition that has a key describes it, and it is a giving field when any of them puts it in a giving section.
 */
export function statFields(definitions: readonly FormDefinition[]): Map<string, StatField> {
  const out = new Map<string, StatField>();
  for (const def of definitions) {
    const sections = (def.sections ?? []).map((s) => s as unknown as Obj);
    const giving = new Set(sections.filter((s) => s.personal_data === 'giving').map((s) => String(s.key)));
    const add = (key: string, section: string, field: Omit<StatField, 'giving'>) => {
      const seen = out.get(key);
      if (seen) seen.giving = seen.giving || giving.has(section);
      else out.set(key, { ...field, giving: giving.has(section) });
    };
    for (const section of sections) {
      const key = section.key;
      if (typeof key !== 'string' || section.review_panel || section.layout === 'blocks') continue;
      const table = TABLES.includes(String(section.layout));
      const items = table ? list(section.columns) : [...list(section.rows), ...list(section.fields), ...list(section.items)];
      const sectionName = labelParts(section.title).en || key;
      for (const item of items) {
        if (typeof item.key !== 'string' || SKIP_TYPES.includes(String(item.type))) continue;
        add(`${key}.${item.key}`, key, {
          read: table ? (item.total === 'sum' ? 'total' : null) : 'scalar',
          numeric: NUMERIC.includes(typeOf(item)),
          label: labelParts(item.label).en || item.key,
          section: sectionName,
        });
      }
      if (section.layout !== 'matrix') continue;
      for (const row of list(section.rows)) {
        if (typeof row.key !== 'string' || SKIP_TYPES.includes(String(row.type))) continue;
        for (const column of list(section.columns)) {
          if (typeof column.key !== 'string') continue;
          add(`${key}.${row.key}.${column.key}`, key, {
            read: 'cell',
            numeric: NUMERIC.includes(typeOf(column)),
            label: `${labelParts(row.label).en || row.key} — ${labelParts(column.label).en || column.key}`,
            section: sectionName,
          });
        }
      }
    }
  }
  return out;
}

function typeOf(item: Obj): string {
  const type = typeof item.type === 'string' ? item.type : 'integer';
  return item.calc && !NUMERIC.includes(type) ? 'calculated' : type;
}

export type StatRefusal = 'validation_failed' | 'unknown_field' | 'giving_not_allowed' | 'no_total_row';

/** Why the server refuses one key, or null (`HomeStats::refusal`). */
function refusal(fields: Map<string, StatField>, key: string, ratio: boolean): StatRefusal | null {
  const f = fields.get(key);
  if (!f || (f.read === 'cell' && !ratio)) return 'unknown_field';
  if (f.giving) return 'giving_not_allowed';
  if (!f.numeric) return 'unknown_field';
  return f.read === null ? 'no_total_row' : null;
}

/** A row the server would call malformed: a ratio needs a denominator and `sum`; no other kind has a denominator. */
function malformed(s: HomeStat): boolean {
  const d = s.denominator_key;
  if (s.kind === 'ratio' ? !d || d.length > 191 || s.total !== 'sum' : d !== undefined && d !== null) return true;
  return !s.field_key || s.field_key.length > 191 || !HOME_KINDS.includes(s.kind) || !HOME_TOTALS.includes(s.total)
    || !s.label.en || s.label.en.trim() === '' || s.label.en.length > 120 || (s.label.lg?.length ?? 0) > 120;
}

const identity = (s: HomeStat) => `${s.field_key}|${s.kind}|${s.kind === 'ratio' ? s.denominator_key : ''}`;

/**
 * The first statistic the server refuses, or null: the rules of `HomeStats::problem`, shared through
 * tests/home-stats-vectors.json. The numerator is checked before the denominator.
 */
export function statProblem(fields: Map<string, StatField>, stats: readonly HomeStat[]): { index: number; code: StatRefusal; field_key: string } | null {
  const seen = new Set<string>();
  for (let i = 0; i < stats.length; i++) {
    const s = stats[i];
    if (malformed(s)) return { index: i, code: 'validation_failed', field_key: s.field_key };
    const ratio = s.kind === 'ratio';
    for (const key of ratio ? [s.field_key, s.denominator_key as string] : [s.field_key]) {
      const code = refusal(fields, key, ratio);
      if (code) return { index: i, code, field_key: key };
    }
    if (seen.has(identity(s))) return { index: i, code: 'validation_failed', field_key: s.field_key };
    seen.add(identity(s));
  }
  return null;
}

/** A new row for a field, with the label of the field in both languages (the label is the field's by default). */
export function newHomeStat(def: FormDefinition, fieldKey: string, sort: number): HomeStat {
  const parts = fieldKey.split('.');
  const [sectionKey, itemKey] = parts;
  const section = (def.sections ?? []).find((s) => s.key === sectionKey) as unknown as Obj | undefined;
  const items = section ? [...list(section.rows), ...list(section.fields), ...list(section.items), ...list(section.columns)] : [];
  // A matrix cell takes the row's label, and starts as a ratio: no other kind can read a cell.
  const cell = parts.length === 3;
  const raw = items.find((i) => i.key === itemKey)?.label;
  const en = typeof raw === 'string' ? raw : typeof (raw as Obj | undefined)?.en === 'string' ? ((raw as Obj).en as string) : itemKey ?? fieldKey;
  const lg = typeof (raw as Obj | undefined)?.lg === 'string' ? ((raw as Obj).lg as string) : undefined;
  return { field_key: fieldKey, kind: cell ? 'ratio' : 'kpi', label: lg ? { en, lg } : { en }, total: 'sum', sort, active: true };
}

/** A row's kind changed: a ratio always sums, and only a ratio keeps a denominator. */
export function withKind(stat: HomeStat, kind: HomeKind): HomeStat {
  const { denominator_key, ...rest } = stat;
  return kind === 'ratio' ? { ...rest, kind, total: 'sum', denominator_key: denominator_key ?? null } : { ...rest, kind };
}

/** Rows as the server takes them: sorted, numbered from 1, an empty Luganda text and a stray denominator left out. */
export function normaliseStats(stats: readonly HomeStat[]): HomeStat[] {
  return [...stats]
    .sort((a, b) => a.sort - b.sort)
    .map(({ denominator_key, ...s }, i) => ({
      ...s,
      ...(s.kind === 'ratio' ? { denominator_key } : {}),
      sort: i + 1,
      label: s.label.lg && s.label.lg.trim() !== '' ? { en: s.label.en, lg: s.label.lg } : { en: s.label.en },
    }));
}

export type HomeProblemCode = 'unknown_field' | 'no_total_row' | 'missing_label' | 'too_many' | 'missing_denominator' | 'validation_failed';

/** The first problem the server would refuse, so the screen can say it before saving. */
export function homeStatProblem(
  stats: readonly HomeStat[],
  fields: readonly HomeFieldOption[],
  /** Field keys the server already holds: a field of an older published version is known to it though this screen only sees two versions. */
  trusted: readonly string[] = [],
): { index: number; code: HomeProblemCode } | null {
  if (stats.length > MAX_HOME_STATS) return { index: MAX_HOME_STATS, code: 'too_many' };
  const seen = new Set<string>();
  for (let i = 0; i < stats.length; i++) {
    const s = stats[i];
    const ratio = s.kind === 'ratio';
    for (const key of ratio ? [s.field_key, s.denominator_key] : [s.field_key]) {
      if (!key) return { index: i, code: 'missing_denominator' };
      const f = fields.find((x) => x.value === key);
      if ((!f && !trusted.includes(key)) || (f?.cell && !ratio)) return { index: i, code: 'unknown_field' };
      if (f?.blocked) return { index: i, code: f.blocked };
    }
    if (s.label.en.trim() === '') return { index: i, code: 'missing_label' };
    if (seen.has(identity(s))) return { index: i, code: 'validation_failed' };
    seen.add(identity(s));
  }
  return null;
}
