import { storage } from './storage';

/**
 * Per-submission offline sync queue. Each entry is one batch of pending edits
 * (dot paths + the values to send). Entries replay in order against
 * PUT submissions/{id} changed_paths when connectivity returns.
 */
export type QueuedBatch = {
  paths: string[];
  /** path → value to write; absent value (missing key) means "delete node". */
  values: Record<string, unknown>;
  na_flags?: Record<string, unknown>;
  base_version: number;
  queued_at: string;
};

const keyFor = (submissionId: number) => `offline:queue:${submissionId}`;

export async function getQueue(submissionId: number): Promise<QueuedBatch[]> {
  return (await storage.get<QueuedBatch[]>(keyFor(submissionId))) ?? [];
}

/** Merge a failed save attempt into the queue (paths are unioned per batch). */
export async function enqueue(submissionId: number, batch: Omit<QueuedBatch, 'queued_at'>): Promise<QueuedBatch[]> {
  const queue = await getQueue(submissionId);
  const last = queue[queue.length - 1];
  if (last && last.base_version === batch.base_version) {
    // Same base — fold into the tail batch so the queue stays compact.
    last.paths = [...new Set([...last.paths, ...batch.paths])];
    for (const p of batch.paths) {
      if (p in batch.values) last.values[p] = batch.values[p];
      else delete last.values[p];
    }
    last.na_flags = batch.na_flags ?? last.na_flags;
    last.queued_at = new Date().toISOString();
  } else {
    queue.push({ ...batch, queued_at: new Date().toISOString() });
  }
  await storage.set(keyFor(submissionId), queue);
  return queue;
}

export async function clearQueue(submissionId: number): Promise<void> {
  await storage.remove(keyFor(submissionId));
}

export async function queueLength(submissionId: number): Promise<number> {
  const q = await getQueue(submissionId);
  return q.reduce((n, b) => n + b.paths.length, 0);
}

/**
 * Rebuild one answers document + changed_paths list out of the whole queue —
 * what a replayed PUT sends. Batches apply in order, later writes win.
 */
export function collapseQueue(queue: QueuedBatch[]): { paths: string[]; values: Record<string, unknown>; na_flags?: Record<string, unknown>; base_version: number } {
  const paths: string[] = [];
  const values: Record<string, unknown> = {};
  let naFlags: Record<string, unknown> | undefined;
  let base = 0;
  for (const batch of queue) {
    base = batch.base_version || base;
    naFlags = batch.na_flags ?? naFlags;
    for (const p of batch.paths) {
      if (!paths.includes(p)) paths.push(p);
      if (p in batch.values) values[p] = batch.values[p];
      else delete values[p];
    }
  }
  return { paths, values, na_flags: naFlags, base_version: base };
}
