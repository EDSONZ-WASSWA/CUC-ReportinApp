import type { FieldDef, FormDefinition } from '../../forms/types';

export type Target = { id: number; form: { id: number; key: string; name: string } | null; field_key: string; scope_type: 'church' | 'district' | 'zone' | 'conference'; scope_id: number | null; scope_name: string | null; year: number; quarter: number | null; value: string | number; currency: string | null };

/** The columns a target can be set on: church-table columns marked `prefill: "target"` (API "Targets"). */
export function targetColumns(definition: FormDefinition | undefined): FieldDef[] {
  return (definition?.sections ?? []).filter((s) => s.layout === 'church_table').flatMap((s) => (s.columns ?? []).filter((c) => c.prefill === 'target'));
}

/** 0 or more, at most 16 digits and 4 decimals (the server's DECIMAL(20,4)). */
export const validAmount = (value: string): boolean => /^\d{1,16}(\.\d{1,4})?$/.test(value.trim());
