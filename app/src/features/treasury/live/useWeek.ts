/** The treasurer's current week: the weekly report of their church, as My Forms lists it (the server is the judge of which). */
import { useMyForms, useSubmission } from '../../forms/api';
import { currentWeek } from './model';

export function useWeekReport() {
  const list = useMyForms(true);
  const week = currentWeek(list.data);
  const submission = useSubmission(week?.submission_id ?? null);
  return { list, week, submission };
}
