/**
 * L235.1: which screens' scripts are fetched ahead (L217.2), pure: those of the person's own menu, and for one who
 * fills reports the fill, preview and report screens. Nobody downloads a screen they cannot reach.
 */
const FILL_SCREENS = ['/(app)/forms', '/(app)/forms/[id]', '/(app)/forms/[id]/preview', '/(app)/reports/[id]'];
const REPORTS = '/(app)/reports';

export function screensToPreload(menu: readonly { href: string }[], filler: boolean): string[] {
  const screens = new Set(menu.map((i) => i.href));
  // A report opens from Reports, so its page belongs to that entry.
  if (screens.has(REPORTS)) screens.add(`${REPORTS}/[id]`);
  // The console is Home: its old address still leads there (a failed screen's Home button goes to it).
  if (screens.has('/(app)/admin')) screens.add('/(app)/dashboard');
  if (filler) for (const s of FILL_SCREENS) screens.add(s);
  return [...screens];
}

/** Whether the person fills reports, at any level or by delegation. */
export const fillsReports = (roles: readonly string[], can: (permission: string) => boolean): boolean =>
  can('reports.fill.district') || can('reports.fill.zone') || can('reports.fill.church') || roles.includes('delegated_user');
