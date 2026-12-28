import { describe, expect, it } from 'vitest';

import { latestRows } from '../src/features/dashboards/departmentHome';
import { formName } from '../src/lib/formName';
import { labelled, lineLabelStep } from '../src/ui/chartLabels';

describe('L213.1: a list names a form by its display name', () => {
  it('prefers the display name, else what the route sends', () => {
    const title = 'YOUTH MINISTRIES REPORTING ACTIVITIES';
    expect(formName({ title, display_name: 'Youth Ministries Monthly Report' })).toBe('Youth Ministries Monthly Report');
    expect(formName({ title, display_name: null })).toBe(title);
    expect(formName({ name: 'Land report' })).toBe('Land report');
  });

  it('latest rows of the Home use it too', () => {
    const rows = latestRows([
      { id: 1, form: { key: 'youth_m', title: 'YOUTH', display_name: 'Youth Monthly' }, period: { label: 'Q4' }, subject: { name: 'Zone 1' }, submitted_at: null, is_late: false },
    ] as unknown as Parameters<typeof latestRows>[0]);
    expect(rows[0]?.title).toBe('Youth Monthly');
  });
});

describe('L213.2: line chart month labels on a phone', () => {
  const shown = (points: number, width: number) => {
    const step = lineLabelStep(points, width);
    return Array.from({ length: points }, (_, i) => i).filter((i) => labelled(i, points, step));
  };

  it('labels every point when there is room, and keeps the bar rule above 12', () => {
    expect(shown(8, 700)).toHaveLength(8);
    expect(lineLabelStep(24, 1400)).toBe(2);
  });

  it('keeps labelled points at least 56 px apart at phone width, the latest always labelled', () => {
    for (const points of [4, 8, 12]) {
      const width = 300;
      const at = shown(points, width);
      expect(at.at(-1)).toBe(points - 1);
      const gap = ((width - 20) / (points - 1)) * lineLabelStep(points, width);
      expect(gap).toBeGreaterThanOrEqual(56);
    }
  });

  it('one point is one label', () => {
    expect(shown(1, 300)).toEqual([0]);
  });
});
