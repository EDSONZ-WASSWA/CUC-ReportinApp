/**
 * L206: a person's queued changes are sent when that person is signed in, without waiting for each report to be
 * opened. Only the owner's queue is read, and sending stops as soon as the owner changes. What the server will
 * not take (a conflict, a sent report) stays queued for the fill screen to show. Nothing goes onto a sent report
 * from here (L209.1): that is only "Review and send", with its review.
 */
import { answersFor } from '../features/forms/naFlags';
import { removePath, writePath } from '../features/forms/paths';
import type { Answers } from '../features/forms/types';
import { getOwner, userKey } from './owner';
import { queuedIds } from './person';
import { collapseQueue, isRefusal, queueChanged, refusedMark, type QueuedBatch } from './queue';
import { noteSynced } from './syncHealth';
import { storage } from './storage';

export type QueuedPut = {
  answers: unknown;
  na_flags?: Record<string, unknown>;
  changed_paths: string[];
  base_version: number;
  form_version?: number;
};

const ignoredListeners = new Set<(count: number) => void>();
/** L307.4: told when a queued value was not kept because the weekly reports fill that field. */
export function onRollupIgnored(listener: (count: number) => void): () => void {
  ignoredListeners.add(listener);
  return () => void ignoredListeners.delete(listener);
}

/** Returns the ids of the reports that were sent. */
export async function sendQueued(userId: number, put: (submissionId: number, body: QueuedPut) => Promise<unknown>): Promise<number[]> {
  const sent: number[] = [];
  for (const id of await queuedIds(userId)) {
    if (getOwner() !== userId) break;
    const key = userKey(userId, `queue:${id}`);
    const queue = await storage.get<QueuedBatch[]>(key);
    if (!queue?.length) continue;
    const { paths, values, na_flags, base_version, form_version } = collapseQueue(queue);
    const cached = await storage.get<{ submission?: { answers?: Answers } }>(userKey(userId, `sub:${id}`));
    const answers: Answers = JSON.parse(JSON.stringify(cached?.submission?.answers ?? {}));
    for (const p of paths) {
      if (p in values) writePath(answers, p, values[p]);
      else removePath(answers, p);
    }
    if (getOwner() !== userId) break;
    try {
      const reply = (await put(id, { answers: answersFor(paths, answers), na_flags, changed_paths: paths, base_version, form_version })) as { rollup_ignored?: unknown[] } | undefined;
      if (reply?.rollup_ignored?.length) ignoredListeners.forEach((tell) => tell(reply.rollup_ignored!.length));
    } catch (error) {
      const status = (error as { status?: number }).status ?? 0;
      // No connection or no server: the rest would fail the same way. Anything else concerns this report only.
      if (status === 0 || status >= 500 || status === 401 || status === 426) break;
      if (isRefusal(status)) {
        await storage.set(userKey(userId, `refused:${id}`), refusedMark((error as { code?: string }).code));
        queueChanged();
      }
      continue;
    }
    // Changes queued while this one was on its way are sent next time.
    await storage.remove(userKey(userId, `refused:${id}`));
    if (JSON.stringify(await storage.get(key)) === JSON.stringify(queue)) await storage.remove(key);
    await noteSynced(userId);
    queueChanged();
    sent.push(id);
  }
  return sent;
}
