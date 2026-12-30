/**
 * Half-typed input waiting on the fill screen (L337): kept by path, so it survives the field leaving the screen, and
 * "Review and send" stops while any of it stands.
 */
import { createContext } from 'react';

import { readPath } from './paths';
import type { Answers } from './types';

/** `over` is the value the field held while it was typed. */
export type Unfinished = Map<string, { text: string; over: string }>;

export const UnfinishedInput = createContext<Unfinished | null>(null);

const shown = (v: unknown) => (v === null || v === undefined ? '' : String(v));

/** The first path still holding half-typed text. A value that arrived since, or a removed row, ends the wait. */
export function unfinishedPath(store: Unfinished, answers: Answers): string | null {
  for (const [path, { over }] of store) {
    const parts = path.split('.');
    const row = parts.findIndex((p) => p.startsWith('~'));
    // A row not in the table any more; the printed blank row is not in it yet and still counts.
    const rows = row < 0 ? undefined : readPath(answers, parts.slice(0, row).join('.')).value;
    const gone = Array.isArray(rows) && rows.length > 0 && !readPath(answers, parts.slice(0, row + 1).join('.')).found;
    if (!gone && shown(readPath(answers, path).value) === over) return path;
  }
  return null;
}
