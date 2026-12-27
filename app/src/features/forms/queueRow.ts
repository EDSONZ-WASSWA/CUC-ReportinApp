/** L207.3, pure: what a report with queued changes says in My Forms and on Home, and where it opens. */
import type { QueueState, QueueStates } from '../../offline/queue';
import type { MyFormItem } from './types';

export type QueueRow = { state: QueueState; labelKey: string; tone: 'soon' | 'urgent'; href: string };

export function queueRow(item: Pick<MyFormItem, 'submission_id'>, states: QueueStates): QueueRow | null {
  const state = item.submission_id === null ? undefined : states[item.submission_id];
  if (!state) return null;
  return {
    state,
    labelKey: state === 'refused' ? 'forms.needs_attention' : 'forms.waiting_to_send',
    tone: state === 'refused' ? 'urgent' : 'soon',
    href: `/(app)/forms/${item.submission_id}`,
  };
}
