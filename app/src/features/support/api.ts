import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';
import { listQuery, type Issue, type IssuePage, type ListFilters } from './model';

export function useIssues(filters: ListFilters, page: number, enabled = true) {
  const query = listQuery(filters, page);
  return useQuery({
    queryKey: ['support-issues', query],
    enabled,
    queryFn: () => api<IssuePage>(`admin/support-issues?${query}`),
    placeholderData: (previous) => previous,
  });
}

export function useIssue(id: number | null) {
  return useQuery({
    queryKey: ['support-issue', id],
    enabled: id !== null,
    queryFn: () => api<{ issue: Issue }>(`admin/support-issues/${id}`),
    select: (d) => d.issue,
  });
}

export function useSaveIssue(id: number | null) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (body: Record<string, unknown>) =>
      api<{ issue: Issue }>(id === null ? 'admin/support-issues' : `admin/support-issues/${id}`, { method: id === null ? 'POST' : 'PUT', body }),
    onSuccess: () => {
      for (const key of ['support-issues', 'support-issue', 'admin-overview']) void qc.invalidateQueries({ queryKey: [key] });
    },
  });
}
