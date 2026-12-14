import { useQuery } from '@tanstack/react-query';

import { api } from '../../lib/api';

/** GET admin/overview — blocks appear only when the caller holds their permission. */
export type AdminOverview = {
  attention?: {
    pending_approvals?: number;
    backup_never_downloaded?: boolean;
    backup_days_since_download?: number | null;
    returned_open?: number;
    duplicate_pastor_districts?: { id: number; name: string }[];
  };
  users?: { active: number; pending: number };
  teams?: { departments: number; active_delegations: number };
  reference?: { default_currency: string | null; targets_year: number; targets_set: boolean };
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
