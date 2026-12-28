import { describe, expect, it } from 'vitest';

import { addDistrictId, churchEdit, churchEditBody, type ChurchRightsUser } from '../src/features/churches/rights';

const user = (permissions: string[], postings: ChurchRightsUser['postings'] = []): ChurchRightsUser =>
  ({ can: (p) => permissions.includes(p), postings });
const pastorOf = (id: number) => [{ position: 'district_pastor', district: { id } }];

const officer = user(['structure.rename', 'reports.view.all']);
const pastor = user(['structure.rename'], pastorOf(7));
const admin = user(['structure.manage', 'structure.rename']);
const director = user(['reports.view.seen_by']);

describe('church register rights (G6, G7, L226)', () => {
  it('an officer edits the name and type only, so the server reads it as a rename', () => {
    expect(churchEdit(officer, 7)).toBe('name_type');
    expect(churchEditBody('name_type', { name: 'Kawempe', type: 'company', active: true, districtId: 9 }))
      .toEqual({ name: 'Kawempe', type: 'company' });
  });

  it('a district pastor and the IT admin edit everything', () => {
    expect(churchEdit(pastor, 7)).toBe('full');
    expect(churchEdit(admin, 7)).toBe('full');
    expect(churchEditBody('full', { name: 'A', type: 'church', active: false })).toEqual({ name: 'A', type: 'church', active: false });
    expect(churchEditBody('full', { name: 'A', type: 'church', active: true, districtId: 9 })).toMatchObject({ district_id: 9 });
  });

  it('nobody else opens an editor', () => {
    expect(churchEdit(pastor, 8)).toBe('none');
    expect(churchEdit(director, 7)).toBe('none');
  });

  it('adds only to a district the user may write', () => {
    expect(addDistrictId(officer, true, 7)).toBeUndefined();
    expect(addDistrictId(director, false, undefined)).toBeUndefined();
    expect(addDistrictId(admin, true, 3)).toBe(3);
    expect(addDistrictId(admin, true, undefined)).toBeUndefined();
    // A pastor's own district is sent: the API requires district_id on a new church.
    expect(addDistrictId(pastor, false, undefined)).toBe(7);
    const officerPastor = user(['structure.rename', 'reports.view.all'], pastorOf(7));
    expect(addDistrictId(officerPastor, true, 7)).toBe(7);
    expect(addDistrictId(officerPastor, true, 8)).toBeUndefined();
  });
});
