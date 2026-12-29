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
  if (Number.isInteger(sid)) return `/(app)/reports/${sid}`;
  const aid = n.data?.announcement_id;
  if (Number.isInteger(aid)) return `/(app)/announcements?id=${aid}`;
  if (n.type === 'delegation_granted') return '/(app)/reports';
  // Phase 9. A push carries `data` alone, so `session_id` and `change` are read too.
  const change = n.data?.change;
  if (typeof change === 'string') {
    return `/(app)/profile?tab=${change === 'posting_changed' ? 'overview' : 'security'}`;
  }
  if (n.type === 'security_new_device' || Number.isInteger(n.data?.session_id)) return '/(app)/profile?tab=security';
  return null;
}

/** Where a tapped push notification opens (L203.4): the push carries the in-app notification's `data` only. */
export function pushHref(data: unknown): string | null {
  if (!data || typeof data !== 'object') return null;
  return notificationHref({ type: '', data: data as AppNotification['data'] });
}
