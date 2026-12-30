/**
 * Client-side recalculation for instant feedback (spec: live calc). The server's
 * recalculated answers returned by save are authoritative — these results are only
 * what the user sees between keystrokes.
 */
import { createArrayContext, evaluateString, type FormulaContext } from '../../lib/formula/evaluator';
import type { Answers, SectionDef } from './types';
import { hiddenItems, type HiddenItems } from './visibility';

type Host = {
  prev?: Record<string, unknown>;
  churchCounts?: Record<string, number>;
  statsMetrics?: Record<string, unknown>;
  monthlySums?: Record<string, unknown>;
  /** Hidden items (L122): they read as blank in every calculation; their stored values are kept (D45). */
  hidden?: HiddenItems | null;
  /** L331: what the formulas search, set by `recalculate`: the whole form's answers and its tables. */
  form?: Form;
};

type Form = {
  answers: Record<string, unknown>;
  /** The keys of the repeating tables, matrices and church tables: a plain name never reads one (L329). */
  tables: Set<string>;
  /** The tables inside each `blocks` section, by its key (L330.5). */
  blocks: Map<string, Set<string>>;
};

const TABLE_LAYOUTS = ['repeating_table', 'matrix', 'church_table'];

function formOf(sections: readonly SectionDef[], answers: Record<string, unknown>): Form {
  const tables = (list: readonly SectionDef[]) => new Set(list.filter((s) => TABLE_LAYOUTS.includes(s.layout)).map((s) => s.key));
  const blocks = sections.filter((s) => s.layout === 'blocks').map((s) => [s.key, tables(s.block_sections ?? [])] as const);
  return { answers, tables: tables(sections), blocks: new Map(blocks) };
}

const isMap = (v: unknown): v is Record<string, unknown> => v !== null && typeof v === 'object' && !Array.isArray(v);

/** A giver cell reads as the giver id, or null for loose, masked or anonymised (L302.5, L323). */
function cell(v: unknown): unknown {
  if (!isMap(v) || (!('giver_id' in v) && v.loose == null && v.masked == null && v.anonymised == null)) return v;
  return v.giver_id != null && !Number.isNaN(Number(v.giver_id)) ? Number(v.giver_id) : null;
}

/**
 * The server's field search (SubmissionContext::findScalar): a plain value or a list of ticked values with this key,
 * here or in any section that is not a table. A hidden field reads as blank (L122). `section` names the object searched,
 * `at` is null at the top of the form.
 */
function findField(at: Record<string, unknown>, key: string, form: Form, hidden: HiddenItems | null | undefined, section: string | null, skip: Set<string>): unknown {
  const top = section === null;
  if (Object.prototype.hasOwnProperty.call(at, key) && !skip.has(key)) {
    const v = at[key];
    if (v === null || typeof v !== 'object' || (Array.isArray(v) && v.every((x) => x === null || typeof x !== 'object'))) {
      return !top && hidden?.fields.has(`${section}.${key}`) ? null : v;
    }
  }
  for (const [k, v] of Object.entries(at)) {
    if (!isMap(v) || '_totals' in v || skip.has(k) || (top && hidden?.sections.has(k))) continue;
    const inBlocks = top ? form.blocks.get(k) : undefined;
    const found = inBlocks
      ? Object.values(v).map((b) => (isMap(b) ? findField(b, key, form, null, k, inBlocks) : null)).find((x) => x !== null && x !== undefined)
      : findField(v, key, form, hidden, top ? k : section, new Set());
    if (found !== null && found !== undefined) return found;
  }
  return null;
}

/** The rows of a table by key, without the totals and the hidden rows; null when there is no such table. */
function rowsOf(form: Form, hidden: HiddenItems | null | undefined, table: string): [string, Record<string, unknown>][] | null {
  const data = hidden?.sections.has(table) ? null : form.answers[table];
  if (!data || typeof data !== 'object') return null;
  return Object.entries(data).filter((e): e is [string, Record<string, unknown>] => e[0] !== '_totals' && isMap(e[1]) && !hidden?.rows.has(`${table}.${e[0]}`));
}

/**
 * The server's SubmissionContext for one formula: `$name` is the row's own cell, else a field of the form; `$table.col`
 * and `$table.row.col` read any table. `row` is given for a calculated cell of a table row.
 */
function contextFor(host: Host, blankAsZero: boolean, row?: { section: SectionDef; data: Record<string, unknown> }): FormulaContext {
  const form = host.form!;
  const { hidden } = host;
  const columns = new Set((row?.section.columns ?? []).map((c) => c.key));
  const read = (table: string, column: string, data: Record<string, unknown>) =>
    hidden?.columns.has(`${table}.${column}`) ? null : cell(data[column] ?? null);
  const base = createArrayContext({}, host.prev ?? {}, host.churchCounts ?? {}, host.statsMetrics ?? {}, host.monthlySums ?? {}, blankAsZero);
  return {
    ...base,
    resolve(path) {
      const [first, second, third] = path as [string, string, string];
      if (path.length === 1) {
        let value: unknown;
        if (row && first in row.data) value = read(row.section.key, first, row.data);
        // L325: a column of this table the row does not hold is blank, never another row's.
        else value = columns.has(first) ? null : findField(form.answers, first, form, hidden, null, form.tables);
        return value ?? (blankAsZero ? 0 : null);
      }
      const rows = rowsOf(form, hidden, first);
      if (!rows) return null;
      if (path.length === 2) return rows.map(([, data]) => read(first, second, data));
      const found = rows.find(([key]) => key === second);
      return found ? read(first, third, found[1]) : null;
    },
  };
}

function evalSafe(expr: string, ctx: FormulaContext): unknown {
  try {
    return evaluateString(expr, ctx);
  } catch {
    return null;
  }
}

function isBlank(v: unknown): boolean {
  return v === null || v === undefined || v === '';
}

/** Recalculate one section's stored value in place and return it. */
export function recalcSection(section: SectionDef, answers: Answers, host: Host = {}): void {
  if (!host.form) host = { ...host, form: formOf([section], answers) };
  const key = section.key;
  const data = answers[key];
  if (data === undefined) return;

  switch (section.layout) {
    case 'fields':
    case 'narrative':
    case 'declaration':
    case 'two_column_items':
      recalcScalars(section, (section.fields ?? section.items ?? []) as { key: string; calc?: string; default_expr?: string }[], data, host);
      return;

    case 'table':
      recalcScalars(section, (section.rows ?? []) as { key: string; calc?: string; default_expr?: string }[], data, host);
      return;

    case 'matrix':
    case 'church_table':
      recalcGrid(section, data, host);
      return;

    case 'repeating_table':
      if (!Array.isArray(data)) return;
      for (const row of data) recalcColumns(section, row, host);
      // L326.2: kept on the list itself, so formulas and the screen read it; a JSON copy drops it and it is worked out again.
      const list = data as unknown as { _totals?: Record<string, number> };
      const totals = tableTotals(section, data, host.hidden);
      // No figure, no totals row (L334.6).
      if (Object.keys(totals).length > 0) list._totals = totals;
      else delete list._totals;
      return;

    case 'blocks':
      for (const [blockKey, block] of Object.entries(data as Record<string, Answers>)) {
        if (blockKey === '_meta' || blockKey === '_totals' || !block || typeof block !== 'object') continue;
        // Each block is its own small form, as on the server. It is worked out on a copy, and a section the block
        // does not hold is written only when a figure came out: an empty one would look like a change to save (L334.6).
        const inner = section.block_sections ?? [];
        const work: Answers = { ...block };
        for (const s of inner) work[s.key] = block[s.key] ?? {};
        recalculate(inner, work, { ...host, hidden: undefined, form: undefined });
        for (const s of inner) if (block[s.key] !== undefined || holdsValue(work[s.key])) block[s.key] = work[s.key];
      }
      return;
  }
}

function holdsValue(v: unknown): boolean {
  if (v && typeof v === 'object') return Object.values(v).some(holdsValue);
  return !isBlank(v);
}

function recalcScalars(
  section: SectionDef,
  fields: { key: string; calc?: string; default_expr?: string; blank_as_zero?: boolean }[],
  data: Record<string, unknown>,
  host: Host,
): void {
  for (const field of fields) {
    if (field.calc) {
      const value = evalSafe(field.calc, contextFor(host, field.blank_as_zero === true));
      data[field.key] = isBlank(value) ? null : value;
    } else if (field.default_expr && isBlank(data[field.key])) {
      const value = evalSafe(field.default_expr, contextFor(host, false));
      if (!isBlank(value)) data[field.key] = value;
    }
  }
}

function recalcColumns(section: SectionDef, row: Record<string, unknown>, host: Host): void {
  for (const column of section.columns ?? []) {
    if (column.calc) {
      const value = evalSafe(column.calc, contextFor(host, column.blank_as_zero === true, { section, data: row }));
      row[column.key] = isBlank(value) ? null : value;
    }
  }
}

function recalcGrid(section: SectionDef, data: Record<string, Record<string, unknown>>, host: Host): void {
  const columns = section.columns ?? [];
  const summed = columns.filter((c) => c.total === 'sum');
  const counted: Record<string, unknown>[] = [];

  for (const [rowKey, row] of Object.entries(data)) {
    if (rowKey === '_totals' || !row || typeof row !== 'object') continue;
    // A hidden row adds nothing to a total and a hidden column has no total (L122); stored values stay.
    if (host.hidden?.rows.has(`${section.key}.${rowKey}`)) continue;
    recalcColumns(section, row, host);
    counted.push(row);
  }
  const totals = tableTotals(section, counted, host.hidden);

  const hasTotals = summed.length > 0 || columns.some((c) => c.calc || c.total);
  if (hasTotals) {
    data._totals = data._totals ?? {};
    for (const column of columns) {
      if (column.key in totals) data._totals[column.key] = totals[column.key];
      else if (column.total === 'sum' || column.calc || host.hidden?.columns.has(`${section.key}.${column.key}`)) delete data._totals[column.key];
    }
  }
  // A totals row with no figure is not written at all (L334.6).
  if (data._totals && Object.keys(data._totals).length === 0) delete data._totals;
}

/** A table's totals as the server adds them: each column with `total`, over every row. A column with no figure has none (L330.3). */
export function tableTotals(section: SectionDef, rows: Record<string, unknown>[], hidden?: HiddenItems | null): Record<string, number> {
  const totals: Record<string, number> = {};
  for (const column of section.columns ?? []) {
    if (column.total !== 'sum' || hidden?.columns.has(`${section.key}.${column.key}`)) continue;
    const figures = rows.map((row) => row?.[column.key]).filter((v) => (typeof v === 'number' || (typeof v === 'string' && v.trim() !== '')) && Number.isFinite(Number(v)));
    // Money has four decimals: the rounding keeps 0.1 + 0.2 at 0.3.
    if (figures.length > 0) totals[column.key] = Math.round(figures.reduce<number>((sum, v) => sum + Number(v), 0) * 10000) / 10000;
  }
  return totals;
}

/** Recalculate every section; returns the same answers object (mutated). */
export function recalculate(sections: SectionDef[], answers: Answers, host: Host = {}): Answers {
  const hostMasked: Host = { ...host, form: formOf(sections, answers), hidden: host.hidden === undefined ? hiddenItems(sections, answers) : host.hidden };
  // L326.3: tables first, so a field reads a table after it is recalculated, wherever the field sits.
  const tablesFirst = [...sections].sort((a, b) => Number(TABLE_LAYOUTS.includes(b.layout)) - Number(TABLE_LAYOUTS.includes(a.layout)));
  // L330.6: again until nothing changes, as the server does, so a column that reads a calculated field gets its new
  // value. The limit only stops a formula that reads itself.
  let before = JSON.stringify(answers);
  for (let pass = 0; pass < 10; pass++) {
    for (const section of tablesFirst) {
      if (section.review_panel) continue;
      if (hostMasked.hidden?.sections.has(section.key)) continue;
      recalcSection(section, answers, hostMasked);
    }
    const after = JSON.stringify(answers);
    if (after === before) break;
    before = after;
  }
  return answers;
}
