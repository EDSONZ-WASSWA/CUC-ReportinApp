import { describe, expect, it } from 'vitest';

import { MAX_TABS, navFor, splitTabs } from '../src/lib/nav';

const PASTOR = ['reports.fill.district', 'reports.fill.church', 'reports.view.district', 'reports.export', 'giving.view', 'treasurers.approve', 'structure.rename'];
const OFFICER = ['reports.view.all', 'reports.export', 'giving.view', 'staff.view', 'structure.rename', 'forms.request', 'announcements.send', 'reminders.send', 'targets.manage', 'settings.manage'];
const DEPARTMENTAL = ['reports.view.seen_by', 'reports.export', 'forms.request', 'announcements.send'];
const TREASURER = ['reports.fill.church', 'reports.view.church', 'reports.export', 'giving.view'];
const IT = ['staff.view', 'structure.rename', 'structure.manage', 'users.manage', 'users.approve', 'postings.manage', 'departments.manage', 'forms.design', 'announcements.send', 'reminders.send', 'settings.manage', 'backups.manage', 'audit.view'];

const labels = (roles: string[], perms: string[]) => navFor({ roles, can: (p) => perms.includes(p) }).map((i) => i.labelKey.replace('nav.', ''));

describe('navFor', () => {
  it('pastors and associates: Home, My Forms, Reports, Churches', () => {
    expect(labels(['district_pastor'], PASTOR)).toEqual(['home', 'my_forms', 'reports', 'churches', 'treasurer_approvals']);
    expect(labels(['associate_pastor'], PASTOR)).toEqual(['home', 'my_forms', 'reports', 'churches', 'treasurer_approvals']);
  });
  it('departmental directors: Home, My Reports, Union reports, Announcements (L197, L200)', () => {
    expect(labels(['departmental_director'], DEPARTMENTAL)).toEqual(['home', 'my_reports', 'union_reports', 'announcements']);
  });
  it('a director without reports.export has no Union reports', () => {
    expect(labels(['departmental_director'], DEPARTMENTAL.filter((p) => p !== 'reports.export'))).toEqual(['home', 'my_reports', 'announcements']);
  });
  it('a director who also pastors follows the view: the pastor menu in the district view, the director menu in the department view', () => {
    const who = { roles: ['district_pastor', 'departmental_director'], can: (p: string) => [...PASTOR, ...DEPARTMENTAL].includes(p) };
    const at = (view: 'district' | 'department') => navFor({ ...who, view }).map((i) => i.labelKey.replace('nav.', ''));
    expect(at('district')).toEqual(['home', 'my_forms', 'reports', 'churches', 'treasurer_approvals', 'announcements']);
    expect(at('department')).toEqual(['home', 'my_reports', 'union_reports', 'announcements']);
  });
  it('officers (L23): Home, My Reports, Churches, Staff, Announcements; no Approvals or Admin', () => {
    for (const role of ['president', 'executive_secretary', 'executive_treasurer']) {
      expect(labels([role], OFFICER)).toEqual(['home', 'my_reports', 'churches', 'staff', 'announcements', 'targets']);
    }
  });
  it('an officer never gets Approvals or Admin even holding those permissions', () => {
    const l = labels(['president'], [...OFFICER, 'users.approve', 'users.manage', 'backups.manage']);
    expect(l).not.toContain('approvals');
    expect(l).not.toContain('admin');
    expect(l).not.toContain('backups');
  });
  it('church treasurers (L311): Home, This Sabbath, Declaration, Givers, History', () => {
    expect(labels(['church_treasurer'], TREASURER)).toEqual(['home', 'this_sabbath', 'declaration', 'givers', 'history']);
  });
  it('IT admin: the console is Home; approvals and backups are inside it (L250.3)', () => {
    expect(labels(['it_admin'], IT)).toEqual(['home', 'churches', 'staff', 'announcements']);
  });
  it('system owner holds no reports.view permission: the console is their Home until the owner portal (phase 10)', () => {
    expect(labels(['system_owner'], ['audit.view'])).toEqual(['home']);
    expect(navFor({ roles: ['system_owner'], can: (p) => p === 'audit.view' })[0]!.href).toBe('/(app)/admin');
  });
  it('Reports needs a reports permission, in every branch', () => {
    expect(labels(['it_admin'], IT)).not.toContain('reports');
    expect(labels(['district_pastor'], ['structure.rename'])).not.toContain('reports');
    expect(labels(['president'], ['staff.view'])).not.toContain('my_reports');
    expect(labels(['departmental_director'], ['announcements.send'])).not.toContain('my_reports');
  });
  it('a delegated user can fill forms and sees Reports only with a view permission', () => {
    expect(labels(['delegated_user'], [])).toEqual(['home', 'my_forms']);
    expect(labels(['delegated_user'], ['reports.view.church'])).toEqual(['home', 'my_forms', 'reports']);
  });
  it('Notifications and Profile are never menu entries', () => {
    for (const [roles, perms] of [[['district_pastor'], PASTOR], [['president'], OFFICER], [['it_admin'], IT]] as const) {
      const l = labels([...roles], [...perms]);
      expect(l).not.toContain('notifications');
      expect(l).not.toContain('profile');
    }
  });
  it('staff entry needs staff.view', () => {
    expect(labels(['president'], OFFICER.filter((p) => p !== 'staff.view'))).not.toContain('staff');
  });
});

describe('splitTabs', () => {
  it('keeps up to five entries as tabs', () => {
    const items = navFor({ roles: ['president'], can: (p) => OFFICER.includes(p) && p !== 'targets.manage' });
    expect(items).toHaveLength(MAX_TABS);
    expect(splitTabs(items)).toEqual({ tabs: items, more: [] });
  });
  it('moves the rest under More when there are more than five', () => {
    const items = navFor({ roles: ['it_admin'], can: (p) => IT.includes(p) });
    const { tabs, more } = splitTabs(items);
    expect(tabs).toHaveLength(MAX_TABS - 1);
    expect([...tabs, ...more]).toEqual(items);
    expect(more.length).toBe(items.length - (MAX_TABS - 1));
  });
});

describe('showsContinueButton', () => {
  it('is hidden on the fill screen so it never covers the Next button', async () => {
    const { showsContinueButton } = await import('../src/lib/nav');
    expect(showsContinueButton('/forms/12')).toBe(false);
    expect(showsContinueButton('/reports')).toBe(false);
    expect(showsContinueButton('/sign-off')).toBe(false);
    expect(showsContinueButton('/forms/new')).toBe(false);
    expect(showsContinueButton('/')).toBe(true);
    expect(showsContinueButton('/reports/12')).toBe(false);
    expect(showsContinueButton('/my-forms')).toBe(true);
  });
});

describe('navFor phase 6 (L175, L177)', () => {
  const ZONE = ['reports.fill.zone', 'reports.view.zone', 'reports.export', 'announcements.send', 'structure.rename'];
  it('a zone leader in the zone view loses My Forms', () => {
    const who = { roles: ['zone_leader', 'district_pastor'], can: (p: string) => [...PASTOR, ...ZONE].includes(p) };
    expect(navFor({ ...who, view: 'district' }).map((i) => i.labelKey)).toContain('nav.my_forms');
    expect(navFor({ ...who, view: 'zone' }).map((i) => i.labelKey)).not.toContain('nav.my_forms');
  });
  it('the zone view shows My Forms only when a zone-level report is listed (L185)', () => {
    const who = { roles: ['zone_leader', 'district_pastor'], can: (p: string) => [...PASTOR, ...ZONE].includes(p) };
    expect(navFor({ ...who, view: 'zone', zoneForms: true }).map((i) => i.labelKey)).toContain('nav.my_forms');
    expect(navFor({ ...who, view: 'zone', zoneForms: false }).map((i) => i.labelKey)).not.toContain('nav.my_forms');
    const zoneOnly = { roles: ['zone_leader'], can: (p: string) => ZONE.includes(p), view: 'zone' as const };
    expect(navFor({ ...zoneOnly, zoneForms: true }).map((i) => i.labelKey)).toContain('nav.my_forms');
  });
  it('a station director has Home, Reports and Announcements only, never My Forms', () => {
    const l = navFor({ roles: ['zone_leader'], station: true, can: (p) => ZONE.includes(p) && p !== 'announcements.send' }).map((i) => i.labelKey.replace('nav.', ''));
    expect(l).toEqual(['home', 'reports', 'announcements']);
  });
  it('Waiting for your confirmation shows for pastors and associates only when the list is not empty', () => {
    const can = (p: string) => PASTOR.includes(p);
    for (const role of ['district_pastor', 'associate_pastor']) {
      expect(navFor({ roles: [role], can, signOffPending: true }).map((i) => i.labelKey)).toContain('nav.sign_off');
      expect(navFor({ roles: [role], can, signOffPending: false }).map((i) => i.labelKey)).not.toContain('nav.sign_off');
    }
    expect(navFor({ roles: ['church_treasurer'], can: (p) => TREASURER.includes(p), signOffPending: true }).map((i) => i.labelKey)).not.toContain('nav.sign_off');
  });
});
