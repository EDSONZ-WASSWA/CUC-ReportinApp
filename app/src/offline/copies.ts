/**
 * L320.1 (D2): giving by name stays off the device except for the person filling it. A report whose definition has a
 * giving section is saved only as a draft or a returned report that the person may fill; every other read of it is held
 * in memory only. Reports without one are saved as before. A report with unsent changes keeps its copy (L210).
 * Pure, so Vitest runs it in node.
 */
import { isSent } from '../lib/reportTone';
import type { MyFormItem, SectionDef, Submission } from '../features/forms/types';
import { cachePut } from './cache';
import { userKey } from './owner';
import { storage } from './storage';

type Copy = { submission?: { status?: string; closed?: string | null; definition?: { sections?: SectionDef[] } } };
type Listed = { data?: { submission_id: number | null; display_status: string }[] };

const COPY_KEY = /^offline:u(\d+):sub:(\d+)$/;

export const holdsGiving = (sections: SectionDef[] | undefined): boolean =>
  !!sections?.some((s) => s.personal_data === 'giving' || holdsGiving(s.block_sections));

/**
 * A giving report is kept only while My Forms lists it as still to send by this person (L323, N1): an ex-treasurer's
 * draft, a sent one and one older than My Forms' window all go. With no My Forms stored yet, a draft is kept (only its
 * fillers are shown one, L199) and a returned report, which others read too, is not.
 */
export async function mayKeep(userId: number, id: number, answer: unknown): Promise<boolean> {
  const submission = (answer as Copy | null)?.submission;
  if (!holdsGiving(submission?.definition?.sections)) return true;
  if ((await storage.get<unknown[]>(userKey(userId, `queue:${id}`)))?.length) return true;
  // L322.2: nobody fills a report of an audited period.
  if (submission?.closed || (submission?.status !== 'draft' && submission?.status !== 'returned')) return false;
  const listed = (await storage.get<Listed>(userKey(userId, 'my-forms')))?.data;
  if (!listed) return submission.status === 'draft';
  return listed.some((i) => i.submission_id === id && !isSent(i.display_status));
}

/**
 * A report just started is given its number in the stored My Forms, as the server will list it, so that its copy is
 * not dropped before My Forms is read again.
 */
export async function noteStarted(userId: number | null, formKey: string, periodId: number, id: number, subject?: Submission['subject']): Promise<void> {
  if (userId === null) return;
  const key = userKey(userId, 'my-forms');
  try {
    const kept = await storage.get<{ data?: Pick<MyFormItem, 'form' | 'period' | 'submission_id' | 'subject'>[] }>(key);
    // L327.3: two churches can hold the same form and period, so the subject counts too when the item has one.
    const of = subject?.type === 'church' || subject?.type === 'district' || subject?.type === 'zone' ? subject[subject.type]?.id : undefined;
    const subjectId = subject?.id ?? of;
    const item = kept?.data?.find((i) => i.form.key === formKey && i.period.id === periodId && i.submission_id === null
      && (i.subject?.id === undefined || subjectId === undefined || (i.subject.type === subject?.type && i.subject.id === subjectId)));
    if (!item) return;
    item.submission_id = id;
    await storage.set(key, kept);
  } catch {
    // cache failures never break the screen
  }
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
