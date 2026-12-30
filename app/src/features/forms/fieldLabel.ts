import i18n from '../../i18n';
import { readPath } from './paths';
import { label, type Answers, type FieldDef, type FormDefinition, type SectionDef } from './types';

function findField(section: SectionDef, key: string): FieldDef | undefined {
  const own = [...(section.fields ?? []), ...(section.items ?? []), ...(section.columns ?? []), ...(section.rows ?? [])];
  const hit = own.find((f) => f.key === key);
  if (hit) return hit;
  for (const b of section.block_sections ?? []) {
    const nested = findField(b, key);
    if (nested) return nested;
  }
  return undefined;
}

/** A row named by its index, or by its id `~x` looked up in the answers. */
function rowNumber(path: string, answers: Answers | null | undefined): number | null {
  const parts = path.split('.');
  for (let i = parts.length - 1; i >= 0; i--) {
    if (/^\d+$/.test(parts[i]!)) return Number(parts[i]) + 1;
    if (!parts[i]!.startsWith('~')) continue;
    const rows = readPath(answers ?? {}, parts.slice(0, i).join('.')).value;
    const at = Array.isArray(rows) ? rows.findIndex((r) => `~${(r as { _row?: string })?._row}` === parts[i]) : -1;
    return at < 0 ? null : at + 1;
  }
  return null;
}

function rowSuffix(path: string, answers: Answers | null | undefined): string {
  const n = rowNumber(path, answers);
  if (n === null) return '';
  const text = typeof i18n.t === 'function' ? i18n.t('forms.row_n', { n, defaultValue: `row ${n}` }) : `row ${n}`;
  return ` (${text})`;
}

/** Human label for an answer path ("section.rows.0.col"): the field's label plus the row ("Organisation (row 1)") for table/repeat paths, else the path itself. */
export function fieldLabelForPath(definition: Pick<FormDefinition, 'sections'> | null | undefined, path: string, answers?: Answers | null): string {
  if (!definition) return path;
  const row = rowSuffix(path, answers);
  const parts = path.split('.').filter((p) => !/^(\d+|~.*)$/.test(p));
  const section = definition.sections.find((s) => s.key === parts[0]);
  if (!section) return path;
  for (let i = parts.length - 1; i >= 1; i--) {
    const f = findField(section, parts[i]);
    const text = f ? label(f.label) : '';
    if (text) return text + row;
  }
  return label(section.title) ? label(section.title) + row : path;
}
