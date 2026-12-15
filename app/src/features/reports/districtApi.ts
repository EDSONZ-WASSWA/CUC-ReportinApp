import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';

export type MonthSummary = {
  month: number;
  label: string;
  period_id: number;
  status: string;
  submitted_at: string | null;
  is_late: boolean;
  due_on: string;
};

export type DistrictOverview = {
  zone: { id: number; name: string };
  district: { id: number; name: string };
  pastors: { name: string; position: string }[];
  church_count: number;
  month: { year: number; number: number; label: string };
  submission: { id: number; status: string; display_status: string; completeness_pct: number } | null;
  filled_churches: number;
  due_on: string;
  days_left: number;
  waived: boolean;
  months: MonthSummary[];
};

export function useDistrictOverview(districtId: number | undefined, month: string) {
  return useQuery({
    queryKey: ['district-overview', districtId, month],
    enabled: districtId != null,
    queryFn: () => api<DistrictOverview>(`districts/${districtId}/overview?month=${month}`),
  });
}

export type GridColumn = {
  key: string;
  label: { en: string; lg?: string };
  label_source?: string;
  type: string;
  required: boolean;
  running_total?: boolean;
  read_only?: boolean;
  calc?: string;
  total?: string;
};

export type GridChurch = {
  church_id: number;
  name: string;
  type: string;
  members: number | null;
  tithe_ytd: number | null;
  baptisms_ytd: number | null;
  status: 'not_started' | 'in_progress' | 'filled';
  completeness_pct: number;
};

export type ChurchGrid = {
  submission: { id: number; status: string; display_status: string; submitted_at: string | null; is_late: boolean } | null;
  columns: GridColumn[];
  churches: GridChurch[];
  totals: { members: number; tithe_ytd: number; baptisms_ytd: number; filled_count: number; church_count: number };
  can_fill: boolean;
};

export function useChurchGrid(districtId: number | undefined, month: string) {
  return useQuery({
    queryKey: ['church-grid', districtId, month],
    enabled: districtId != null,
    queryFn: () => api<ChurchGrid>(`districts/${districtId}/church-grid?month=${month}`),
  });
}

export type QuarterFormRow = {
  form: { key: string; title: string };
  submission_id: number | null;
  display_status: string;
  completeness_pct: number;
  due_on: string;
  blocked: boolean;
};

export type QuarterData = {
  period_id: number;
  label: string;
  submitted: number;
  total: number;
  missing_months: { month: number; label: string; period_id: number }[];
  forms: QuarterFormRow[];
};

export function useQuarterForms(districtId: number | undefined, year: number, quarter: number, enabled = true) {
  return useQuery({
    queryKey: ['district-quarter', districtId, year, quarter],
    enabled: enabled && districtId != null,
    queryFn: () => api<QuarterData>(`districts/${districtId}/quarter?year=${year}&quarter=${quarter}`),
  });
}

export type ChurchMonthlyColumn = GridColumn & {
  value: number | null;
  prev_value: number | null;
  delta: number | null;
};

export type ChurchMonthly = {
  submission: { id: number; status: string; answers_version: number };
  church: { id: number; name: string; type: string };
  position: { index: number; total: number };
  next_church: { id: number; name: string } | null;
  columns: ChurchMonthlyColumn[];
  column_groups: { label?: { en: string }; keys?: string[] }[];
  row_status: 'not_started' | 'in_progress' | 'filled';
  completeness_pct: number;
  period: { id: number; label: string; due_on: string };
  can_fill: boolean;
};

export function useChurchMonthly(districtId: number | undefined, churchId: number | undefined, month: string) {
  return useQuery({
    queryKey: ['church-monthly', districtId, churchId, month],
    enabled: districtId != null && churchId != null,
    queryFn: () => api<ChurchMonthly>(`districts/${districtId}/churches/${churchId}/monthly?month=${month}`),
  });
}

type PatchResult = { row_status: string; completeness_pct: number; answers_version: number };

/** Autosave one church's row values; optionally mark it filled. */
export function usePatchChurchMonthly(districtId: number | undefined, churchId: number | undefined, month: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (body: { values: Record<string, number | null>; mark_filled?: boolean }) =>
      api<PatchResult>(`districts/${districtId}/churches/${churchId}/monthly`, {
        method: 'PATCH',
        body: { ...body, month },
      }),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['church-monthly', districtId, churchId] });
      void client.invalidateQueries({ queryKey: ['church-grid', districtId] });
      void client.invalidateQueries({ queryKey: ['district-overview', districtId] });
    },
  });
}

/** Submit the whole month's church grid (declaration confirmed). */
export function useSubmitChurchGrid(districtId: number | undefined, month: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: () =>
      api<{ status: string; reference_no: string }>(`districts/${districtId}/church-grid/submit`, {
        method: 'POST',
        body: { month, declaration: true },
      }),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['church-grid', districtId] });
      void client.invalidateQueries({ queryKey: ['district-overview', districtId] });
    },
  });
}
