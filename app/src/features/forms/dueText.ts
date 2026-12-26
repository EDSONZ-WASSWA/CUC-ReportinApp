import type { TFunction } from 'i18next';

/** The words for a report's days left (server `days_left`, D82). `t` is i18next's. */
export function dueText(t: TFunction, daysLeft: number | null | undefined): string {
  if (daysLeft == null) return '';
  if (daysLeft < 0) return t('forms.days_overdue', { count: Math.abs(daysLeft) });
  if (daysLeft === 0) return t('forms.due_today');
  return t('forms.days_left', { count: daysLeft });
}

/** "5 Jan" in the reader's locale. */
export function shortDate(iso: string): string {
  return new Date(`${iso.slice(0, 10)}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
}
