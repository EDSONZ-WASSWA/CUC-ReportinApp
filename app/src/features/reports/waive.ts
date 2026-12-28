/**
 * The waive control of a roster entry (L225.5, D64), pure. The server says who may: `can_waive` on the entry,
 * and `waiver` once it is waived. The app works out neither from roles or permissions.
 */

/** `by` is carried as the server sends it; its shape comes with the contract. */
export type Waiver = { id: number; reason: string; by?: unknown; at?: string | null };

export type WaiveState =
  | { kind: 'none' }
  /** A "Not submitted" entry the caller may waive. */
  | { kind: 'can_waive' }
  /** Reads "Waived" with its reason, never "Not submitted". */
  | { kind: 'waived'; waiverId: number; reason: string; canUndo: boolean };

export function waiveState(e: { status: string; can_waive?: boolean; waiver?: Waiver | null }): WaiveState {
  if (e.waiver) return { kind: 'waived', waiverId: e.waiver.id, reason: e.waiver.reason, canUndo: e.can_waive === true };
  return e.status === 'not_submitted' && e.can_waive ? { kind: 'can_waive' } : { kind: 'none' };
}
