/**
 * L206: a person's queued changes are sent when that person is signed in, without waiting for each report to be
 * opened. Only the owner's queue is read, and sending stops as soon as the owner changes. What the server will
 * not take (a conflict, a closed report) stays queued for the fill screen to show.
 */
import { editedPaths } from '../features/forms/calculatedPaths';
import { answersFor } from '../features/forms/naFlags';
import { removePath, writePath } from '../features/forms/paths';
import type { Answers, Submission } from '../features/forms/types';
import { getOwner, userKey } from './owner';
import { queuedIds } from './person';
import { collapseQueue, isRefusal, queueChanged, type QueuedBatch } from './queue';
import { storage } from './storage';

export type QueuedPut = {
  answers: unknown;
  na_flags?: Record<string, unknown>;
  changed_paths: string[];
  base_version: number;
  form_version?: number;
};

/** How a report that was sent in the meantime takes its queue once it is open again (L208.1). */
export type SentReportIo = {
  get: (submissionId: number) => Promise<{ submission: Pick<Submission, 'status' | 'can'> }>;
  edit: (submissionId: number, body: Omit<QueuedPut, 'form_version'>) => Promise<unknown>;
};

const statusOf = (error: unknown): number => (error as { status?: number }).status ?? 0;

/** Returns the ids of the reports that were sent. */
export async function sendQueued(
  userId: number,
  put: (submissionId: number, body: QueuedPut) => Promise<unknown>,
  sentReport?: SentReportIo,
): Promise<number[]> {
  const sent: number[] = [];
  for (const id of await queuedIds(userId)) {
    if (getOwner() !== userId) break;
    const key = userKey(userId, `queue:${id}`);
    const queue = await storage.get<QueuedBatch[]>(key);
    if (!queue?.length) continue;
    const { paths, values, na_flags, base_version, form_version } = collapseQueue(queue);
    const cached = await storage.get<{ submission?: { answers?: Answers; definition?: Submission['definition'] } }>(userKey(userId, `sub:${id}`));
    const answers: Answers = JSON.parse(JSON.stringify(cached?.submission?.answers ?? {}));
    for (const p of paths) {
      if (p in values) writePath(answers, p, values[p]);
      else removePath(answers, p);
    }
    if (getOwner() !== userId) break;
    const body = { answers: answersFor(paths, answers), na_flags, changed_paths: paths, base_version };
    let failure: { error: unknown } | null = null;
    try {
      await put(id, { ...body, form_version });
    } catch (error) {
      failure = { error };
    }
    // A sent report refuses a draft save. Open again (inside its window or on a grant), it takes the queue as an edit.
    if (failure && sentReport && isRefusal(statusOf(failure.error))) {
      try {
        const { submission } = await sentReport.get(id);
        if (getOwner() !== userId) break;
        if (submission.status === 'submitted' && submission.can?.edit === true) {
          const typed = editedPaths(cached?.submission?.definition?.sections, paths);
          // The queued base_version goes as it is: if anyone changed the report since, the server refuses and the person reviews.
          await sentReport.edit(id, { ...body, changed_paths: typed.length > 0 ? typed : paths });
          failure = null;
        }
      } catch (error) {
        failure = { error };
      }
    }
    if (failure) {
      const status = statusOf(failure.error);
      // No connection or no server: the rest would fail the same way. Anything else concerns this report only.
      if (status === 0 || status >= 500 || status === 401) break;
      if (isRefusal(status)) {
        await storage.set(userKey(userId, `refused:${id}`), true);
        queueChanged();
      }
      continue;
    }
    // Changes queued while this one was on its way are sent next time.
    await storage.remove(userKey(userId, `refused:${id}`));
    if (JSON.stringify(await storage.get(key)) === JSON.stringify(queue)) await storage.remove(key);
    queueChanged();
    sent.push(id);
  }
  return sent;
}
