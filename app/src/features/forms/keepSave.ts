/**
 * L210.1, L210.3: what a failed save of the fill screen leaves behind, always for the person who made it.
 * No connection or a server that cannot answer queues it; so does any failure that ends after a change of
 * person or session, in the maker's own queue. A wiped account gets nothing back.
 */
import type { AskedSession } from '../../lib/askSession';
import { accountClosed } from '../../lib/meSession';
import { userKey } from '../../offline/owner';
import { wasWiped } from '../../offline/person';
import { storage } from '../../offline/storage';
import { enqueue, isRefusal, markRefused, type QueuedBatch } from '../../offline/queue';

// 426: an old build's save waits on the device until the app is updated (L274.4).
export const serverCannotAnswer = (status: number): boolean => status === 0 || status === 426 || status >= 500;

export async function keepFailedSave(
  asked: AskedSession,
  submissionId: number,
  batch: Omit<QueuedBatch, 'queued_at'>,
  error: unknown,
): Promise<{ mine: boolean; queue: QueuedBatch[] | null }> {
  const { status = -1, code } = (error ?? {}) as { status?: number; code?: string };
  const mine = await asked.unchanged();
  const owner = asked.owner;
  if (owner === null || accountClosed(code) || wasWiped(owner)) return { mine, queue: null };
  const queue = serverCannotAnswer(status) || !mine ? await enqueue(submissionId, batch, owner) : null;
  // L212.2: the queue keeps its owner's name, so the sign-in note and their sign-out question can say whose it is.
  if (queue && !mine && asked.who && !(await storage.get<{ name?: string }>(userKey(owner, 'me')))?.name) {
    await storage.set(userKey(owner, 'me'), asked.who);
  }
  // L207.3: what was queued and is now refused says so in My Forms and on Home.
  if (isRefusal(status)) await markRefused(submissionId, owner, code);
  return { mine, queue };
}
