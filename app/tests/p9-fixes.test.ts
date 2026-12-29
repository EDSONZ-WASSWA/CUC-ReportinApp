/** L262: stations in the cascade, the delegation form, spent tries, the zone filter and who reaches the backups. */
import { describe, expect, it } from 'vitest';

import { userQuery, zoneLabel, zoneOptions } from '../src/features/accounts/model';
import { delegationBody, EMPTY_DELEGATION, firstExpiry, scopeText } from '../src/features/admin/delegations';
import { mayOpen } from '../src/lib/adminAccess';
import { refusal } from '../src/lib/secondStep';

describe('stations in the zone list (D38)', () => {
  const zones = [{ id: 1, name: 'Central', type: 'zone' }, { id: 2, name: 'Bombo', type: 'station' }];

  it('marks each station and words the field for both', () => {
    expect(zoneOptions(zones, 'Station')).toEqual([{ value: '1', label: 'Central' }, { value: '2', label: 'Bombo \u00b7 Station' }]);
    expect(zoneLabel(zones, 'Zone', 'Station')).toBe('Zone / Station');
  });

  it('says only "zone" where there is no station, or no type', () => {
    expect(zoneLabel([{ id: 1, name: 'Central' }], 'Zone', 'Station')).toBe('Zone');
    expect(zoneLabel([], 'Zone', 'Station')).toBe('Zone');
  });
});

describe('a new delegation (L262.6)', () => {
  const today = '2026-12-31';
  const full = { ...EMPTY_DELEGATION, user_id: 4, requested_by: 2, district_id: 7, expires_on: '2027-01-01' };

  it('ends after the conference’s today, across a year end', () => {
    expect(firstExpiry(today)).toBe('2027-01-01');
    expect(delegationBody(full, today)).toEqual({ user_id: 4, requested_by: 2, scope_type: 'district', scope_id: 7, expires_on: '2027-01-01' });
    expect(delegationBody({ ...full, expires_on: today }, today)).toBeNull();
    expect(delegationBody({ ...full, expires_on: '2027-02' }, today)).toBeNull();
  });

  it('sends the form only when one is chosen, and waits for every other field', () => {
    expect(delegationBody({ ...full, form_key: 'form1' }, today)).toMatchObject({ form_key: 'form1' });
    for (const field of ['user_id', 'requested_by', 'district_id'] as const) {
      expect(delegationBody({ ...full, [field]: null }, today)).toBeNull();
    }
  });
});

describe('what a delegation covers', () => {
  const zones = [{ districts: [{ id: 7, name: 'Makerere' }] }, { districts: [{ id: 11, name: 'Bombo Barracks' }] }];

  it('names the district, and keeps the number for one the directory no longer lists', () => {
    expect(scopeText({ scope_type: 'district', scope_id: 11 }, zones, 'District')).toBe('Bombo Barracks');
    expect(scopeText({ scope_type: 'district', scope_id: 99 }, zones, 'District')).toBe('District #99');
    expect(scopeText({ scope_type: 'district', scope_id: 7 }, [], 'District')).toBe('District #7');
  });

  it('never takes a district’s name for another kind of scope', () => {
    expect(scopeText({ scope_type: 'zone', scope_id: 7 }, zones, 'Zone')).toBe('Zone #7');
    expect(scopeText({ scope_type: 'conference', scope_id: null }, zones, 'Conference')).toBe('Conference');
  });
});

describe('L262 small rules', () => {
  it('sends the zone filter to the users list', () => {
    expect(userQuery({ zone: 3 })).toContain('zone=3');
  });

  it('goes back to sign-in when no tries are left and nothing is locked', () => {
    const spent = { status: 422, code: 'second_step_code_invalid', details: { attempts_left: 0 } };
    expect(refusal(spent)).toMatchObject({ restart: true });
    expect(refusal({ ...spent, details: { attempts_left: 0, locked_until: '2030-01-01T00:00:00Z' } })).toMatchObject({ locked: true });
  });

  it('lets a system owner without the permission reach the backups', () => {
    const can = (held: string) => (permission: string) => permission === held;
    expect(mayOpen('/(app)/admin/backups', can('system.portal'))).toBe(true);
    expect(mayOpen('/(app)/admin/backups', can('backups.manage'))).toBe(true);
    expect(mayOpen('/(app)/admin/backups', can('users.manage'))).toBe(false);
  });
});
