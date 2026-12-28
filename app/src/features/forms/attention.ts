/**
 * L208.1, pure: queued changes that can no longer be sent as a draft save (the report has been sent, or its edit
 * window has closed) are shown beside the report's current values, for the person to ask to edit or discard.
 */
import type { TFunction } from 'i18next';

import { collapseQueue, type QueuedBatch } from '../../offline/queue';
import { editedPaths } from './calculatedPaths';
import { changeLine } from './editChangeLabel';
import { readPath } from './paths';
import type { Answers, FormDefinition } from './types';

export type UnsentRow = { path: string; title: string; values: boolean; current: unknown; unsent: unknown };

/** The `reason` of an edit request is at most this long (the server's rule). */
const REASON_MAX = 2000;

export const needsAttention = (status: string | undefined, queued: boolean, editing: boolean): boolean =>
  queued && status === 'submitted' && !editing;

export function unsentRows(
  definition: FormDefinition | null | undefined,
  answers: Answers,
  naFlags: Record<string, unknown> | null | undefined,
  queue: QueuedBatch[],
  names: Record<string, string>,
  t: TFunction,
): UnsentRow[] {
  const { paths, values, na_flags } = collapseQueue(queue);
  const typed = editedPaths(definition?.sections, paths);
  return (typed.length > 0 ? typed : paths).map((path) => {
    const mark = /^na_flags\.(.+)$/.exec(path)?.[1];
    const current = mark ? !!naFlags?.[mark] : readPath(answers, path).value;
    const unsent = mark ? !!na_flags?.[mark] : values[path];
    const line = changeLine(definition, { path, old: current, new: unsent }, names, t);
    return { path, title: line.title, values: line.values, current, unsent };
  });
}

export function showValue(v: unknown, t: TFunction): string {
  if (v === null || v === undefined || v === '') return '—';
  if (typeof v === 'boolean') return t(v ? 'common.yes' : 'common.no');
  if (Array.isArray(v)) return t('fill.unsent_rows', { count: v.length });
  if (typeof v === 'object') {
    const parts = Object.values(v).filter((x) => x !== null && x !== '' && typeof x !== 'object');
    return parts.length > 0 ? parts.join(', ') : '—';
  }
  return String(v);
}

/** The request names the changed fields, each once, followed by the person's own note. */
export function requestReason(rows: Pick<UnsentRow, 'title'>[], note: string, t: TFunction): string {
  const fields = [...new Set(rows.map((r) => r.title))].join(', ');
  const text = [t('fill.unsent_request_reason', { fields }), note.trim()].filter(Boolean).join('\n');
  return text.slice(0, REASON_MAX);
}
