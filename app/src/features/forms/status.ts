import { Colors } from '../../constants/theme';
import type { DisplayStatus } from './types';

const MAP: Record<DisplayStatus, { label: string; fg: string; bg: string }> = {
  draft: { label: 'Draft', fg: Colors.inkSoft, bg: 'rgba(61,81,102,0.12)' },
  due_soon: { label: 'Due soon', fg: Colors.warning, bg: 'rgba(178,106,0,0.12)' },
  overdue: { label: 'Overdue', fg: Colors.danger, bg: 'rgba(179,38,30,0.12)' },
  submitted: { label: 'Submitted', fg: Colors.success, bg: 'rgba(30,127,92,0.12)' },
  late: { label: 'Late', fg: Colors.warning, bg: 'rgba(178,106,0,0.14)' },
  returned: { label: 'Returned', fg: Colors.danger, bg: 'rgba(179,38,30,0.14)' },
  not_started: { label: 'Not started', fg: Colors.inkSoft, bg: 'rgba(61,81,102,0.08)' },
};

export function statusBadge(status: DisplayStatus) {
  return MAP[status] ?? MAP.not_started;
}
