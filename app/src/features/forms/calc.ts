/**
 * Client-side recalculation for instant feedback (spec: live calc). The server's
 * recalculated answers returned by save are authoritative — these results are only
 * what the user sees between keystrokes.
 */
import { createArrayContext, evaluateString, type FormulaContext } from '../../lib/formula/evaluator';
import type { Answers, SectionDef } from './types';

type Host = {
  prev?: Record<string, unknown>;
  churchCounts?: Record<string, number>;
  statsMetrics?: Record<string, unknown>;
  monthlySums?: Record<string, unknown>;
};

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
      recalcScalars((section.fields ?? section.items ?? []) as { key: string; calc?: string; default_expr?: string }[], data, host);
      return;

    case 'table':
      recalcScalars((section.rows ?? []) as { key: string; calc?: string; default_expr?: string }[], data, host);
      return;

    case 'matrix':
    case 'church_table':
      recalcGrid(section, data, host);
      return;

    case 'repeating_table':
      if (!Array.isArray(data)) return;
      for (const row of data) recalcColumns(section, row, host);
      return;

    case 'blocks':
      for (const [blockKey, block] of Object.entries(data as Record<string, Answers>)) {
        if (blockKey.startsWith('_') || !block || typeof block !== 'object') continue;
        for (const inner of section.block_sections ?? []) {
          const scoped: Answers = { [inner.key]: block[inner.key] };
          if (scoped[inner.key] === undefined) scoped[inner.key] = inner.layout === 'matrix' ? {} : {};
          recalcSection(inner, scoped, host);
          block[inner.key] = scoped[inner.key];
        }
      }
      return;
  }
}

function recalcScalars(
  fields: { key: string; calc?: string; default_expr?: string; blank_as_zero?: boolean }[],
  data: Record<string, unknown>,
  host: Host,
): void {
  for (const field of fields) {
    const ctx = contextFor(data, host, field.blank_as_zero === true);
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
      const ctx = contextFor(row, host, column.blank_as_zero === true);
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
    recalcColumns(section, row, host);
    for (const key of Object.keys(totals)) {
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
      } else if (column.total === 'sum') {
        data._totals[column.key] = totals[column.key];
      }
    }
  }
}

/** Recalculate every section; returns the same answers object (mutated). */
export function recalculate(sections: SectionDef[], answers: Answers, host: Host = {}): Answers {
  for (const section of sections) {
    if (section.review_panel) continue;
    recalcSection(section, answers, host);
  }
  return answers;
}
