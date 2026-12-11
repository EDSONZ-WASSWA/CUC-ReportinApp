import { useQuery } from '@tanstack/react-query';

import { api } from '../../lib/api';

export type Dashboard = {
  role_view: 'district' | 'zone' | 'conference' | 'department' | 'delegated';
  period_summaries: {
    form_key: string; form_title: string; period_label: string; due_on: string;
    expected: number; submitted: number; late: number; overdue: number;
  }[];
  kpis: { key: string; label: string; value: number | null; previous: number | null; unit: string | null }[];
  districts?: { id: number; name: string; submitted: number; expected: number; overdue: number }[];
  peers?: { district: string; membership: number }[];
  membership_trend?: { period_id: number; label: string; value: number }[];
};

export function useDashboard() {
  return useQuery({
    queryKey: ['dashboard'],
    queryFn: () => api<Dashboard>('dashboard'),
  });
}
