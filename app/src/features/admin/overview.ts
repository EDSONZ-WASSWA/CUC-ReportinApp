import { useQuery } from '@tanstack/react-query';

import { api } from '../../lib/api';
import type { Queues } from './console';

/** GET admin/overview — blocks appear only when the caller holds their permission. */
export type AdminOverview = {
  queues?: Queues;
  attention?: {
    pending_approvals?: number;
    backup_never_downloaded?: boolean;
    backup_days_since_download?: number | null;
    duplicate_pastor_districts?: { id: number; name: string }[];
  };
  users?: { active: number; pending: number };
  teams?: { departments: number; active_delegations: number };
  reference?: { default_currency: string | null };
  comms?: { next_reminder_on: string | null };
  forms?: { published: number; draft_versions: number };
  system?: { last_backup_days: number | null; storage_used_pct: number | null };
};

export function useAdminOverview() {
  return useQuery({
    queryKey: ['admin-overview'],
    queryFn: () => api<AdminOverview>('admin/overview'),
    staleTime: 60_000,
  });
}
