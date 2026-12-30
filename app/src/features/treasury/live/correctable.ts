/**
 * The cells a finding may propose a correction on (L310.4): every input cell of the report, read from its
 * definition. Paths are the answer paths: `section.field`, `section.row` for a table row, `section.row.column`
 * for a grid, `section.~id.column` for a repeating table's row, so an edit made meanwhile never moves the finding
 * onto another row (L337.7); a row without an id is named by its index (from 0).
 */
import { label, type Answers, type FieldDef, type FormDefinition, type SectionDef } from '../../forms/types';

export type CorrectableRow = { key: string; label: string };
export type CorrectableSection = {
  key: string;
  title: string;
  /** Null where the section has no rows to choose between. */
  rows: CorrectableRow[] | null;
  fields: FieldDef[];
};

const NOT_TYPED = new Set(['calculated', 'auto', 'giver', 'attachment', 'static_text', 'heading', 'blank']);
const typed = (f: FieldDef): boolean => !f.calc && !f.read_only && !NOT_TYPED.has(String(f.type ?? ''));

export const correctionPath = (section: string, row: string | null, field: string): string =>
  row === null ? `${section}.${field}` : `${section}.${row}.${field}`;

function read(section: SectionDef, answers: Answers, rowName: (row: Record<string, unknown>, index: number) => string): CorrectableSection | null {
  const title = label(section.title) || section.key;
  const base = { key: section.key, title };
  switch (section.layout) {
    case 'fields':
    case 'narrative':
      return { ...base, rows: null, fields: (section.fields ?? []).filter(typed) };
    case 'two_column_items':
      return { ...base, rows: null, fields: (section.items ?? []).filter(typed) };
    case 'table':
      return { ...base, rows: null, fields: (section.rows ?? []).filter(typed) };
    case 'matrix':
      return { ...base, rows: (section.rows ?? []).filter((r) => r.type !== 'heading' && r.type !== 'blank').map((r) => ({ key: r.key, label: label(r.label) || r.key })), fields: (section.columns ?? []).filter(typed) };
    case 'repeating_table': {
      const data = answers[section.key];
      const rows = (Array.isArray(data) ? data : []) as Record<string, unknown>[];
      return { ...base, rows: rows.map((r, i) => ({ key: typeof r._row === 'string' ? `~${r._row}` : String(i), label: rowName(r, i) })), fields: (section.columns ?? []).filter(typed) };
    }
    default:
      return null;
  }
}

/** `locked`: the paths the weekly reports fill, which the server refuses to correct (L307.4). */
export function correctable(definition: FormDefinition | undefined, answers: Answers | undefined, rowName: (row: Record<string, unknown>, index: number) => string, locked: ReadonlySet<string> = new Set()): CorrectableSection[] {
  return (definition?.sections ?? [])
    .map((s) => read(s, answers ?? {}, rowName))
    .map((s) => (s && s.rows === null ? { ...s, fields: s.fields.filter((f) => !locked.has(correctionPath(s.key, null, f.key))) } : s))
    .filter((s): s is CorrectableSection => s !== null && s.fields.length > 0 && (s.rows === null || s.rows.length > 0));
}

/** A path in the report's own words, or null when the definition has no such cell. */
export function cellName(sections: readonly CorrectableSection[], path: string): string | null {
  const parts = path.split('.');
  const section = sections.find((s) => s.key === parts[0]);
  if (!section) return null;
  const field = section.fields.find((f) => f.key === parts[parts.length - 1]);
  // A finding's answer gives a repeating row by its place now, while the choice names it by its id.
  const byPlace = section.rows?.[Number(parts[1])];
  const row = parts.length === 3 ? section.rows?.find((r) => r.key === parts[1]) ?? (byPlace?.key.startsWith('~') ? byPlace : undefined) : undefined;
  if (!field || (parts.length === 3 && !row) || parts.length > 3) return null;
  return [section.title, row?.label, label(field.label) || field.key].filter(Boolean).join(', ');
}
