import type { SectionDef } from './types';

type Definition = { sections?: SectionDef[] } | null | undefined;

/**
 * The answers of a report as an object. PHP sends an empty array as `[]`, and the editor writes answers as
 * properties of whatever it holds: on an array they would be lost when the draft is sent (the first save of a
 * form with nothing prefilled failed with "answers is required").
 */
export function asAnswers(answers: unknown, definition?: Definition): Record<string, unknown> {
  if (!answers || typeof answers !== 'object' || Array.isArray(answers)) return {};
  const all = answers as Record<string, unknown>;
  // L327.1: only a repeating table is a list; a matrix whose row keys are digits stays keyed by row.
  const tables = new Set((definition?.sections ?? []).filter((s) => s.layout === 'repeating_table').map((s) => s.key));
  const lists = Object.entries(all).flatMap(([key, value]) => {
    const rows = tables.has(key) ? asRows(value) : null;
    return rows ? [[key, rows] as const] : [];
  });
  return lists.length === 0 ? all : { ...all, ...Object.fromEntries(lists) };
}

/**
 * A repeating table with column totals comes from the server as an object, `{"0": row, …, "_totals": …}`, where the
 * screens and the live totals expect the list of rows. The totals are dropped: they are worked out again.
 */
function asRows(value: unknown): unknown[] | null {
  if (!value || typeof value !== 'object' || Array.isArray(value) || !('_totals' in value)) return null;
  const rows = Object.entries(value).filter(([k]) => k !== '_totals');
  if (!rows.every(([k]) => /^\d+$/.test(k))) return null;
  return rows.sort(([a], [b]) => Number(a) - Number(b)).map(([, row]) => row);
}
