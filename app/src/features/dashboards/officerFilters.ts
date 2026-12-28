/**
 * The officer Home's one filter bar (L222, L230.4), pure: the place (zone, district, church, cascading) and one
 * window of time (a fiscal year, a quarter or a month of it), and the `GET /dashboard` query they make.
 */
import { periodOptions, type FiscalSetting, type PeriodOption } from '../../lib/period-options';

export type OfficerSpan =
  | { kind: 'year' }
  /** A quarterly period of the year, from `context.quarters`. */
  | { kind: 'quarter'; periodId: number }
  /** Calendar month 1 to 12, within the fiscal year. */
  | { kind: 'month'; month: number };

/** `year` is unset until the reader picks a window: the server then answers for its current fiscal year (L232.2). */
export type OfficerFilters = { zoneId?: number; districtId?: number; churchId?: number; year?: number; span: OfficerSpan };

/** The part of `GET /directory/org` the cascade reads. */
export type ZoneTree = readonly { id: number; districts: readonly { id: number }[] }[];

/**
 * The whole conference, the current fiscal year so far. No year is worked out here: the fiscal start month may not
 * have arrived from the config on the first render (L232.2).
 */
export function defaultOfficerFilters(): OfficerFilters {
  return { span: { kind: 'year' } };
}

/** The filters with the year the server answered for (`context.year`), where the reader has picked none. */
export const withYear = (f: OfficerFilters, answered: number | undefined): OfficerFilters =>
  (f.year !== undefined || answered === undefined ? f : { ...f, year: answered });

const window_ = (f: OfficerFilters) => ({ year: f.year, span: f.span });

/** Clearing a level clears the levels below it; so does choosing another one. */
export function chooseZone(f: OfficerFilters, zoneId: number | undefined): OfficerFilters {
  return zoneId === f.zoneId ? f : { ...window_(f), ...(zoneId === undefined ? {} : { zoneId }) };
}

/** A district sets its zone; clearing it keeps the zone. */
export function chooseDistrict(f: OfficerFilters, districtId: number | undefined, zones: ZoneTree): OfficerFilters {
  if (districtId !== undefined && districtId === f.districtId) return f;
  const zoneId = districtId === undefined ? f.zoneId : zones.find((z) => z.districts.some((d) => d.id === districtId))?.id ?? f.zoneId;
  return { ...window_(f), ...(zoneId === undefined ? {} : { zoneId }), ...(districtId === undefined ? {} : { districtId }) };
}

/** A church sets its district and zone; clearing it keeps both. */
export function chooseChurch(f: OfficerFilters, church: { id: number; district_id: number } | undefined, zones: ZoneTree): OfficerFilters {
  if (!church) {
    const { churchId: _cleared, ...rest } = f;
    return rest;
  }
  return { ...chooseDistrict(f, church.district_id, zones), churchId: church.id };
}

/** The months of a fiscal year that have begun. */
export function monthChoices(year: number, today: string, fiscal: FiscalSetting): PeriodOption[] {
  return periodOptions('month', year, fiscal).filter((o) => o.start <= today);
}

const monthOf = (year: number, month: number, fiscal: FiscalSetting): PeriodOption | undefined =>
  periodOptions('month', year, fiscal).find((o) => o.number === month);

/** Another year keeps the month when it has begun there; a quarter belongs to its year, so it goes. */
export function chooseYear(f: OfficerFilters, year: number, today: string, fiscal: FiscalSetting): OfficerFilters {
  if (year === f.year) return f;
  const keep = f.span.kind === 'month' && (monthOf(year, f.span.month, fiscal)?.start ?? '9999') <= today;
  return { ...f, year, span: keep ? f.span : { kind: 'year' } };
}

export const chooseSpan = (f: OfficerFilters, span: OfficerSpan): OfficerFilters => ({ ...f, span });

/** The query of `GET /dashboard`: one `range` for the page, and the deepest places chosen. */
export function officerQuery(f: OfficerFilters, fiscal: FiscalSetting, locale?: string): string {
  const q = new URLSearchParams();
  if (f.span.kind === 'quarter') {
    q.set('range', 'quarter');
    q.set('period', String(f.span.periodId));
  } else if (f.span.kind === 'month') {
    q.set('range', 'month');
    // A month is picked from the answered year's months, so the filters carry that year (withYear).
    q.set('month', (monthOf(f.year!, f.span.month, fiscal)?.start ?? `${f.year}-${String(f.span.month).padStart(2, '0')}`).slice(0, 7));
  } else {
    q.set('range', 'year');
    if (f.year !== undefined) q.set('year', String(f.year));
  }
  if (f.zoneId) q.set('zone', String(f.zoneId));
  if (f.districtId) q.set('district', String(f.districtId));
  if (f.churchId) q.set('church', String(f.churchId));
  if (locale) q.set('locale', locale);
  return q.toString();
}
