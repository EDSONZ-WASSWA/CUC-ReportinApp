/**
 * The waive control of a roster entry (L225.5, D64), pure. The server says who may: `can_waive` on the entry,
 * and `waiver` once it is waived. The app works out neither from roles or permissions.
 */

export type Waiver = { id: number; reason: string; by: { id: number; name: string } | null; at: string | null };

export type WaiveState =
  | { kind: 'none' }
  /** A report not sent the caller may waive. `inPanel`: not yet due, so the control sits in the entry's panel only (L235.5). */
  | { kind: 'can_waive'; inPanel: boolean }
  /** Reads "Waived" with its reason, never "Not submitted". */
  | { kind: 'waived'; waiverId: number; reason: string; canUndo: boolean };

export function waiveState(e: { status: string; can_waive?: boolean; waiver?: Waiver | null }): WaiveState {
  if (e.waiver) return { kind: 'waived', waiverId: e.waiver.id, reason: e.waiver.reason, canUndo: e.can_waive === true };
  const unsent = e.status === 'not_submitted' || e.status === 'not_due';
  return unsent && e.can_waive ? { kind: 'can_waive', inPanel: e.status === 'not_due' } : { kind: 'none' };
}

export type WaiverBody = { form_id: number; period_id: number; subject_type: 'district' | 'zone'; subject_id: number; reason: string };

/** The API takes 3 to 500 characters. */
export const WAIVE_REASON = { min: 3, max: 500 };

/** `POST /waivers` for a roster entry, or null when the reason is too short or the form has no id. */
export function waiverBody(
  e: { form: { id?: number }; period: { id: number } },
  subject: { type: 'district' | 'zone'; id: number },
  reason: string,
): WaiverBody | null {
  const text = reason.trim();
  if (!e.form.id || text.length < WAIVE_REASON.min || text.length > WAIVE_REASON.max) return null;
  return { form_id: e.form.id, period_id: e.period.id, subject_type: subject.type, subject_id: subject.id, reason: text };
}
