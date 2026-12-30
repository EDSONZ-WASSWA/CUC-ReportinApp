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
  /** Phase 11: a treasury report's totals read other sections (`$cash.amount`, `$total_remitted`): all answers, flattened. */
  across?: Record<string, unknown> | null;
};

/**
 * Every section's scalars by their own key, and every table as `section.column` rows, so a formula that reads another
 * section works on the device as it does on the server. A giver cell reads as the giver id, or null for loose, masked or anonymised (L302.5).
 */
export function acrossSections(answers: Answers): Record<string, unknown> {
  // L323 (N4), as the server's `SubmissionContext::cell`: a masked or anonymised giver cell is blank too.
  const cell = (v: unknown) => {
    if (!v || typeof v !== 'object' || Array.isArray(v)) return v;
    const g = v as { giver_id?: unknown; loose?: unknown; masked?: unknown; anonymised?: unknown };
    if (!('giver_id' in g) && g.loose == null && g.masked == null && g.anonymised == null) return v;
    return g.giver_id != null && !Number.isNaN(Number(g.giver_id)) ? Number(g.giver_id) : null;
  };
  const out: Record<string, unknown> = {};
  for (const [key, data] of Object.entries(answers)) {
    if (Array.isArray(data)) {
      out[key] = Object.fromEntries(data.map((row, i) => [String(i), Object.fromEntries(Object.entries((row ?? {}) as Record<string, unknown>).map(([k, v]) => [k, cell(v)]))]));
    } else if (data && typeof data === 'object') {
      for (const [k, v] of Object.entries(data)) if (!(k in out) && (v === null || typeof v !== 'object')) out[k] = v;
    }
  }
  return out;
}

function contextFor(values: Record<string, unknown>, host: Host, blankAsZero = false): FormulaContext {
  return createArrayContext(
    values,
    host.prev ?? {},
    host.churchCounts ?? {},
    host.statsMetrics ?? {},
    host.monthlySums ?? {},
    blankAsZero,
  );
}

function evalSafe(expr: string, ctx: FormulaContext): unknown {
  try {
    return evaluateString(expr, ctx);
  } catch {
    return null;
  }
}

/** A copy of `values` where the hidden items of this section read as null (Visibility::mask). */
function maskedScalars(values: Record<string, unknown>, section: SectionDef, host: Host): Record<string, unknown> {
  const hidden = host.hidden;
  if (!hidden) return values;
  const copy = { ...values };
  for (const path of hidden.fields) {
    if (path.startsWith(`${section.key}.`)) {
      const k = path.slice(section.key.length + 1);
      if (k in copy) copy[k] = null;
    }
  }
  return copy;
}

function maskedRow(row: Record<string, unknown>, section: SectionDef, host: Host): Record<string, unknown> {
  const hidden = host.hidden;
  if (!hidden) return row;
  const copy = { ...row };
  for (const path of hidden.columns) {
    if (path.startsWith(`${section.key}.`)) {
      const k = path.slice(section.key.length + 1);
      if (k in copy) copy[k] = null;
    }
  }
  return copy;
}

function isBlank(v: unknown): boolean {
  return v === null || v === undefined || v === '';
}

/** Recalculate one section's stored value in place and return it. */
export function recalcSection(section: SectionDef, answers: Answers, host: Host = {}): void {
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
      (data as unknown as { _totals: Record<string, number> })._totals = tableTotals(section, data, host.hidden);
      return;

    case 'blocks':
      for (const [blockKey, block] of Object.entries(data as Record<string, Answers>)) {
        if (blockKey.startsWith('_') || !block || typeof block !== 'object') continue;
        for (const inner of section.block_sections ?? []) {
          const scoped: Answers = { [inner.key]: block[inner.key] };
          if (scoped[inner.key] === undefined) scoped[inner.key] = inner.layout === 'matrix' ? {} : {};
          recalcSection(inner, scoped, { ...host, hidden: null });
          block[inner.key] = scoped[inner.key];
        }
      }
      return;
  }
}

function recalcScalars(
  section: SectionDef,
  fields: { key: string; calc?: string; default_expr?: string; blank_as_zero?: boolean }[],
  data: Record<string, unknown>,
  host: Host,
): void {
  for (const field of fields) {
    const scalars = maskedScalars(data, section, host);
    const base = contextFor(host.across ? { ...host.across, ...scalars } : scalars, host, field.blank_as_zero === true);
    // L325, as on the server: a one-name reference never reads a table. The weekly form has both a `cash` table and a
    // `cash` field; with the field blank, reading the table made a figure the server never agreed with, saved for ever.
    const ctx: FormulaContext = {
      ...base,
      resolve: (path) => {
        const other = path.length === 1 && !(path[0]! in scalars) ? host.across?.[path[0]!] : null;
        if (other && typeof other === 'object') return field.blank_as_zero === true ? 0 : null;
        return base.resolve(path);
      },
    };
    if (field.calc) {
      const value = evalSafe(field.calc, ctx);
      data[field.key] = isBlank(value) ? null : value;
    } else if (field.default_expr && isBlank(data[field.key])) {
      const value = evalSafe(field.default_expr, ctx);
      if (!isBlank(value)) data[field.key] = value;
    }
  }
}

function recalcColumns(section: SectionDef, row: Record<string, unknown>, host: Host): void {
  for (const column of section.columns ?? []) {
    if (column.calc) {
      const ctx = contextFor(maskedRow(row, section, host), host, column.blank_as_zero === true);
      const value = evalSafe(column.calc, ctx);
      row[column.key] = isBlank(value) ? null : value;
    }
  }
}

function recalcGrid(section: SectionDef, data: Record<string, Record<string, unknown>>, host: Host): void {
  const columns = section.columns ?? [];
  const totals: Record<string, number> = {};
  for (const column of columns) {
    if (column.total === 'sum') totals[column.key] = 0;
  }

  for (const [rowKey, row] of Object.entries(data)) {
    if (rowKey === '_totals' || !row || typeof row !== 'object') continue;
    // A hidden row adds nothing to a total and a hidden column has no total (L122); stored values stay.
    if (host.hidden?.rows.has(`${section.key}.${rowKey}`)) continue;
    recalcColumns(section, row, host);
    for (const key of Object.keys(totals)) {
      if (host.hidden?.columns.has(`${section.key}.${key}`)) continue;
      const v = row[key];
      if (typeof v === 'number') totals[key] += v;
      else if (v != null && v !== '' && !Number.isNaN(Number(v))) totals[key] += Number(v);
    }
  }

  const hasTotals = Object.keys(totals).length > 0 || columns.some((c) => c.calc || c.total);
  if (hasTotals) {
    data._totals = data._totals ?? {};
    for (const column of columns) {
      if (column.calc) {
        // calculated column: compute the totals cell over the column context
        const colValues: Record<string, unknown> = {};
        for (const [rowKey, row] of Object.entries(data)) {
          if (rowKey === '_totals' || !row || typeof row !== 'object') continue;
          colValues[rowKey] = row;
        }
        data._totals[column.key] = column.total === 'sum' ? totals[column.key] ?? null : null;
      } else if (host.hidden?.columns.has(`${section.key}.${column.key}`)) {
        delete data._totals[column.key];
      } else if (column.total === 'sum') {
        data._totals[column.key] = totals[column.key];
      }
    }
  }
}

/** A repeating table's totals as the server adds them: each column with `total`, over every row, blank as nothing. */
export function tableTotals(section: SectionDef, rows: Record<string, unknown>[], hidden?: HiddenItems | null): Record<string, number> {
  const totals: Record<string, number> = {};
  for (const column of section.columns ?? []) {
    if (column.total !== 'sum' || hidden?.columns.has(`${section.key}.${column.key}`)) continue;
    // Money has four decimals: the rounding keeps 0.1 + 0.2 at 0.3.
    totals[column.key] = Math.round(rows.reduce((sum, row) => sum + (Number(row?.[column.key]) || 0), 0) * 10000) / 10000;
  }
  return totals;
}

const TABLE_LAYOUTS = ['repeating_table', 'matrix', 'church_table'];

/** Recalculate every section; returns the same answers object (mutated). */
export function recalculate(sections: SectionDef[], answers: Answers, host: Host = {}): Answers {
  const hostMasked: Host = { ...host, hidden: host.hidden === undefined ? hiddenItems(sections, answers) : host.hidden };
  // L326.3: tables first, so a field reads a table after it is recalculated, wherever the field sits.
  const tablesFirst = [...sections].sort((a, b) => Number(TABLE_LAYOUTS.includes(b.layout)) - Number(TABLE_LAYOUTS.includes(a.layout)));
  for (const section of tablesFirst) {
    if (section.review_panel) continue;
    if (hostMasked.hidden?.sections.has(section.key)) continue;
    recalcSection(section, answers, host.across ? { ...hostMasked, across: acrossSections(answers) } : hostMasked);
  }
  return answers;
}
