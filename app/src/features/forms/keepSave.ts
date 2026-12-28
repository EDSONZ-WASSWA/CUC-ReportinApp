/**
 * L210.1, L210.3: what a failed save of the fill screen leaves behind, always for the person who made it.
 * No connection or a server that cannot answer queues it; so does any failure that ends after a change of
 * person or session, in the maker's own queue. A wiped account gets nothing back.
 */
import type { AskedSession } from '../../lib/askSession';
import { accountClosed } from '../../lib/meSession';
import { enqueue, isRefusal, markRefused, type QueuedBatch } from '../../offline/queue';

export const serverCannotAnswer = (status: number): boolean => status === 0 || status >= 500;

export async function keepFailedSave(
  asked: AskedSession,
  submissionId: number,
  batch: Omit<QueuedBatch, 'queued_at'>,
  error: unknown,
): Promise<{ mine: boolean; queue: QueuedBatch[] | null }> {
  const { status = -1, code } = (error ?? {}) as { status?: number; code?: string };
  const mine = await asked.unchanged();
  const owner = asked.owner;
  if (owner === null || accountClosed(code)) return { mine, queue: null };
  const queue = serverCannotAnswer(status) || !mine ? await enqueue(submissionId, batch, owner) : null;
  // L207.3: what was queued and is now refused says so in My Forms and on Home.
  if (isRefusal(status)) await markRefused(submissionId, owner);
  return { mine, queue };
}
