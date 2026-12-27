import type { RosterStatus } from './api';

/** The words of a roster district's status pill, from the API status alone (L194.6): Missing only for `missing`, "Not due yet" for `not_due`. */
export function rosterPillKey(status: RosterStatus): string {
  switch (status) {
    case 'on_time': return 'reports.pill_on_time';
    case 'late': return 'reports.pill_late';
    case 'missing': return 'reports.pill_missing';
    case 'not_due': return 'reports.pill_not_due';
    case 'returned': return 'reports.pill_returned';
    default: return 'reports.pill_draft';
  }
}
