/**
 * L219.2: the drafts and returned reports due next are stored while online, so the fill screen and the preview
 * open them with no connection. Stored by the same read-through the fill screen uses, so always under the person
 * who asked (L206, L210.1). Free of React and Expo imports, so Vitest runs it in node.
 */
import { askSession, readThrough } from '../../lib/askSession';
import { cacheGet, cacheKeys } from '../../offline/cache';
import { keepCopy } from '../../offline/copies';
import { reminders } from './myFormsModel';
import type { MyFormItem } from './types';

/** Kept small for a phone plan. */
const MOST_URGENT = 10;

/** The drafts and returned reports among the ten most urgent: overdue first, then due soonest. */
export function chooseForOffline(items: MyFormItem[]): (MyFormItem & { submission_id: number })[] {
  return reminders(items)
    .slice(0, MOST_URGENT)
    .filter((i): i is MyFormItem & { submission_id: number } => i.submission_id !== null);
}

export type OfflineDeps = {
  getToken: () => Promise<string | null>;
  online: () => Promise<boolean>;
  fetchReport: (id: number) => Promise<{ submission: { answers_version?: number } }>;
};

/** L318: a read made to fill the store says so, and is audited as "stored for offline". It never widens who may read. */
export const storeReadPath = (id: number): string => `submissions/${id}?for=offline`;

/** One at a time. It stops with no connection, at the first request that fails to arrive, and when the session changes. */
export async function storeForOffline(items: MyFormItem[], deps: OfflineDeps): Promise<void> {
  const asked = await askSession(deps.getToken);
  if (!asked.token || asked.owner === null) return;
  for (const item of chooseForOffline(items)) {
    if (!(await deps.online()) || !(await asked.unchanged())) return;
    const id = item.submission_id;
    const kept = await cacheGet<{ submission?: { answers_version?: number } }>(cacheKeys.submission(id));
    // The same version is here already. A list without `answers_version` says nothing, so the report is read again.
    if (item.answers_version !== undefined && kept?.submission?.answers_version === item.answers_version) continue;
    try {
      await readThrough(deps.getToken, () => cacheKeys.submission(id), () => deps.fetchReport(id), (key, answer, owner) => keepCopy(key, answer, owner, id));
    } catch (error) {
      // Refused for this one report: the others are still tried.
      const status = (error as { status?: number }).status;
      if (status === 0 || status === 401) return;
    }
  }
}
