/**
 * The officer Home's one filter bar (L222), pure: the place (zone, district, church, cascading) and one window
 * of time (a fiscal year, a quarter or a month of it). Not yet tied to the query: the API names come with the
 * contract.
 */
import { safeLocale } from '../../lib/calendar';
import { fiscalYearOf, periodOptions, type FiscalSetting, type PeriodOption } from '../../lib/period-options';

export type OfficerSpan =
  | { kind: 'year' }
  /** Quarter 1 to 4 of the fiscal year. */
  | { kind: 'quarter'; quarter: number }
  /** Calendar month 1 to 12, within the fiscal year. */
  | { kind: 'month'; month: number };

export type OfficerFilters = { zoneId?: number; districtId?: number; churchId?: number; year: number; span: OfficerSpan };

/** The part of `GET /directory/org` the cascade reads. */
export type ZoneTree = readonly { id: number; districts: readonly { id: number }[] }[];

/** The whole conference, the current fiscal year so far. */
export function defaultOfficerFilters(today: string, fiscal: FiscalSetting): OfficerFilters {
  return { year: fiscalYearOf(today, fiscal), span: { kind: 'year' } };
}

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

function periodOf(year: number, span: OfficerSpan, fiscal: FiscalSetting): PeriodOption {
  const found = span.kind === 'quarter'
    ? periodOptions('quarter', year, fiscal).find((o) => o.number === span.quarter)
    : span.kind === 'month'
      ? periodOptions('month', year, fiscal).find((o) => o.number === span.month)
      : undefined;
  return found ?? periodOptions('year', year, fiscal)[0]!;
}

/** First and last day of the window; a window still running ends today ("so far"). */
export function officerWindow(f: Pick<OfficerFilters, 'year' | 'span'>, today: string, fiscal: FiscalSetting): { from: string; to: string } {
  const p = periodOf(f.year, f.span, fiscal);
  return { from: p.start, to: today >= p.start && today < p.end ? today : p.end };
}

/** The quarters and months of a year that have begun. */
export function spanChoices(year: number, today: string, fiscal: FiscalSetting): { quarters: PeriodOption[]; months: PeriodOption[] } {
  const begun = (o: PeriodOption) => o.start <= today;
  return { quarters: periodOptions('quarter', year, fiscal).filter(begun), months: periodOptions('month', year, fiscal).filter(begun) };
}

/** Another year keeps the quarter or month when it has begun there, else shows the whole year. */
export function chooseYear(f: OfficerFilters, year: number, today: string, fiscal: FiscalSetting): OfficerFilters {
  if (year === f.year) return f;
  const span: OfficerSpan = f.span.kind !== 'year' && periodOf(year, f.span, fiscal).start <= today ? f.span : { kind: 'year' };
  return { ...f, year, span };
}

export const chooseSpan = (f: OfficerFilters, span: OfficerSpan): OfficerFilters => ({ ...f, span });

/** "2026", or the span it covers where the fiscal year does not start in January: "Jul 2026 – Jun 2027". */
export function fiscalYearLabel(year: number, fiscal: FiscalSetting, language = 'en'): string {
  const { start, end } = periodOptions('year', year, fiscal)[0]!;
  if (start.endsWith('-01-01')) return String(year);
  const month = new Intl.DateTimeFormat(safeLocale(language), { month: 'short', year: 'numeric', timeZone: 'UTC' });
  const of = (iso: string) => month.format(new Date(`${iso}T00:00:00Z`));
  return `${of(start)} – ${of(end)}`;
}
