import { useQueries, useQuery } from '@tanstack/react-query';

import { useLocaleParam } from '../../hooks/use-locale';
import { api } from '../../lib/api';
import type { HomeCard } from '../builder/api';
import { DEFAULT_KPI_RANGE, KPI_RANGES, type KpiRange, type KpiRanges, type TrendRange } from './kpiRange';

/** L169: every KPI says which range it covers and which cycle it came from, so a quarterly figure can be marked. */
export type Kpi = {
  key: string; label: string; value: number | null; previous: number | null; unit: string | null; spark?: number[];
  range?: KpiRange;
  as_of?: string | null;
  source_cycle?: 'monthly' | 'quarterly' | 'biannual' | string | null;
};

export type StatusCounts = { on_time: number; late: number; missing: number; not_due?: number };

/** L168: the three extra statistic cards (API_CONTRACT Phase 6). */
export type DashboardExtra = {
  membership_growth?: {
    opening: number | null; closing: number | null; net: number | null;
    gains: { key: string; label: string; value: number }[];
    losses: { key: string; label: string; value: number }[];
  } | null;
  tithe_per_member?: {
    average: number | null;
    churches: { church_id: number; name: string; per_member: number; received?: number; members?: number }[];
  } | null;
  tithe_sent?: {
    received: number; remitted: number; remitted_pct: number | null;
    target: number | null; target_pct: number | null;
  } | null;
};

/** L177: one district of the zone view and the state of each form it has for the period. */
export type DistrictFormStatus = {
  district: { id: number; name: string };
  forms: { key: string; title: string; status: 'on_time' | 'late' | 'missing' | 'not_due' | 'sent' | string }[];
};

export type Dashboard = {
  role_view: 'district' | 'zone' | 'conference' | 'department' | 'delegated';
  context?: {
    period: { id: number; label: string } | null;
    zone: { id: number; code: string; name: string; type?: 'zone' | 'station' } | null;
    periods: { id: number; label: string }[];
    zones: { id: number; code: string; name: string }[];
    /** L170: years the trend can show, newest first. */
    trend_years?: number[];
  };
  period_summaries: {
    form_key: string; form_title: string; period_label: string; due_on: string;
    expected: number; submitted: number; late: number; overdue: number;
  }[];
  kpis: Kpi[];
  districts?: { id: number; name: string; submitted: number; expected: number; overdue: number }[];

  membership_trend?: { period_id: number; label: string; value: number }[];
  trend?: { period_id: number; label: string; membership: number; baptisms: number }[];
  submission_status?: {
    form_key: string; form_title: string; period_label: string; due_on: string;
    expected: number; on_time: number; late: number; missing: number;
    /** L171: reports not yet due are left out of the donut and named in a small line. */
    not_due?: number;
    by_zone: { zone_id: number; code: string; name: string; expected: number; on_time: number; late: number; missing: number }[];
    by_form?: { form_key: string; form_title: string; expected: number; on_time: number; late: number; missing: number }[];
    by_department?: ({ key: string; name: string } & Required<StatusCounts>)[];
    spark?: number[];
  };
  tithe_by_zone?: { zone_id: number; code: string; name: string; received: number; remitted: number }[];
  membership_by_zone?: { zone_id: number; code: string; name: string; membership: number; share_pct: number }[];
  tithe_by_church?: { church_id: number; name: string; received: number; remitted: number }[];
  membership_by_church?: { church_id: number; name: string; membership: number }[];
  tithe_by_district?: { district_id: number; name: string; received: number; remitted: number }[];
  membership_by_district?: { district_id: number; name: string; membership: number }[];
  district_status?: DistrictFormStatus[];
  extra?: DashboardExtra;
  /** D41: the department's chosen Home statistics, only for role_view 'department'. */
  home_stats?: HomeCard[];
};

export type DashboardParams = {
  period?: number;
  zone?: number;
  scope?: 'district' | 'zone';
  /** L169: the range of the KPI cards in this response (default year so far). */
  range?: KpiRange;
  /** YYYY-MM, used with range=month. */
  month?: string;
  /** L170. */
  trendRange?: TrendRange;
};

function dashboardPath(params: DashboardParams | undefined, locale: string | undefined): string {
  const qs = new URLSearchParams();
  if (params?.period) qs.set('period', String(params.period));
  if (params?.zone) qs.set('zone', String(params.zone));
  if (params?.scope) qs.set('scope', params.scope);
  if (params?.range && params.range !== DEFAULT_KPI_RANGE) qs.set('range', params.range);
  if (params?.range === 'month' && params.month) qs.set('month', params.month);
  if (params?.trendRange) qs.set('trend_range', params.trendRange);
  // The Home cards and labels come in the reader's language (D43); a language switch refetches.
  if (locale) qs.set('locale', locale);
  return qs.size ? `dashboard?${qs.toString()}` : 'dashboard';
}

const keyFor = (params: DashboardParams | undefined, locale: string | undefined) =>
  ['dashboard', params?.period ?? null, params?.zone ?? null, params?.scope ?? null, locale ?? null,
    params?.range ?? null, params?.range === 'month' ? params.month ?? null : null, params?.trendRange ?? null] as const;

export function useDashboard(params?: DashboardParams) {
  const locale = useLocaleParam();
  return useQuery({
    queryKey: keyFor(params, locale),
    queryFn: () => api<Dashboard>(dashboardPath(params, locale)),
  });
}

/**
 * L169: each KPI card has its own range, the API takes one range per request. The main response covers year
 * so far; one more request is made for each other range a card asks for (never more than two).
 */
export function useKpiRanges(base: DashboardParams, ranges: KpiRanges, month: string, enabled: boolean) {
  const locale = useLocaleParam();
  const wanted = KPI_RANGES.filter((r) => r !== DEFAULT_KPI_RANGE && Object.values(ranges).includes(r));
  const results = useQueries({
    queries: wanted.map((r) => {
      const p: DashboardParams = { ...base, trendRange: undefined, range: r, month };
      return { queryKey: keyFor(p, locale), enabled, queryFn: () => api<Dashboard>(dashboardPath(p, locale)) };
    }),
  });
  const out: Partial<Record<KpiRange, Kpi[]>> = {};
  wanted.forEach((r, i) => { out[r] = results[i]?.data?.kpis; });
  return out;
}

/** The KPI of a card: the base word ("membership", "baptisms", "tithe", "reports_submitted") matches the server's key by prefix. */
export function pickKpi(kpis: Kpi[] | undefined, word: string): Kpi | undefined {
  return (kpis ?? []).find((k) => k.key === word || k.key.startsWith(`${word}_`));
}
