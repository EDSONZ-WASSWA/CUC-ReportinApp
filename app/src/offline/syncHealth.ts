/**
 * L270.6: how the offline queue of this device is doing, for `POST /me/sync-health`. Counts, ages and an error
 * code only; never anything that is queued. Pure (no React), so Vitest runs it in node.
 */
import { userKey } from './owner';
import { queuedIds } from './person';
import { clearQueue, getQueue, subscribeQueue, type QueuedBatch } from './queue';
import { storage } from './storage';

export type SyncHealth = {
  queued: number;
  oldest_queued_seconds: number | null;
  failed: number;
  last_error_code: string | null;
  last_success_at: string | null;
};

const HOUR_MS = 3_600_000;
const MAX_AGE = 31_536_000;
const CODE = /^[a-z0-9_]{1,60}$/;

const successKey = (userId: number) => userKey(userId, 'sync:last');
const reportedKey = (userId: number) => userKey(userId, 'sync:reported');

/** A queued change reached the server. */
export const noteSynced = (userId: number, at: Date = new Date()): Promise<void> => storage.set(successKey(userId), at.toISOString());

/** A save went through: what was waiting for this report is on the server now. */
export async function settleQueue(submissionId: number, owner: number): Promise<void> {
  if ((await getQueue(submissionId, owner)).length > 0) await noteSynced(owner);
  await clearQueue(submissionId, owner);
}

export async function collectHealth(userId: number, now: number = Date.now()): Promise<SyncHealth> {
  let queued = 0;
  let failed = 0;
  let oldest: number | null = null;
  let lastRefusal: { code: string | null; at: string } | null = null;
  for (const id of await queuedIds(userId)) {
    const queue = (await storage.get<QueuedBatch[]>(userKey(userId, `queue:${id}`))) ?? [];
    if (queue.length === 0) continue;
    // `true` is a refusal without a code.
    const refused = await storage.get<{ code?: string; at?: string } | true>(userKey(userId, `refused:${id}`));
    if (refused) {
      failed++;
      if (refused !== true && (!lastRefusal || (refused.at ?? '') > lastRefusal.at)) lastRefusal = { code: refused.code ?? null, at: refused.at ?? '' };
      continue;
    }
    queued++;
    for (const batch of queue) {
      const at = Date.parse(batch.since ?? batch.queued_at);
      if (Number.isFinite(at)) oldest = oldest === null ? at : Math.min(oldest, at);
    }
  }
  const code = lastRefusal?.code;
  return {
    queued: Math.min(queued, 100_000),
    oldest_queued_seconds: oldest === null ? null : Math.min(MAX_AGE, Math.max(0, Math.floor((now - oldest) / 1000))),
    failed: Math.min(failed, 100_000),
    last_error_code: code && CODE.test(code) ? code : null,
    last_success_at: await storage.get<string>(successKey(userId)),
  };
}

type Reported = { at: number; values: string };
/** What "a value changed" means: the age alone grows all the time, so it is not one. */
const valuesOf = (h: SyncHealth): string => JSON.stringify([h.queued, h.failed, h.last_error_code, h.last_success_at]);

/**
 * Posts the state at start-up and when a value changes, at most once an hour: a change inside the hour is sent when
 * the hour is over. A failed post is tried again at the next change. Returns the function that stops it.
 */
export function startSyncHealth(userId: number, post: (health: SyncHealth) => Promise<unknown>): () => void {
  let stopped = false;
  let timer: ReturnType<typeof setTimeout> | null = null;
  let running: Promise<void> = Promise.resolve();

  const report = async (startUp: boolean): Promise<void> => {
    if (stopped) return;
    if (timer) clearTimeout(timer);
    timer = null;
    const now = Date.now();
    const health = await collectHealth(userId, now);
    const last = await storage.get<Reported>(reportedKey(userId));
    const changed = !last || last.values !== valuesOf(health);
    const wait = last ? last.at + HOUR_MS - now : 0;
    if (stopped || (!changed && !(startUp && wait <= 0))) return;
    if (wait > 0) {
      timer = setTimeout(() => queue(false), wait);
      return;
    }
    try {
      await post(health);
    } catch {
      return;
    }
    await storage.set(reportedKey(userId), { at: now, values: valuesOf(health) });
  };
  const queue = (startUp: boolean): void => {
    running = running.then(() => report(startUp)).catch(() => undefined);
  };

  const unsubscribe = subscribeQueue(() => queue(false));
  queue(true);
  return () => {
    stopped = true;
    if (timer) clearTimeout(timer);
    unsubscribe();
  };
}
