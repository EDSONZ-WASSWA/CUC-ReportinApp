import { useQuery } from '@tanstack/react-query';

import { api } from '../../lib/api';
import { auditQuery, type AuditActions, type AuditFilters, type AuditPage } from './model';

export function useAuditLog(filters: AuditFilters, page: number) {
  const query = auditQuery(filters, page);
  return useQuery({
    queryKey: ['admin-audit', query],
    queryFn: () => api<AuditPage>(`admin/audit-logs?${query}`),
    placeholderData: (previous) => previous,
  });
}

export function useAuditActions() {
  return useQuery({ queryKey: ['admin-audit-actions'], queryFn: () => api<AuditActions>('admin/audit-logs/actions'), staleTime: 600_000 });
}
