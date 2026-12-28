import { useQuery } from '@tanstack/react-query';

import { useLocaleParam } from '../../hooks/use-locale';
import { api } from '../../lib/api';
import type { HomeCard } from '../builder/api';
import { DEFAULT_KPI_RANGE, KPI_KEYS, type KpiRange, type KpiRanges, type TrendRange } from './kpiRange';
import { formName } from '../../lib/formName';

/** L169: every KPI says which range it covers and which cycle it came from, so a quarterly figure can be marked. */
export type Kpi = {
  key: string; label: string; value: number | null; previous: number | null; unit: string | null; spark?: number[];
  range?: KpiRange;
  from?: string | null;
  to?: string | null;
  as_of?: string | null;
  source_cycle?: 'monthly' | 'quarterly' | 'biannual' | string | null;
  /** L223, conference view: what the figure covers; `available: false` where one church has no figure. */
  place?: { type: PlaceLevel; id: number | null; name: string | null };
  available?: boolean;
  /** L223.4, the tithe card. */
  target?: { amount: number; received: number; pct: number } | null;
};

export type PlaceLevel = 'conference' | 'zone' | 'district' | 'church';
export type YearChoice = { year: number; label: string; starts_on: string; ends_on: string };
export type QuarterChoice = { id: number; label: string; starts_on: string; ends_on: string };

export type StatusCounts = { on_time: number; late: number; missing: number; not_due?: number };

/** L168: the three extra statistic cards (API_CONTRACT Phase 6). */
export type DashboardExtra = {
  membership_growth?: {
    opening: number | null; closing: number | null; net: number | null;
    gains: Record<string, number>;
    losses: Record<string, number>;
  } | null;
  tithe_per_member?: {
    level?: 'church' | 'district';
    average: number | null;
    by: { id: number; name: string; tithe?: number; membership?: number; per_member: number | null }[];
  } | null;
  tithe_ratios?: {
    received: number; remitted: number; remitted_pct: number | null;
    target: number | null; target_received?: number | null; target_pct: number | null;
  } | null;
};

/** L177: one district of the zone view and the state of each form it has for the period. */
export type DistrictFormStatus = {
  district: { id: number; name: string };
  forms: { key: string; title: string; period?: { id: number; label: string; due_on?: string } | null; submission_id?: number | null; status: 'on_time' | 'late' | 'missing' | 'not_due' | 'sent' | string }[];
};

export type Dashboard = {
  role_view: 'district' | 'zone' | 'conference' | 'department' | 'delegated';
  context?: {
    period: { id: number; label: string } | null;
    zone: { id: number; code: string; name: string; type?: 'zone' | 'station' } | null;
    periods: { id: number; label: string }[];
    zones: { id: number; code: string; name: string }[];
    /** L198: the views the caller may switch between. */
    views?: string[];
    /** L222, L230.4: the place chosen, and the window's year with the choices of years and quarters. */
    level?: PlaceLevel;
    district?: { id: number; name: string } | null;
    church?: { id: number; name: string } | null;
    year?: number;
    years?: YearChoice[];
    quarters?: QuarterChoice[];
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
  /** On the department view a figure whose form the caller may not see is null (L198). */
  trend?: { period_id: number; label: string; membership: number | null; baptisms: number | null }[];
  submission_status?: {
    form_key: string; form_title: string; display_name?: string | null; period_label: string; due_on: string;
    expected: number; on_time: number; late: number; missing: number;
    /** L171: reports not yet due are left out of the donut and named in a small line. */
    not_due?: number;
    /** L230.1: waived subjects, in none of the counts above. */
    waived?: number;
    /** L171, L188: the range and window counted. */
    range?: KpiRange;
    from?: string | null;
    to?: string | null;
    by_zone: { zone_id: number; code: string; name: string; expected: number; on_time: number; late: number; missing: number }[];
    by_form?: { form_key: string; form_title: string; display_name?: string | null; expected: number; on_time: number; late: number; missing: number }[];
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
  /** L198, department view: none of the caller's units owns a published form. */
  empty?: boolean;
  /** L198: the five latest sent reports of the own unit. */
  latest?: LatestReport[];
};

export type LatestReport = {
  id: number;
  reference_no: string | null;
  form: { key: string; title: string };
  period: { id: number; label: string; ends_on: string };
  subject: { type: 'district' | 'zone' | 'church'; id: number; name: string };
  zone: { id: number; name: string; type: string } | null;
  submitted_at: string | null;
  /** App only (D53). */
  display_status: 'submitted' | 'late';
};

export type DashboardParams = {
  period?: number;
  zone?: number;
  scope?: 'district' | 'zone' | 'department';
  /** L169: the range of the KPI cards in this response (default year so far). */
  range?: KpiRange;
  /** YYYY-MM, used with range=month. */
  month?: string;
  /** L170. */
  trendRange?: TrendRange;
  /** L169: one range per KPI card (`range_<kpi>`); the contract takes them in one request. */
  ranges?: KpiRanges;
};

function dashboardPath(params: DashboardParams | undefined, locale: string | undefined): string {
  const qs = new URLSearchParams();
  if (params?.period) qs.set('period', String(params.period));
  if (params?.zone) qs.set('zone', String(params.zone));
  if (params?.scope) qs.set('scope', params.scope);
  // `range` drives the status donut. A card that sits on another range would follow it, so every card
  // sends its own `range_<kpi>` whenever the donut's range is not the default.
  const donut = params?.range ?? DEFAULT_KPI_RANGE;
  if (donut !== DEFAULT_KPI_RANGE) qs.set('range', donut);
  const cards = params?.ranges;
  if (cards) {
    for (const k of KPI_KEYS) if (cards[k] !== DEFAULT_KPI_RANGE || donut !== DEFAULT_KPI_RANGE) qs.set(`range_${k}`, cards[k]);
  }
  // One anchor month for every range that needs it; none when a past period anchors the cards (L188).
  if (params?.month && (donut === 'month' || (cards && KPI_KEYS.some((k) => cards[k] === 'month')))) qs.set('month', params.month);
  if (params?.trendRange) qs.set('trend_range', params.trendRange);
  // The Home cards and labels come in the reader's language (D43); a language switch refetches.
  if (locale) qs.set('locale', locale);
  return qs.size ? `dashboard?${qs.toString()}` : 'dashboard';
}

const keyFor = (params: DashboardParams | undefined, locale: string | undefined) =>
  ['dashboard', params?.period ?? null, params?.zone ?? null, params?.scope ?? null, locale ?? null,
    params?.range ?? null, params?.month ?? null, params?.trendRange ?? null, params?.ranges ? KPI_KEYS.map((k) => params.ranges![k]).join(',') : null] as const;

export function useDashboard(params?: DashboardParams) {
  const locale = useLocaleParam();
  return useQuery({
    queryKey: keyFor(params, locale),
    queryFn: () => api<Dashboard>(dashboardPath(params, locale)),
  });
}

/** The officer Home (L222): `query` from `officerQuery`; every card and chart redraws on this one key. */
export function useOfficerDashboard(query: string, trendRange: TrendRange) {
  const path = `dashboard?${query}&trend_range=${encodeURIComponent(trendRange)}`;
  return useQuery({ queryKey: ['dashboard', 'officer', path], queryFn: () => api<Dashboard>(path) });
}

/** The KPI of a card: the base word ("membership", "baptisms", "tithe", "reports_submitted") matches the server's key by prefix. */
export function pickKpi(kpis: Kpi[] | undefined, word: string): Kpi | undefined {
  return (kpis ?? []).find((k) => k.key === word || k.key.startsWith(`${word}_`));
}

/** The status rows carry the paper title in `form_title` and the list name beside it (L213.1). */
export const statusFormName = (row: { form_title: string; display_name?: string | null }): string =>
  formName({ title: row.form_title, display_name: row.display_name });
