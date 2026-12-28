import { describe, expect, it } from 'vitest';

import {
  actionsFor, editHours, EMPTY_PICK, holderQueries, pageOf, pickBody, pickDistrict, pickReady, pickRole, pickZone,
  secondStepState, suspendLimits, suspendReady, userQuery, warningsOf, type AccountState, type RoleOption,
} from '../src/features/accounts/model';
import { notificationHref } from '../src/features/notifications/href';
import { mayOpen } from '../src/lib/adminAccess';

const ROLES: RoleOption[] = [
  { role: 'district_pastor', steps: ['zone', 'district'], optional: ['church', 'zone_leader'], positions: ['district_pastor'], privileged: false, can_create: true },
  { role: 'church_treasurer', steps: ['zone', 'district', 'church'], optional: [], positions: ['church_treasurer', 'assistant_treasurer'], privileged: false, can_create: true },
  { role: 'departmental_director', steps: ['department'], optional: [], positions: ['director'], privileged: false, can_create: true },
  { role: 'president', steps: [], optional: [], positions: ['holder'], privileged: true, can_create: false },
];
const [pastor, treasurer, director] = ROLES;

describe('cascade (D25)', () => {
  it('asks each step of the role in order and sends only what it asks', () => {
    let pick = pickRole(ROLES, 'church_treasurer');
    expect(pick.position).toBe('church_treasurer');
    expect(pickReady(treasurer, pick)).toBe(false);
    pick = pickDistrict(pickZone(pick, 1), 7);
    expect(pickReady(treasurer, pick)).toBe(false);
    pick = { ...pick, church_id: 40, position: 'assistant_treasurer', department_id: 3, zone_leader: true };
    expect(pickReady(treasurer, pick)).toBe(true);
    expect(pickBody(treasurer!, pick)).toEqual({ role: 'church_treasurer', position: 'assistant_treasurer', zone_id: 1, district_id: 7, church_id: 40 });
  });

  it('empties what was chosen below a changed step', () => {
    const chosen = { ...pickRole(ROLES, 'district_pastor'), zone_id: 1, district_id: 7, church_id: 40, zone_leader: true };
    expect(pickZone(chosen, 2)).toMatchObject({ zone_id: 2, district_id: null, church_id: null, zone_leader: false });
    expect(pickDistrict(chosen, 8)).toMatchObject({ district_id: 8, church_id: null, zone_leader: false });
    expect(pickZone(chosen, 1)).toBe(chosen);
    expect(pickRole(ROLES, 'departmental_director')).toMatchObject({ zone_id: null, district_id: null, position: 'director' });
  });

  it('leaves optional steps out, and takes them when chosen', () => {
    const pick = { ...pickRole(ROLES, 'district_pastor'), zone_id: 1, district_id: 7 };
    expect(pickReady(pastor, pick)).toBe(true);
    expect(pickBody(pastor!, pick)).toEqual({ role: 'district_pastor', position: 'district_pastor', zone_id: 1, district_id: 7 });
    expect(pickBody(pastor!, { ...pick, zone_leader: true, church_id: 40 })).toMatchObject({ zone_leader: true, church_id: 40 });
    expect(pickReady(director, EMPTY_PICK)).toBe(false);
  });

  it('looks for a holder of the posts the choice would fill', () => {
    const pick = { ...pickRole(ROLES, 'district_pastor'), zone_id: 1, district_id: 7, zone_leader: true };
    expect(holderQueries(pick)).toEqual([{ position: 'district_pastor', district: 7 }, { position: 'zone_leader', zone: 1 }]);
    expect(holderQueries({ ...pickRole(ROLES, 'church_treasurer'), church_id: 40, position: 'assistant_treasurer' })).toEqual([]);
    expect(holderQueries(EMPTY_PICK)).toEqual([]);
  });
});

const account = (over: Partial<AccountState> = {}): AccountState => ({ id: 5, status: 'approved', roles: ['district_pastor'], second_step: { required: false, enabled: true }, can: { manage: true }, ...over });

describe('suspend, lock and account actions', () => {
  it('offers suspend to an active account and unsuspend to a suspended one, never reactivate', () => {
    expect(actionsFor(account(), 1)).toMatchObject({ suspend: true, unsuspend: false, deactivate: true, reactivate: false, posting: true });
    expect(actionsFor(account({ status: 'suspended' }), 1)).toMatchObject({ suspend: false, unsuspend: true, reactivate: false, posting: false });
    expect(actionsFor(account({ status: 'deactivated' }), 1)).toMatchObject({ reactivate: true, suspend: false, deactivate: false, resetPassword: false });
    expect(actionsFor(account({ status: 'pending' }), 1)).toMatchObject({ reactivate: false, suspend: false, deactivate: false });
  });

  it('leaves a privileged account read-only apart from sign-out and unlock (L256.6)', () => {
    const can = actionsFor(account({ privileged: true, can: { manage: false }, locked: true }), 1, 2);
    expect(Object.entries(can).filter(([, v]) => v).map(([k]) => k).sort()).toEqual(['signOut', 'unlock']);
  });

  it('keeps a person from locking themselves out, and shows unlock only while locked', () => {
    expect(actionsFor(account(), 5, 2)).toMatchObject({ suspend: false, deactivate: false, resetSecondStep: false, resetPassword: false, signOut: false });
    expect(actionsFor(account(), 1).unlock).toBe(false);
    expect(actionsFor(account(), 1, 0, true).unlock).toBe(true);
  });

  it('words the second step, and takes an until of tomorrow to 366 days with a reason', () => {
    expect(secondStepState({ required: true, enabled: false })).toBe('missing');
    expect(secondStepState({ required: false, enabled: false })).toBe('off');
    expect(secondStepState({ required: true, enabled: true })).toBe('on');
    expect(suspendLimits('2026-12-28')).toEqual({ min: '2026-12-29', max: '2027-12-29' });
    expect(suspendReady('2026-12-28', 'Leave', '2026-12-28')).toBe(false);
    expect(suspendReady('2026-12-29', 'ab', '2026-12-28')).toBe(false);
    expect(suspendReady('2026-12-29', 'On study leave', '2026-12-28')).toBe(true);
  });
});

describe('lists', () => {
  it('sends only the filters in use', () => {
    expect(userQuery({})).toBe('page=1');
    expect(userQuery({ search: ' ann ', status: '', locked: true, second_step: 'missing', church: 4, page: 3 })).toBe('search=ann&church=4&second_step=missing&locked=1&page=3');
  });

  it('reads the paginator shape and {data, meta}', () => {
    expect(pageOf({ data: [1], current_page: 2, last_page: 4, total: 90 })).toEqual({ rows: [1], page: 2, last: 4, total: 90 });
    expect(pageOf({ data: [1], meta: { current_page: 1, last_page: 3, total: 120 } })).toEqual({ rows: [1], page: 1, last: 3, total: 120 });
    expect(pageOf(undefined)).toEqual({ rows: [], page: 1, last: 1, total: 0 });
  });

  it('takes 1 to 168 hours for a grant and reads posting warnings', () => {
    expect([editHours('0'), editHours('1'), editHours('168'), editHours('169'), editHours('a')]).toEqual([null, 1, 168, null, null]);
    expect(warningsOf({ code: 'posting_warnings', details: { warnings: ['post_over_filled'] } })).toEqual(['post_over_filled']);
    expect(warningsOf({ code: 'validation_failed' })).toBeNull();
  });
});

describe('where the new pages open', () => {
  const only = (...have: string[]) => (p: string) => have.includes(p);
  it('guards postings and edit requests by their own permission', () => {
    expect(mayOpen('/(app)/admin/postings', only('postings.manage'))).toBe(true);
    expect(mayOpen('/(app)/admin/postings', only('users.manage'))).toBe(false);
    expect(mayOpen('/admin/edit-requests', only('edit_requests.decide'))).toBe(true);
    expect(mayOpen('/admin/users/4', only('users.manage'))).toBe(true);
  });

  it('opens the queue from a new edit request, which names no report', () => {
    expect(notificationHref({ type: 'edit_request_made', data: { edit_request_id: 3 } })).toBe('/(app)/admin/edit-requests');
    expect(notificationHref({ type: 'edit_grant_ended', data: { submission_id: 9 } })).toBe('/(app)/reports/9');
  });
});
