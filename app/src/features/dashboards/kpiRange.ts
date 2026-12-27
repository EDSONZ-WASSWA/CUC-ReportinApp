/** KPI range state (L169): each card has its own menu; "Year so far" is the default. */
export type KpiRange = 'month' | 'quarter' | 'ytd';
export const KPI_RANGES: readonly KpiRange[] = ['month', 'quarter', 'ytd'];
export const DEFAULT_KPI_RANGE: KpiRange = 'ytd';

/** Cards that carry their own range: membership, baptisms, tithe, reports submitted. */
export const KPI_KEYS = ['membership', 'baptisms', 'tithe', 'reports_submitted'] as const;
export type KpiKey = (typeof KPI_KEYS)[number];
export type KpiRanges = Record<KpiKey, KpiRange>;

export function defaultRanges(): KpiRanges {
  return { membership: DEFAULT_KPI_RANGE, baptisms: DEFAULT_KPI_RANGE, tithe: DEFAULT_KPI_RANGE, reports_submitted: DEFAULT_KPI_RANGE };
}

export function setRange(state: KpiRanges, key: KpiKey, range: KpiRange): KpiRanges {
  return state[key] === range ? state : { ...state, [key]: range };
}

/** The distinct ranges the cards ask for: the API takes one range per request. */
export function distinctRanges(state: KpiRanges): KpiRange[] {
  return KPI_RANGES.filter((r) => Object.values(state).includes(r));
}

/** Trend ranges (L170): last 4 quarters (default), last 8 quarters, or one year. */
export type TrendRange = '4q' | '8q' | `year:${number}`;
export const DEFAULT_TREND: TrendRange = '4q';
export function trendOptions(years: number[]): TrendRange[] {
  return ['4q', '8q', ...[...years].sort((a, b) => b - a).map((y) => `year:${y}` as const)];
}
