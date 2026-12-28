import { describe, expect, it } from 'vitest';

import { mayOpen } from '../src/lib/adminAccess';

const can = (perms: string[]) => (p: string) => perms.includes(p);
const OFFICER = can(['reports.view.all', 'reports.export', 'giving.view', 'staff.view', 'structure.rename', 'forms.request', 'announcements.send', 'reminders.send', 'targets.manage', 'interventions.decide']);
const DIRECTOR = can(['reports.view.seen_by', 'reports.export', 'forms.request', 'announcements.send', 'interventions.decide']);
const PASTOR = can(['reports.fill.district', 'reports.view.district', 'reports.export', 'giving.view', 'treasurers.approve', 'structure.rename']);
const IT = can(['staff.view', 'structure.rename', 'structure.manage', 'users.manage', 'users.approve', 'postings.manage', 'departments.manage', 'forms.design', 'announcements.send', 'delegations.manage', 'audit.view', 'settings.manage', 'currencies.manage', 'backups.manage', 'data.purge']);

const CONSOLE = [
  '/admin', '/admin/users', '/admin/teams', '/admin/structure', '/admin/settings', '/admin/translations',
  '/admin/terminology', '/admin/reference', '/admin/system', '/admin/forms', '/admin/forms/youth_q',
  '/approvals', '/backups',
];

describe('admin pages (G8, L228)', () => {
  it('refuses officers, directors and pastors every console page', () => {
    for (const who of [OFFICER, DIRECTOR, PASTOR]) {
      for (const path of CONSOLE) expect(mayOpen(path, who), path).toBe(false);
    }
  });

  it('officers keep targets.manage, and no screen opens for it', () => {
    expect(mayOpen('/admin/reference?tab=targets', OFFICER)).toBe(false);
    expect(mayOpen('/(app)/admin/reference', can(['targets.manage']))).toBe(false);
  });

  it('opens every console page to the IT admin', () => {
    for (const path of CONSOLE) expect(mayOpen(path, IT), path).toBe(true);
  });

  it('opens a page on its own permission only, and an unknown admin page to console users', () => {
    const designer = can(['forms.design']);
    expect(mayOpen('/admin/forms/x', designer)).toBe(true);
    expect(mayOpen('/admin/users', designer)).toBe(false);
    expect(mayOpen('/admin/new-page', IT)).toBe(true);
    expect(mayOpen('/admin/new-page', OFFICER)).toBe(false);
  });

  it('leaves every other page alone', () => {
    for (const path of ['/dashboard', '/(app)/reports/4', '/staff', '/announcements', '/reviews/forms/3']) {
      expect(mayOpen(path, OFFICER), path).toBe(true);
    }
  });
});
