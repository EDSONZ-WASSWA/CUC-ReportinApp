/**
 * A save refused with a `409 draft_conflict` (D66). Its paths are held the moment it arrives (L336): a keystroke or
 * "Review and send" before the follow-up poll answers must not send one of them.
 */
import { oneEntryPerRow, rowPath, type RowsByTable } from './afterSave';
import type { DraftConflict } from './ConflictModal';
import { isMarkConflict, isMasked } from './markConflicts';
import { removePath, writePath } from './paths';
import type { Answers } from './types';

export type RefusalDetails = { paths?: DraftConflict[]; answers_version?: number; dropped_rows?: RowsByTable };

export function holdRefusal(input: {
  details: RefusalDetails | undefined;
  /** What the save sent. */
  sent: Answers;
  baseline: Answers | null;
  hold: (conflicts: DraftConflict[]) => void;
}): void {
  const list = oneEntryPerRow(input.details?.paths ?? [], input.sent);
  input.hold(list);
  // The refusal says what the server holds there, so "theirs" is right even before the next copy arrives.
  for (const c of list) {
    if (!input.baseline || isMarkConflict(c) || isMasked(c.theirs)) continue;
    if (c.reason === 'row_removed' && rowPath(c.path)) removePath(input.baseline, c.path);
    else if (c.theirs === null || c.theirs === undefined) removePath(input.baseline, c.path);
    else writePath(input.baseline, c.path, c.theirs);
  }
}
