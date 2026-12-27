import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';
import type { Submission } from '../forms/types';

/** A sent church treasury report waiting for the pastor or an associate (L175, `GET /sign-offs/pending`). */
/** `church` on a list row is the church's name (a string); `subject.church` is the object (L175, review fix 5). */
export type PendingSignOff = Submission & { church?: string | null };

export function usePendingSignOffs(enabled = true) {
  return useQuery({
    queryKey: ['sign-offs', 'pending'],
    enabled,
    queryFn: () => api<{ data: PendingSignOff[] }>('sign-offs/pending'),
    select: (d) => d.data,
    staleTime: 60_000,
    retry: false,
  });
}

/** Confirm a report (D3): `POST /submissions/{id}/sign-off`. */
export function useConfirmSignOff() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => api<{ submission: Submission }>(`submissions/${id}/sign-off`, { method: 'POST', body: {} }),
    onSuccess: (d) => {
      qc.setQueryData(['submission', d.submission.id], { submission: d.submission });
      void qc.invalidateQueries({ queryKey: ['sign-offs'] });
      void qc.invalidateQueries({ queryKey: ['submissions'] });
    },
  });
}
