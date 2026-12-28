/**
 * L208.1, pure: queued changes that can no longer be sent as a draft save (the report has been sent, or its edit
 * window has closed) are shown beside the report's current values, for the person to ask to edit or discard.
 */
import type { TFunction } from 'i18next';

import { clearQueue, collapseQueue, getQueue, type QueuedBatch } from '../../offline/queue';
import { editedPaths } from './calculatedPaths';
import { changeLine, fieldForPath } from './editChangeLabel';
import { displayNumber, normType } from './fieldValue';
import { readPath } from './paths';
import type { Answers, FieldDef, FormDefinition } from './types';

export type UnsentRow = { path: string; title: string; values: boolean; current: unknown; unsent: unknown; field?: FieldDef };

const NUMBERS = new Set(['integer', 'decimal', 'percent', 'currency']);

/** The `reason` of an edit request is at most this long (the server's rule). */
const REASON_MAX = 2000;

export const needsAttention = (status: string | undefined, queued: boolean, editing: boolean): boolean =>
  queued && status === 'submitted' && !editing;

/** L209.3: a sent report has nothing to preview and submit; an edit of it keeps its own button. */
export const offersFinish = (status: string | undefined, editing: boolean): boolean => status !== 'submitted' || editing;

/**
 * L209.2: a queued edit that changes nothing (`422 no_changes`, or a dry run with no change) means the report already
 * holds the values, so the queue goes. True when there was one to clear.
 */
export async function clearIfNothingChanges(submissionId: number, outcome: unknown): Promise<boolean> {
  const { code, changes } = (outcome ?? {}) as { code?: string; changes?: unknown[] };
  if (code !== 'no_changes' && changes?.length !== 0) return false;
  if ((await getQueue(submissionId)).length === 0) return false;
  await clearQueue(submissionId);
  return true;
}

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
    return { path, title: line.title, values: line.values, current, unsent, field: fieldForPath(definition, path) };
  });
}

export function showValue(v: unknown, t: TFunction, field?: FieldDef, lang?: string): string {
  if (v === null || v === undefined || v === '') return '—';
  if (typeof v === 'boolean') return t(v ? 'common.yes' : 'common.no');
  if (Array.isArray(v)) return t('fill.unsent_rows', { count: v.length });
  if (typeof v === 'object') {
    const parts = Object.values(v).filter((x) => x !== null && x !== '' && typeof x !== 'object');
    return parts.length > 0 ? parts.join(', ') : '—';
  }
  const type = normType(field?.type);
  return field && NUMBERS.has(type) ? displayNumber(field, type, String(v), lang) : String(v);
}

/** The request names the changed fields, each once, followed by the person's own note. */
export function requestReason(rows: Pick<UnsentRow, 'title'>[], note: string, t: TFunction): string {
  const fields = [...new Set(rows.map((r) => r.title))].join(', ');
  const text = [t('fill.unsent_request_reason', { fields }), note.trim()].filter(Boolean).join('\n');
  return text.slice(0, REASON_MAX);
}
