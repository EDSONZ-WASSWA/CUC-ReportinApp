/**
 * The IT admin's console (L250), pure: the work queues from `GET /admin/overview` and the sections.
 * No report content: every entry is a count or a way into a page.
 */
type Can = (permission: string) => boolean;

/** `queues` of the overview: a key appears only when the caller holds its permission. */
export type Queues = {
  registrations?: number;
  edit_requests?: number;
  postings_to_fix?: number;
  form_requests?: number;
  interventions?: { pending: number; live: number };
  backups?: { failed: boolean; overdue: boolean; restore_test_due: boolean };
  support_issues?: number;
  locked_accounts?: number;
  deletion_requests?: number;
};

/** The off-server copy (L242): an overview attention item that belongs on the backups queue. */
export type Download = { backup_never_downloaded?: boolean; backup_days_since_download?: number | null };

export type QueueLine = { key: string; count?: number };
export type QueueItem = { key: string; lines: QueueLine[]; href: string; urgent: boolean };

const COUNTS = [
  // key, page, urgent
  ['registrations', '/(app)/admin/approvals', false],
  ['edit_requests', '/(app)/admin/edit-requests', false],
  ['postings_to_fix', '/(app)/admin/postings', false],
  ['form_requests', '/(app)/admin/forms', false],
  ['interventions', '/(app)/admin/interventions', false],
  ['backups', '/(app)/admin/backups', true],
  ['support_issues', '/(app)/admin/support', false],
  ['locked_accounts', '/(app)/admin/users?locked=1', true],
  ['deletion_requests', '/(app)/admin/deletion-requests', false],
] as const;

/** The queues with something waiting, in L250.1's order. */
export function queueItems(queues: Queues | undefined, download: Download = {}): QueueItem[] {
  if (!queues) return [];
  const out: QueueItem[] = [];
  for (const [key, href, urgent] of COUNTS) {
    let lines: QueueLine[] = [];
    if (key === 'interventions') {
      const v = queues.interventions;
      if (v?.pending) lines.push({ key: 'interventions_pending', count: v.pending });
      if (v?.live) lines.push({ key: 'interventions_live', count: v.live });
    } else if (key === 'backups') {
      const v = queues.backups;
      lines = (['failed', 'overdue', 'restore_test_due'] as const).filter((f) => v?.[f]).map((f) => ({ key: `backup_${f}` }));
      const days = download.backup_days_since_download ?? 0;
      if (v && download.backup_never_downloaded) lines.push({ key: 'backup_never_downloaded' });
      else if (v && days > 7) lines.push({ key: 'backup_not_downloaded', count: days });
    } else if (queues[key]) {
      lines = [{ key, count: queues[key] }];
    }
    if (lines.length) out.push({ key, lines, href, urgent });
  }
  return out;
}

export type ConsoleLink = { labelKey: string; href: string; permissions: readonly string[]; danger?: boolean };
export type ConsoleSection = { key: string; links: ConsoleLink[] };

const link = (labelKey: string, href: string, permissions: readonly string[], danger?: boolean): ConsoleLink => ({ labelKey, href, permissions, danger });

/**
 * L250.2's sections, in its order. A section's first link the person
 * may open is where the side list goes.
 */
const SECTIONS: ConsoleSection[] = [
  { key: 'accounts', links: [
    link('console.link.accounts', '/(app)/admin/users', ['users.manage']),
    link('console.link.registrations', '/(app)/admin/approvals', ['users.approve']),
    link('console.link.deletion_requests', '/(app)/admin/deletion-requests', ['users.manage']),
  ] },
  { key: 'postings', links: [link('console.link.postings', '/(app)/admin/postings', ['postings.manage'])] },
  { key: 'edit_requests', links: [link('console.link.edit_requests', '/(app)/admin/edit-requests', ['edit_requests.decide'])] },
  { key: 'forms', links: [link('console.link.forms', '/(app)/admin/forms', ['forms.design'])] },
  { key: 'structure', links: [
    link('console.link.structure', '/(app)/admin/structure', ['structure.manage']),
    link('console.link.departments', '/(app)/admin/teams?tab=departments', ['departments.manage']),
    link('console.link.zone_leaders', '/(app)/admin/teams?tab=zones', ['users.manage']),
    link('console.link.delegations', '/(app)/admin/teams?tab=delegations', ['delegations.manage']),
  ] },
  { key: 'configuration', links: [
    link('console.link.settings', '/(app)/admin/settings', ['settings.manage']),
    link('console.link.reporting', '/(app)/admin/reporting', ['reporting_policies.manage']),
    link('console.link.currencies', '/(app)/admin/reference', ['currencies.manage']),
    link('console.link.translations', '/(app)/admin/translations', ['settings.manage']),
    link('console.link.terminology', '/(app)/admin/terminology', ['settings.manage']),
  ] },
  { key: 'security', links: [link('console.link.security', '/(app)/admin/security', ['audit.view'])] },
  { key: 'audit', links: [link('console.link.audit', '/(app)/admin/audit', ['audit.view'])] },
  { key: 'backups', links: [link('console.link.backups', '/(app)/admin/backups', ['backups.manage', 'system.portal'])] },
  { key: 'system', links: [
    link('console.link.status', '/(app)/admin/status', ['settings.manage']),
    link('console.link.import', '/(app)/admin/system?tab=import', ['settings.manage']),
    link('console.link.purge', '/(app)/admin/system?tab=support', ['data.purge'], true),
  ] },
  { key: 'support', links: [link('console.link.support', '/(app)/admin/support', ['support.manage'])] },
  { key: 'interventions', links: [link('console.link.interventions', '/(app)/admin/interventions', ['interventions.request'])] },
];

/** The sections a person has at least one page of, with only those pages. */
export function consoleSections(can: Can): ConsoleSection[] {
  return SECTIONS.map((s) => ({ key: s.key, links: s.links.filter((l) => l.permissions.some(can)) })).filter((s) => s.links.length > 0);
}

/** The section the open page belongs to, for the side list; `tab` separates the two on `admin/system`. */
export function activeSection(sections: ConsoleSection[], pathname: string, tab?: string): string | null {
  const clean = (href: string) => href.replace('/(app)', '').split('?')[0]!;
  const tabOf = (href: string) => /[?&]tab=([^&]+)/.exec(href)?.[1];
  const under = (path: string) => pathname === path || pathname.startsWith(`${path}/`);
  const matches = sections.flatMap((s) => s.links.filter((l) => under(clean(l.href))).map((l) => ({ key: s.key, tab: tabOf(l.href) })));
  return (matches.find((m) => m.tab === tab) ?? matches[0])?.key ?? null;
}
