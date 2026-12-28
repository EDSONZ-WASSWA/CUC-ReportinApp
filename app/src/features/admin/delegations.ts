/**
 * A delegation as the form holds it (L262.6). Free of React and Expo imports, so Vitest runs it in node.
 */
import { addDays, isIsoDate } from '../../lib/calendar';

export type DelegationDraft = {
  user_id: number | null;
  requested_by: number | null;
  district_id: number | null;
  /** Empty for all forms. */
  form_key: string | null;
  expires_on: string;
};

export type DelegationInput = { user_id: number; requested_by: number; scope_type: 'district'; scope_id: number; form_key?: string; expires_on: string };

export const EMPTY_DELEGATION: DelegationDraft = { user_id: null, requested_by: null, district_id: null, form_key: null, expires_on: '' };

/** The first day a delegation may end on: the server asks for one after today, the conference's (D82). */
export const firstExpiry = (today: string): string => addDays(today, 1);

/** The request body; null while something is missing or the date is not after today. */
export function delegationBody(d: DelegationDraft, today: string): DelegationInput | null {
  if (!d.user_id || !d.requested_by || !d.district_id || !isIsoDate(d.expires_on) || d.expires_on < firstExpiry(today)) return null;
  return { user_id: d.user_id, requested_by: d.requested_by, scope_type: 'district', scope_id: d.district_id, ...(d.form_key ? { form_key: d.form_key } : {}), expires_on: d.expires_on };
}

/**
 * What a delegation covers, in words: the district's name, or "district #id" when the directory no longer lists
 * it (a retired one). Other scopes keep their number.
 */
export function scopeText(
  d: { scope_type: string; scope_id: number | null }, zones: readonly { districts: readonly { id: number; name: string }[] }[], scopeType: string,
): string {
  if (!d.scope_id) return scopeType;
  const found = d.scope_type === 'district' ? zones.flatMap((z) => z.districts).find((x) => x.id === d.scope_id) : undefined;
  return found?.name ?? `${scopeType} #${d.scope_id}`;
}
