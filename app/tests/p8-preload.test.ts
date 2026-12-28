import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it, vi } from 'vitest';

import { navFor } from '../src/lib/nav';
import { screenPrefetcher } from '../src/lib/prefetchScreens';
import { fillsReports, screensToPreload } from '../src/lib/screenSelection';

const account = (roles: string[], perms: string[]) => {
  const can = (p: string) => perms.includes(p);
  return screensToPreload(navFor({ roles, can }), fillsReports(roles, can)).map((s) => s.replace('/(app)/', '')).sort();
};

const OFFICER = ['reports.view.all', 'reports.export', 'staff.view', 'structure.rename', 'announcements.send'];
const DIRECTOR = ['reports.view.seen_by', 'reports.export', 'announcements.send'];
const PASTOR = ['reports.fill.district', 'reports.view.district', 'reports.export', 'structure.rename'];
const IT = ['staff.view', 'structure.rename', 'structure.manage', 'users.manage', 'users.approve', 'backups.manage', 'announcements.send', 'forms.design'];

describe('the preload by role (L235.1)', () => {
  it('an officer gets the menu and the report page, never the fill screens or the builder', () => {
    expect(account(['president'], OFFICER)).toEqual(['announcements', 'churches', 'dashboard', 'reports', 'reports/[id]', 'staff']);
  });

  it('a director gets Union reports and no Staff', () => {
    expect(account(['departmental_director'], DIRECTOR)).toEqual(['announcements', 'dashboard', 'reports', 'reports/[id]', 'union-reports']);
  });

  it('a pastor gets the fill, preview and report screens, and no Staff', () => {
    expect(account(['district_pastor'], PASTOR)).toEqual(['churches', 'dashboard', 'forms', 'forms/[id]', 'forms/[id]/preview', 'reports', 'reports/[id]']);
  });

  it('the IT admin gets the console entries only', () => {
    expect(account(['it_admin'], IT)).toEqual(['admin', 'announcements', 'approvals', 'backups', 'churches', 'dashboard', 'staff']);
  });

  it('has a script for every screen a menu can name', () => {
    const scripts = fs.readFileSync(path.resolve(__dirname, '../src/lib/screenScripts.ts'), 'utf8');
    const nav = fs.readFileSync(path.resolve(__dirname, '../src/lib/nav.ts'), 'utf8');
    const hrefs = [...nav.matchAll(/href: '([^']+)'/g)].map((m) => m[1]!);
    expect(hrefs.length).toBeGreaterThan(8);
    for (const href of [...hrefs, ...screensToPreload([], true)]) expect(scripts, href).toContain(`'${href}': () => import(`);
  });

  it('fetches what a grown menu adds, and nothing twice', () => {
    const load = vi.fn(async () => undefined);
    const run = screenPrefetcher(load);
    const at = (screens: string[]) => run({ platform: 'web', online: true, signedIn: true, screens });
    at(['a', 'b']);
    at(['a', 'b', 'c']);
    expect(load.mock.calls.map((c) => c[0 as never])).toEqual(['a', 'b', 'c']);
  });
});
