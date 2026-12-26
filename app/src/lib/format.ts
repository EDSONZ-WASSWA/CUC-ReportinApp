/** Date helpers. Luganda has no ICU locale on most devices, so it formats as English; English is en-GB (24 h). */
const localeFor = (lang?: string) => (lang === 'lg' || lang === 'en' || !lang ? 'en-GB' : lang);

/** "23 Dec 2026, 14:05" from an ISO timestamp; returns the input if it is not a date. */
export function formatDateTime(iso: string | null | undefined, lang?: string, timeZone?: string): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  const opts: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false };
  try {
    return d.toLocaleString(localeFor(lang), timeZone ? { ...opts, timeZone } : opts);
  } catch {
    return d.toLocaleString(localeFor(lang), opts); // an unknown zone name falls back to the device zone
  }
}

/**
 * "2026-12-26": the calendar day of an ISO timestamp in the conference's time zone (not the UTC day, so a
 * report sent at 01:00 EAT shows its own date). A value that is not a timestamp (a plain date) is returned as is.
 */
export function formatDay(iso: string | null | undefined, timeZone?: string): string {
  if (!iso) return '';
  if (/^\d{4}-\d{2}-\d{2}$/.test(iso)) return iso;
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso.slice(0, 10);
  try {
    return new Intl.DateTimeFormat('sv-SE', { year: 'numeric', month: '2-digit', day: '2-digit', ...(timeZone ? { timeZone } : {}) }).format(d);
  } catch {
    return d.toISOString().slice(0, 10);
  }
}
