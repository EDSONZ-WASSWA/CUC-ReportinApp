/**
 * L208.1, pure: queued changes that can no longer be sent as a draft save (the report has been sent, or its edit
 * window has closed) are shown beside the report's current values, for the person to ask to edit or discard.
 */
import type { TFunction } from 'i18next';

import { getOwner } from '../../offline/owner';
import { clearQueue, collapseQueue, getQueue, type QueuedBatch } from '../../offline/queue';
import { typedPaths } from './calculatedPaths';
import { changeLine, fieldForPath, findByKey } from './editChangeLabel';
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

export type ReportNow = { definition?: FormDefinition | null; answers?: Answers | null; na_flags?: Record<string, unknown> | null };

const blank = (v: unknown): boolean => v === null || v === undefined || v === '';

function sameValue(a: unknown, b: unknown): boolean {
  if (blank(a) || blank(b)) return blank(a) && blank(b);
  if (typeof a === 'number' || typeof b === 'number') return Number(a) === Number(b);
  if (typeof a === 'object' && typeof b === 'object') {
    const x = a as Record<string, unknown>;
    const y = b as Record<string, unknown>;
    return [...new Set([...Object.keys(x), ...Object.keys(y)])].every((k) => sameValue(x[k], y[k]));
  }
  return a === b;
}

/**
 * L210.5: whether the report really holds every queued typed value. An empty value on both sides counts only for a
 * field the report's definition shows: a hidden section or a renamed key comes back empty too.
 */
export function holdsQueued(report: ReportNow, queue: QueuedBatch[]): boolean {
  const { paths, values, na_flags } = collapseQueue(queue);
  return typedPaths(report.definition?.sections, paths).every((path) => {
    const mark = /^na_flags\.(.+)$/.exec(path)?.[1];
    if (mark) {
      const set = !!report.na_flags?.[mark];
      return set === !!na_flags?.[mark] && (set || !!findByKey(report.definition?.sections ?? [], mark.split('.').pop()!));
    }
    const current = readPath(report.answers ?? {}, path).value;
    const queued = values[path];
    return sameValue(current, queued) && (!blank(current) || path.startsWith('_meta.') || !!fieldForPath(report.definition, path));
  });
}

/**
 * L209.2, L210.5: a queued edit that changes nothing (`422 no_changes`, or an empty dry run) clears the queue only
 * when the report holds the queued values; otherwise it stays, to be discarded by hand. Null when the outcome is
 * another one or nothing is queued.
 */
export async function clearIfNothingChanges(
  submissionId: number,
  outcome: unknown,
  report: ReportNow,
  owner: number | null = getOwner(),
): Promise<'cleared' | 'differs' | null> {
  const { code, changes } = (outcome ?? {}) as { code?: string; changes?: unknown[] };
  if (code !== 'no_changes' && changes?.length !== 0) return null;
  const queue = await getQueue(submissionId, owner);
  if (queue.length === 0) return null;
  if (!holdsQueued(report, queue)) return 'differs';
  await clearQueue(submissionId, owner);
  return 'cleared';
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
  return typedPaths(definition?.sections, paths).map((path) => {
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
