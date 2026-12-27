/**
 * The report colour rule (L173). One pure function so My Forms, Home reminders and the tests agree:
 * green with a tick when the report is sent; red when it is not sent and seven days or fewer are left
 * (or it is overdue); orange otherwise. `days_left` comes from the server, counted in the conference
 * time zone (D82); the app never reads the device clock for this.
 */
export type ReportTone = 'sent' | 'urgent' | 'soon';

/** Days left at or below which an unsent report turns red (L173). */
export const URGENT_DAYS = 7;

export function reportTone(input: { sent: boolean; daysLeft: number | null | undefined }): ReportTone {
  if (input.sent) return 'sent';
  // Without a server figure the safe reading is "act now", never a calm orange.
  if (input.daysLeft == null) return 'urgent';
  return input.daysLeft <= URGENT_DAYS ? 'urgent' : 'soon';
}

/** A report is sent once the server says so; late sends count as sent. */
export function isSent(displayStatus: string): boolean {
  return displayStatus === 'submitted' || displayStatus === 'late';
}

/** Overdue means the due date has passed (days left below zero). */
export function isOverdue(daysLeft: number | null | undefined): boolean {
  return daysLeft != null && daysLeft < 0;
}
