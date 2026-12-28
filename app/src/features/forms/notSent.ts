/**
 * L208.2: queued reports the server's `GET /my/forms` does not list (an old period, say) still show, under
 * "Not sent". Their title and period come from the copy this device keeps of them.
 */
import { cacheGet, cacheKeys } from '../../offline/cache';
import { queueStates, type QueueState } from '../../offline/queue';
import { label, type MyFormItem, type Submission } from './types';

export type NotSentReport = { id: number; state: QueueState; title: string | null; period: string | null; due_on: string | null };

/** L209.5: the district Home has them inside its reminders card; every other Home view shows the card itself. */
export const homeNeedsNotSentCard = (view: string | undefined, loading: boolean): boolean => !loading && view !== 'district';

export async function notSentReports(listed: Pick<MyFormItem, 'submission_id'>[]): Promise<NotSentReport[]> {
  const known = new Set(listed.map((i) => i.submission_id));
  const missing = Object.entries(await queueStates()).filter(([id]) => !known.has(Number(id)));
  const out = await Promise.all(missing.map(async ([key, state]) => {
    const id = Number(key);
    const cached = (await cacheGet<{ submission?: Submission }>(cacheKeys.submission(id)))?.submission;
    return {
      id,
      state,
      title: cached?.form?.title ? label(cached.form.display_name ?? cached.form.title) : null,
      period: cached?.period?.label ?? null,
      due_on: cached?.period?.due_on ?? null,
    };
  }));
  // Refused first, as everywhere (L207.3).
  return out.sort((a, b) => Number(b.state === 'refused') - Number(a.state === 'refused') || a.id - b.id);
}
