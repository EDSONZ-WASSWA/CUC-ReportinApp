/** A notification and where it opens, pure (no react-native), so it is unit-tested in node. */
export type AppNotification = {
  id: number;
  type: string;
  title: string;
  body: string | null;
  data: { submission_id?: number; delegation_id?: number; announcement_id?: number; [k: string]: unknown } | null;
  read_at: string | null;
  created_at: string;
};

/**
 * Where a notification opens. Report notifications open the report; a granted delegation
 * (D67, sent to the officer who asked) opens Reports, where the district's reports now show
 * who may fill them. Officers have no delegation screen of their own.
 */
export function notificationHref(n: Pick<AppNotification, 'type' | 'data'>): string | null {
  const sid = n.data?.submission_id;
  if (sid) return `/(app)/reports/${sid}`;
  if (n.data?.announcement_id) return `/(app)/announcements?id=${n.data.announcement_id}`;
  if (n.type === 'delegation_granted') return '/(app)/reports';
  return null;
}
