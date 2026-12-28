import { describe, expect, it } from 'vitest';

import { activeSection, consoleSections, queueItems } from '../src/features/admin/console';
import { canDownload, runErrorKey } from '../src/features/backups/model';
import { mayOpen } from '../src/lib/adminAccess';
import { isConsoleUser } from '../src/lib/nav';

const can = (perms: string[]) => (p: string) => perms.includes(p);
const IT = can(['users.manage', 'users.approve', 'postings.manage', 'edit_requests.decide', 'forms.design', 'structure.manage', 'departments.manage', 'delegations.manage', 'settings.manage', 'reporting_policies.manage', 'currencies.manage', 'audit.view', 'backups.manage', 'data.purge', 'interventions.request', 'support.manage']);

describe('console work queues (L250.1)', () => {
  const all = {
    registrations: 3, edit_requests: 1, postings_to_fix: 4, form_requests: 2, interventions: { pending: 1, live: 0 },
    backups: { failed: false, overdue: true, restore_test_due: true }, support_issues: 2, locked_accounts: 1, deletion_requests: 0,
  };

  it('lists what is waiting, in order, and leaves out what is not', () => {
    const items = queueItems(all);
    expect(items.map((i) => i.key)).toEqual(['registrations', 'edit_requests', 'postings_to_fix', 'form_requests', 'interventions', 'backups', 'support_issues', 'locked_accounts']);
    expect(items[4]!.lines).toEqual([{ key: 'interventions_pending', count: 1 }]);
    expect(items[5]!.lines).toEqual([{ key: 'backup_overdue' }, { key: 'backup_restore_test_due' }]);
  });

  it('links each queue to its page; the support log among them', () => {
    const href = Object.fromEntries(queueItems(all).map((i) => [i.key, i.href]));
    expect(href.registrations).toBe('/(app)/admin/approvals');
    expect(href.locked_accounts).toBe('/(app)/admin/users?locked=1');
    expect(href.support_issues).toBe('/(app)/admin/support');
  });

  it('adds the off-server copy to the backups queue, only for one who holds it', () => {
    const quiet = { failed: false, overdue: false, restore_test_due: false };
    expect(queueItems({ backups: quiet }, { backup_never_downloaded: true })[0]!.lines).toEqual([{ key: 'backup_never_downloaded' }]);
    expect(queueItems({ backups: quiet }, { backup_days_since_download: 9 })[0]!.lines).toEqual([{ key: 'backup_not_downloaded', count: 9 }]);
    expect(queueItems({ backups: quiet }, { backup_days_since_download: 3 })).toEqual([]);
    expect(queueItems({}, { backup_never_downloaded: true })).toEqual([]);
  });

  it('is empty before the answer', () => {
    expect(queueItems(undefined)).toEqual([]);
    expect(queueItems({})).toEqual([]);
  });
});

describe('console sections (L250.2)', () => {
  it('shows the sections with a built screen, in order', () => {
    expect(consoleSections(IT).map((s) => s.key)).toEqual(['accounts', 'postings', 'edit_requests', 'forms', 'structure', 'configuration', 'security', 'audit', 'backups', 'system', 'support', 'interventions']);
  });

  it('shows only the pages a person may open, and each may be opened', () => {
    const some = can(['users.approve', 'currencies.manage']);
    expect(consoleSections(some).map((s) => [s.key, s.links.map((l) => l.href)])).toEqual([
      ['accounts', ['/(app)/admin/approvals']],
      ['configuration', ['/(app)/admin/reference']],
    ]);
    for (const s of consoleSections(IT)) for (const l of s.links) expect(mayOpen(l.href, IT), l.href).toBe(true);
  });

  it('marks the section of the open page', () => {
    const sections = consoleSections(IT);
    expect(activeSection(sections, '/admin/users/44')).toBe('accounts');
    expect(activeSection(sections, '/admin/audit')).toBe('audit');
    expect(activeSection(sections, '/admin/support/12')).toBe('support');
    expect(activeSection(sections, '/admin/system', 'import')).toBe('system');
    expect(activeSection(sections, '/admin')).toBeNull();
  });

  it('is the Home of an IT admin, not of an officer holding one of its permissions', () => {
    expect(isConsoleUser(['it_admin'], IT)).toBe(true);
    expect(isConsoleUser(['president'], IT)).toBe(false);
    expect(isConsoleUser(['it_admin'], can([]))).toBe(false);
  });
});

describe('backups (L242)', () => {
  it('offers only an encrypted, finished file', () => {
    expect(canDownload({ status: 'succeeded', encrypted: true })).toBe(true);
    expect(canDownload({ status: 'succeeded', encrypted: false })).toBe(false);
    expect(canDownload({ status: 'failed', encrypted: true })).toBe(false);
  });

  it('words the refusals of a run it knows', () => {
    expect(runErrorKey('backup_running')).toBe('backups.error.backup_running');
    expect(runErrorKey('forbidden')).toBeNull();
  });
});
