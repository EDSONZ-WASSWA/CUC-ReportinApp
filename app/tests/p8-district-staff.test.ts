import { describe, expect, it } from 'vitest';

import { districtBody, otherPastors, type DistrictPage } from '../src/features/churches/district';
import { postingPlace, staffPath, staffZone } from '../src/features/staff/model';

const pastor = (user_id: number, position: string) => ({ user_id, name: `P${user_id}`, position, phone: null, email: null, church: null, since: null });

describe('district page (L226)', () => {
  const pastors = [pastor(1, 'district_pastor'), pastor(2, 'district_pastor'), pastor(3, 'associate_pastor')];
  const heading = pastors[0] as DistrictPage['heading_pastor'];

  it('lists the others beside the heading pastor, and all of them when the post is empty', () => {
    expect(otherPastors({ heading_pastor: heading, pastors }).map((p) => p.user_id)).toEqual([2, 3]);
    expect(otherPastors({ heading_pastor: null, pastors: [pastors[2]!] }).map((p) => p.user_id)).toEqual([3]);
  });

  it('renames with the name and the type only', () => {
    expect(districtBody(' Makerere ', 'urban')).toEqual({ name: 'Makerere', type: 'urban' });
    expect(districtBody('Makerere', '')).toEqual({ name: 'Makerere' });
  });
});

describe('staff (L227)', () => {
  it('sends the filters chosen and the page after the first', () => {
    expect(staffPath({ search: '  ' }, 1)).toBe('staff');
    expect(staffPath({ search: 'ann', zoneId: 2, districtId: 7, role: 'district_pastor' }, 2)).toBe('staff?search=ann&zone=2&district=7&role=district_pastor&page=2');
  });

  it('another zone drops the district', () => {
    const f = { search: '', zoneId: 2, districtId: 7 };
    expect(staffZone(f, 3)).toEqual({ search: '', zoneId: 3, districtId: undefined });
    expect(staffZone(f, 2)).toBe(f);
  });

  it('names where a posting is', () => {
    const p = { post_type: 'district', position: 'associate_pastor', target: 'Makerere' };
    expect(postingPlace({ ...p, church: { id: 1, name: 'Kikoni' }, district: { id: 7, name: 'Makerere' }, zone: { id: 2, name: 'Central' } })).toBe('Kikoni, Makerere, Central');
    expect(postingPlace({ ...p, unit: { id: 4, key: 'youth', name: 'Youth' } })).toBe('Youth');
    expect(postingPlace(p)).toBe('Makerere');
  });
});
