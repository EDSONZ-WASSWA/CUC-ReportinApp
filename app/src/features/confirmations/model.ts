/** L265.2: an officer confirms an assistant's seat or a delegation. Pure, so Vitest runs it in node. */

export type ConfirmationState = 'pending' | 'confirmed' | 'declined' | 'lapsed';

export type Confirmation = {
  kind: 'assistant_seat' | 'delegation';
  id: number;
  status: ConfirmationState;
  holder: { id: number; name: string } | null;
  prepared_by: { id: number; name: string } | null;
  requested_at: string | null;
  lapses_at: string | null;
  decided_at: string | null;
  seat: { permissions: string[] } | null;
  delegation: { district: { id: number; name: string } | null; form: { key: string; display_name: string } | null; expires_on: string | null } | null;
};

export type Answer = 'confirm' | 'decline';

export const answerPath = (c: Pick<Confirmation, 'kind' | 'id'>, answer: Answer): string =>
  `${c.kind === 'assistant_seat' ? 'assistant-seats' : 'delegations'}/${c.id}/${answer}`;

/** What an IT admin's row shows. `expired` is a confirmed delegation past its last day. */
export type RowState = 'waiting' | 'declined' | 'lapsed' | 'revoked' | 'live' | 'expired';

export function rowState(row: { confirmation?: ConfirmationState; revoked?: boolean; live?: boolean }): RowState {
  if (row.revoked) return 'revoked';
  if (row.confirmation === 'pending') return 'waiting';
  if (row.confirmation === 'declined' || row.confirmation === 'lapsed') return row.confirmation;
  // A seat has no `live`: once confirmed it grants until it is revoked.
  return row.live === false ? 'expired' : 'live';
}

/** `reports.view.all` -> `reports_view_all`: i18next reads a dot as a level. */
export const permissionKey = (permission: string): string => permission.replace(/\./g, '_');

/** The refusals an answer may meet, with words of their own. */
export const ANSWER_ERRORS = ['not_found', 'forbidden', 'not_pending', 'user_not_approved', 'it_admin_role_conflict'];
