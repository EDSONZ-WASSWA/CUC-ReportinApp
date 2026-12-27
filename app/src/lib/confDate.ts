/**
 * Dates in the conference's time zone and the app's language (L187), pure. A plain date ("2027-01-05") has no time
 * zone and is never shifted; an instant is shown in the conference zone. "Today" is the conference's today, never the
 * device's. Date arithmetic runs on Y-m-d strings through Date.UTC, so a zone ahead of UTC cannot move a day.
 */
export const FALLBACK_TZ = 'UTC';

/** Luganda has no ICU locale on most devices, so it formats as English; English is en-GB (24 h). */
export const localeFor = (lang?: string): string => (lang === 'lg' || lang === 'en' || !lang ? 'en-GB' : lang);

const YMD = /^(\d{4})-(\d{2})-(\d{2})/;

function utcNoon(ymd: string): Date | null {
  const m = YMD.exec(ymd);
  return m ? new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]), 12)) : null;
}

/** The conference's calendar day of an instant, as "YYYY-MM-DD". */
export function ymdInZone(at: Date | number | string, tz: string = FALLBACK_TZ): string {
  const d = new Date(at);
  try {
    return new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
  } catch {
    return d.toISOString().slice(0, 10);
  }
}

export const todayIn = (tz?: string, now: Date | number = Date.now()): string => ymdInZone(now, tz);

export function addDaysYmd(ymd: string, days: number): string {
  const d = utcNoon(ymd);
  if (!d) return ymd;
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

/** Whole days from `from` to `to` (both Y-m-d); negative when `to` is earlier. */
export function daysBetweenYmd(from: string, to: string): number {
  const a = utcNoon(from);
  const b = utcNoon(to);
  return a && b ? Math.round((b.getTime() - a.getTime()) / 86_400_000) : 0;
}

/** "5 Jan" or "5 Jan 2027" for a Y-m-d date or an instant. */
export function formatDay(value: string | null | undefined, lang?: string, tz?: string, withYear = false): string {
  if (!value) return '';
  const opts: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short', ...(withYear ? { year: 'numeric' } : {}) };
  const plain = /^\d{4}-\d{2}-\d{2}$/.test(value);
  const d = plain ? utcNoon(value) : new Date(value);
  if (!d || Number.isNaN(d.getTime())) return value;
  try {
    return d.toLocaleDateString(localeFor(lang), { ...opts, timeZone: plain ? 'UTC' : tz ?? FALLBACK_TZ });
  } catch {
    return d.toLocaleDateString(localeFor(lang), opts);
  }
}

/** "December" or "Dec" for a month number (1-12). */
export function monthName(year: number, month: number, lang?: string, long = false): string {
  return new Date(Date.UTC(year, month - 1, 1, 12)).toLocaleDateString(localeFor(lang), { month: long ? 'long' : 'short', timeZone: 'UTC' });
}

/** The conference's current year and month. */
export function currentMonthIn(tz?: string, now: Date | number = Date.now()): { year: number; month: number } {
  const ymd = todayIn(tz, now);
  return { year: Number(ymd.slice(0, 4)), month: Number(ymd.slice(5, 7)) };
}

/** Days from the conference's today to a Y-m-d due date, used only when the server sent no `days_left`. */
export function daysLeftFrom(dueOn: string, tz?: string, now: Date | number = Date.now()): number {
  return daysBetweenYmd(todayIn(tz, now), dueOn.slice(0, 10));
}
