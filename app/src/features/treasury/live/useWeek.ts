/**
 * The treasurer's current week: the weekly report of their church, as My Forms lists it (the server is the judge of which).
 * The unsent list leaves out what was sent, so the recent periods of every status are read with it.
 */
import { useConfDate } from '../../../lib/useConfDate';
import { useMyForms, useSubmission } from '../../forms/api';
import { currentWeek } from './model';

export function useWeekReport() {
  const unsent = useMyForms(true);
  const recent = useMyForms(true, true);
  const { today } = useConfDate();
  // Nothing is chosen until both have answered, so an old week is never started while this one loads.
  const list = { ...unsent, isLoading: unsent.isLoading || recent.isLoading };
  const seen = new Set((recent.data ?? []).map((i) => `${i.form.key}:${i.period.id}`));
  const items = list.isLoading ? undefined : [...(recent.data ?? []), ...(unsent.data ?? []).filter((i) => !seen.has(`${i.form.key}:${i.period.id}`))];
  const week = currentWeek(items, today());
  const submission = useSubmission(week?.submission_id ?? null);
  return { list, week, submission };
}
