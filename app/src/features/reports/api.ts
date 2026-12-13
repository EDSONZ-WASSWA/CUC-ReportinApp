import { keepPreviousData, useQuery } from '@tanstack/react-query';

import { api } from '../../lib/api';
import type { Submission } from '../forms/types';

export type ReportFilters = {
  form?: string;
  period?: number;
  year?: number;
  zone?: number;
  district?: number;
  status?: string;
  late?: boolean;
};

function filterParams(filters: ReportFilters): URLSearchParams {
  const params = new URLSearchParams();
  for (const [k, v] of Object.entries(filters)) {
    if (v !== undefined && v !== null && v !== '') params.set(k, String(v));
  }

  return params;
}

export function useSubmissions(filters: ReportFilters, page = 1, enabled = true) {
  const params = filterParams(filters);
  params.set('page', String(page));
  return useQuery({
    queryKey: ['submissions', filters, page],
    enabled,
    placeholderData: keepPreviousData,
    queryFn: () =>
      api<{ data: Submission[]; meta: { current_page: number; last_page: number; total: number } }>(
        `submissions?${params.toString()}`,
      ),
  });
}

export type ReportGroup = {
  key: string;
  label: string | null;
  sort: number;
  count: number;
  children: ReportGroup[];
  submissions: Submission[];
};

/** Department → zone → church tree for officers; zone → church for departmentals. */
export function useGroupedSubmissions(filters: ReportFilters, enabled = true) {
  const params = filterParams(filters);
  params.set('grouped', '1');
  return useQuery({
    queryKey: ['submissions-grouped', filters],
    enabled,
    placeholderData: keepPreviousData,
    queryFn: () => api<{ groups: ReportGroup[]; total: number }>(`submissions?${params.toString()}`),
  });
}

export function useFormsList() {
  return useQuery({
    queryKey: ['forms'],
    queryFn: () => api<{ data: { key: string; title?: string; name?: string; cycle?: string }[] }>('forms'),
    select: (d) => d.data,
    staleTime: 300_000,
  });
}
