/**
 * L320.1 (D2): giving by name stays off the device except for the person filling it. A report whose definition has a
 * giving section is saved only as a draft or a returned report that the person may fill; every other read of it is held
 * in memory only. Reports without one are saved as before. A report with unsent changes keeps its copy (L210).
 * Pure, so Vitest runs it in node.
 */
import { isSent } from '../lib/reportTone';
import type { SectionDef } from '../features/forms/types';
import { cachePut } from './cache';
import { userKey } from './owner';
import { storage } from './storage';

type Copy = { submission?: { status?: string; closed?: string | null; definition?: { sections?: SectionDef[] } } };
type Listed = { data?: { submission_id: number | null; display_status: string }[] };

const COPY_KEY = /^offline:u(\d+):sub:(\d+)$/;

export const holdsGiving = (sections: SectionDef[] | undefined): boolean =>
  !!sections?.some((s) => s.personal_data === 'giving' || holdsGiving(s.block_sections));

/**
 * A draft is only ever shown to its fillers (L199), until My Forms says it has been sent. A returned report is also
 * read by others, so it needs My Forms to list it as still to send by this person.
 */
export async function mayKeep(userId: number, id: number, answer: unknown): Promise<boolean> {
  const submission = (answer as Copy | null)?.submission;
  if (!holdsGiving(submission?.definition?.sections)) return true;
  if ((await storage.get<unknown[]>(userKey(userId, `queue:${id}`)))?.length) return true;
  // L322.2: nobody fills a report of an audited period.
  if (submission?.closed) return false;
  const listed = (await storage.get<Listed>(userKey(userId, 'my-forms')))?.data?.filter((i) => i.submission_id === id) ?? [];
  if (submission?.status === 'draft') return !listed.some((i) => isSent(i.display_status));
  return submission?.status === 'returned' && listed.some((i) => !isSent(i.display_status));
}

/** Saves a report read, or drops the copy that would break the rule. */
export async function keepCopy(key: string | null, answer: unknown, userId: number | null, id: number): Promise<void> {
  if (key === null || userId === null) return;
  try {
    if (await mayKeep(userId, id, answer)) await cachePut(key, answer);
    else await storage.remove(key);
  } catch {
    // cache failures never break the screen
  }
}

/** At start and at each sign-in: every stored copy that breaks the rule goes, whoever's it is. */
export async function sweepCopies(): Promise<void> {
  try {
    for (const key of await storage.keys()) {
      const m = COPY_KEY.exec(key);
      if (m && !(await mayKeep(Number(m[1]), Number(m[2]), await storage.get(key)))) await storage.remove(key);
    }
  } catch {
    // cache failures never break the sign-in
  }
}
