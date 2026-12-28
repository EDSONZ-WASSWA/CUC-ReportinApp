import type { TFunction } from 'i18next';

import { fieldLabelForPath } from './fieldLabel';
import { label, type FieldDef, type FormDefinition, type SectionDef } from './types';

type Def = Pick<FormDefinition, 'sections'>;

export function findByKey(sections: SectionDef[], key: string): FieldDef | undefined {
  for (const s of sections) {
    const own = [...(s.fields ?? []), ...(s.items ?? []), ...(s.columns ?? []), ...(s.rows ?? [])];
    const hit = own.find((f) => f.key === key);
    if (hit) return hit;
    const nested = findByKey(s.block_sections ?? [], key);
    if (nested) return nested;
  }
  return undefined;
}

/** The definition of the field an answer path names, looked for inside the path's own section. */
export function fieldForPath(definition: Def | null | undefined, path: string): FieldDef | undefined {
  const parts = path.split('.').filter((p) => !/^\d+$/.test(p));
  const section = definition?.sections.find((s) => s.key === parts[0]);
  return section ? findByKey([section], parts[parts.length - 1]) : undefined;
}

/** The church names by row key (`church_<id>`), from the payload's `church_rows` (L186). */
export function churchNames(rows: { church_id: number; name: string }[] | undefined): Record<string, string> {
  return Object.fromEntries((rows ?? []).map((r) => [`church_${r.church_id}`, r.name]));
}

export type ChangeLine = { title: string; values: boolean };

/**
 * How the edit sheet names one change (L182). A "not applicable" mark reads "<field>: not applicable → answered" (or the
 * reverse) with no old/new values; a church-table cell reads "<church> · <column>"; anything else is the field's label.
 */
export function changeLine(
  definition: Def | null | undefined,
  change: { path: string; old: unknown; new: unknown },
  names: Record<string, string>,
  t: TFunction,
): ChangeLine {
  const na = /^na_flags\.(.+)$/.exec(change.path);
  if (na) {
    const key = na[1].split('.').pop() ?? na[1];
    const f = definition ? findByKey(definition.sections, key) : undefined;
    const field = f ? label(f.label) || key : key;
    return { title: t(change.new ? 'reports.edit_answered_to_na' : 'reports.edit_na_to_answered', { field }), values: false };
  }
  const church = /^[^.]+\.(church_\d+)\.(.+)$/.exec(change.path);
  const column = fieldLabelForPath(definition, change.path);
  if (church && names[church[1]]) return { title: `${names[church[1]]} · ${column.replace(/ \(row \d+\)$/, '')}`, values: true };
  return { title: column, values: true };
}
