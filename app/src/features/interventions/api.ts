/** `/interventions*` and `GET /admin/report-index` (API_CONTRACT "Phase 9", Interventions). */
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';
import type { PaperModel } from '../forms/paper/types';
import { stateOf, type Intervention } from './model';

export type ReportRow = {
  id: number;
  reference_no: string | null;
  form: { key: string; name: string; display_name?: string | null };
  period: string | null;
  subject: string | null;
  status: string;
};

export type ReportQuery = { reference?: string; form?: string; period?: string; district?: string };

export function useReportIndex(query: ReportQuery | null) {
  return useQuery({
    queryKey: ['report-index', query],
    enabled: query !== null,
    queryFn: () => {
      const q = new URLSearchParams(Object.entries(query ?? {}).filter(([, v]) => v) as [string, string][]).toString();
      return api<{ data: ReportRow[] }>(`admin/report-index${q ? `?${q}` : ''}`);
    },
    select: (d) => d.data,
  });
}

type Page = { data: Intervention[]; meta?: { current_page: number; last_page: number; total: number } };

export function useInterventions(params: { scope: 'mine' | 'to_decide'; status?: string }, enabled = true) {
  return useInfiniteQuery({
    queryKey: ['interventions', params.scope, params.status ?? 'all'],
    enabled,
    initialPageParam: 1,
    queryFn: ({ pageParam }) => api<Page>(`interventions?scope=${params.scope}${params.status ? `&status=${params.status}` : ''}&page=${pageParam}`),
    getNextPageParam: (last) => (last.meta && last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
  });
}

/** The card's counts (L258.1): requests waiting for the caller, and grants still open on their reports. */
export function useCardCounts(enabled: boolean) {
  const waiting = useQuery({
    queryKey: ['interventions', 'waiting-count'],
    enabled,
    queryFn: () => api<Page>('interventions?scope=to_decide&status=pending&per_page=1'),
    select: (d) => d.meta?.total ?? 0,
  });
  // "approved" still lists a grant that ran out until the nightly task marks it, so the rows are counted.
  const live = useQuery({
    queryKey: ['interventions', 'live-count'],
    enabled,
    queryFn: () => api<Page>('interventions?scope=to_decide&status=approved'),
    select: (d) => d.data.filter((i) => stateOf(i) === 'live').length,
  });
  return { waiting: waiting.data ?? 0, live: live.data ?? 0 };
}

export function useIntervention(id: number | null, everyMs?: number) {
  return useQuery({
    queryKey: ['interventions', 'one', id],
    enabled: id !== null,
    staleTime: 0,
    refetchInterval: everyMs,
    queryFn: () => api<{ intervention: Intervention }>(`interventions/${id}`),
    select: (d) => d.intervention,
  });
}

export function useViews(id: number | null) {
  return useQuery({
    queryKey: ['interventions', 'views', id],
    enabled: id !== null,
    queryFn: () => api<{ data: { at: string; by: { id: number; name: string } | null; format: 'report' | 'paper' }[] }>(`interventions/${id}/views`),
    select: (d) => d.data,
  });
}

/**
 * The paper of a live grant (L245.3). Every call is a look the server records, so it is asked once per opening
 * and never again by itself; nothing of it is kept once the screen is left.
 */
export function useInterventionPaper(id: number, locale: string | undefined, enabled: boolean) {
  return useQuery({
    queryKey: ['intervention-paper', id, locale ?? 'en'],
    enabled,
    gcTime: 0,
    staleTime: Infinity,
    retry: false,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
    queryFn: async () => {
      const { paper } = await api<{ paper: PaperModel }>(`interventions/${id}/paper${locale ? `?locale=${locale}` : ''}`);
      // Nothing that opens the report outside the grant, whatever the answer carries (L256.10).
      return { ...paper, qr: null, verify: null, footer: { ...paper.footer, verify: null } };
    },
  });
}

export type Decision =
  | { id: number; action: 'approve'; hours: number }
  | { id: number; action: 'refuse'; note: string }
  | { id: number; action: 'revoke' | 'withdraw' };

export function useDecide() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, action, ...body }: Decision) => api(`interventions/${id}/${action}`, { method: 'POST', body }),
    onSettled: () => {
      void qc.invalidateQueries({ queryKey: ['interventions'] });
      void qc.invalidateQueries({ queryKey: ['admin-overview'] });
    },
  });
}

export function useAskAccess() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (body: { submission_id: number; reason: string }) => api('interventions', { method: 'POST', body }),
    onSettled: () => void qc.invalidateQueries({ queryKey: ['interventions'] }),
  });
}
