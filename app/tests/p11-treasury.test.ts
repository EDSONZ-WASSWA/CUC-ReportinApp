import { describe, expect, it } from 'vitest';

import type { FormDefinition } from '../src/features/forms/types';
import { rowsOf } from '../src/features/treasury/live/rows';
import {
  currentWeek, definitionPart, formatDecimal, giverText, isAuditorHome, isTreasurerHome, matchGivers,
  mayDecideMerges, mayOpenRegister, mayProposeMerges, maySeeGiverNames, sumDecimals, summariseWeek, type Giver,
} from '../src/features/treasury/live/model';
import { targetColumns, validAmount } from '../src/features/treasury/live/targets';
import { mayOpen } from '../src/lib/adminAccess';
import { navFor } from '../src/lib/nav';

const can = (perms: string[]) => (p: string) => perms.includes(p);
const GIVING = can(['givers.view', 'givers.manage', 'givers.merge.confirm']);
const D2 = ['church_treasurer', 'district_pastor', 'associate_pastor', 'president', 'executive_secretary', 'executive_treasurer', 'church_auditor'];

describe('D2: giving by name', () => {
  it('opens to the D2 roles and auditors who hold givers.view', () => {
    for (const role of D2) expect(maySeeGiverNames([role], GIVING), role).toBe(true);
  });
  it('never opens without the permission, whatever the role', () => {
    for (const role of [...D2, 'departmental_director', 'zone_leader', 'delegated_user']) {
      expect(maySeeGiverNames([role], can(['giving.view', 'reports.view.all'])), role).toBe(false);
    }
  });
  it('never opens to an IT admin or a system owner, even holding the permission (D69)', () => {
    for (const role of ['it_admin', 'system_owner']) {
      expect(maySeeGiverNames([role], GIVING)).toBe(false);
      expect(maySeeGiverNames([role, 'district_pastor'], GIVING)).toBe(false);
      expect(mayOpenRegister([role], GIVING)).toBe(false);
      expect(mayProposeMerges([role], GIVING)).toBe(false);
      expect(mayDecideMerges([role], GIVING)).toBe(false);
    }
  });
  it('merges also need their own permission', () => {
    const view = can(['givers.view']);
    expect(mayProposeMerges(['church_treasurer'], view)).toBe(false);
    expect(mayDecideMerges(['district_pastor'], view)).toBe(false);
  });
  it('an assignment screen is no door to the givers: auditors.assign alone opens neither givers nor the register', () => {
    expect(maySeeGiverNames(['it_admin'], can(['auditors.assign', 'givers.rights.log']))).toBe(false);
  });
  it('writes a removed or loose giver without a name', () => {
    const words = { loose: 'Loose cash', removed: 'Name removed' };
    expect(giverText({ anonymised: true, name: 'x' }, words)).toBe('Name removed');
    expect(giverText({ loose: true }, words)).toBe('Loose cash');
    expect(giverText(12, words)).toBeNull();
  });
  it('leaves merged and anonymised givers out of the type-ahead', () => {
    const base = { church_id: 1, gender: 'F' as const };
    const givers: Giver[] = [
      { ...base, id: 1, name: 'Nakato Grace' },
      { ...base, id: 2, name: 'Nakato Graçe', merged_into: { id: 1, name: null } },
      { ...base, id: 3, name: 'Nakato Ruth', anonymised: true },
    ];
    expect(matchGivers('grace nak', givers).map((g) => g.id)).toEqual([1]);
    expect(matchGivers('  ', givers)).toEqual([]);
  });
});

describe('money without floats', () => {
  it('rounds and groups decimal strings', () => {
    expect(formatDecimal('1250000.0000', 0)).toBe('1,250,000');
    expect(formatDecimal('9999999999999.9999', 2)).toBe('10,000,000,000,000.00');
    expect(formatDecimal('-0.0040', 2)).toBe('0.00');
    expect(formatDecimal(null, 0)).toBe('—');
  });
  it('adds exactly', () => {
    expect(sumDecimals(['0.1000', '0.2000', null, ''])).toBe('0.3000');
    expect(sumDecimals(['12345678901234.5000', 1])).toBe('12345678901235.5000');
  });
});

describe('the weekly report is read from its definition', () => {
  const definition = {
    filler: 'treasury',
    sections: [
      { key: 'book', layout: 'repeating_table', columns: [{ key: 'giver', type: 'giver' }, { key: 'a', type: 'money', total: 'sum' }, { key: 'b', type: 'money', total: 'sum' }, { key: 't', type: 'calculated', total: 'sum' }] },
      { key: 'decl', layout: 'fields', page_break_before: true },
    ],
  } as unknown as FormDefinition;

  it('sums the typed money columns and counts each giver once', () => {
    const week = summariseWeek(definition, { book: [{ giver: { giver_id: 1 }, a: 100, t: 100 }, { giver: { giver_id: 1 }, a: 50 }, { giver: { loose: true }, b: 5 }] });
    expect(week?.total).toBe('155.0000');
    expect(week?.givers).toBe(1);
    expect(week?.funds.map((f) => f.key)).toEqual(['a', 'b']);
  });
  it('splits at the page break', () => {
    expect(definitionPart(definition, 1).sections.map((s) => s.key)).toEqual(['book']);
    expect(definitionPart(definition, 2).sections.map((s) => s.key)).toEqual(['decl']);
  });
  it('takes the earliest open week, else the newest', () => {
    const item = (display_status: string, due_on: string) => ({ form: { cycle: 'weekly' }, display_status, period: { due_on } });
    expect(currentWeek([item('draft', '2027-01-16'), item('draft', '2027-01-09')])?.period.due_on).toBe('2027-01-09');
    expect(currentWeek([item('submitted', '2027-01-09'), item('submitted', '2027-01-16')])?.period.due_on).toBe('2027-01-16');
  });
});

describe('workspace rows and targets', () => {
  it('spreads figure maps into columns and hides ids', () => {
    const { columns, rows } = rowsOf({ data: [{ church: { id: 1, name: 'A' }, church_id: 1, totals: { tithe: '1.0000' } }] });
    expect(columns).toEqual(['church', 'tithe']);
    expect(rows[0].tithe).toBe('1.0000');
    expect(rowsOf(undefined)).toEqual({ columns: [], rows: [] });
  });
  it('offers only columns prefilled from a target', () => {
    const definition = { sections: [{ key: 's', layout: 'church_table', columns: [{ key: 'x', prefill: 'target' }, { key: 'y' }] }, { key: 'f', layout: 'table', columns: [{ key: 'z', prefill: 'target' }] }] } as unknown as FormDefinition;
    expect(targetColumns(definition).map((c) => c.key)).toEqual(['x']);
    expect(validAmount('1500.25')).toBe(true);
    expect(validAmount('-1')).toBe(false);
    expect(validAmount('1e5')).toBe(false);
  });
});

describe('who reaches the phase 11 screens', () => {
  const menu = (roles: string[], perms: string[]) => navFor({ roles, can: can(perms) }).map((i) => i.labelKey.replace('nav.', ''));

  it('gives a treasurer or an auditor with another post that post\'s menu', () => {
    expect(isTreasurerHome(['church_treasurer'])).toBe(true);
    expect(isTreasurerHome(['church_treasurer', 'district_pastor'])).toBe(false);
    expect(isAuditorHome(['church_auditor'])).toBe(true);
    expect(isAuditorHome(['church_auditor', 'it_admin'])).toBe(false);
  });
  it('auditors: Home and Findings', () => {
    expect(menu(['church_auditor'], ['audit.findings.raise', 'givers.view'])).toEqual(['home', 'findings']);
  });
  it('guards the pages by permission', () => {
    expect(mayOpen('/(app)/workspace', can(['treasury.workspace']))).toBe(true);
    expect(mayOpen('/(app)/workspace', can(['users.manage']))).toBe(false);
    expect(mayOpen('/(app)/auditors', can(['treasury.workspace']))).toBe(false);
    expect(mayOpen('/(app)/targets', can(['targets.manage']))).toBe(true);
    expect(mayOpen('/(app)/treasurer-approvals', can(['reports.view.district']))).toBe(false);
  });
});
