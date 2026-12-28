import { describe, expect, it, vi } from 'vitest';

import { mayMarkRead, type InboxAnnouncement } from '../src/features/announcements/model';
import { homeCardView } from '../src/features/dashboards/homeCard';
import { notificationHref, pushHref } from '../src/features/notifications/href';
import { zoneHeading } from '../src/features/reports/departmentModel';
import { setOwner } from '../src/offline/owner';
import { unsentCount } from '../src/offline/person';
import { storage } from '../src/offline/storage';

vi.mock('../src/i18n', () => ({ default: { language: 'en', t: (key: string) => key } }));

describe('L210 review, smaller items', () => {
  it('a ratio card carries the previous figure, so a rise is not drawn red', () => {
    expect(homeCardView({ kind: 'ratio', label: 'R', value: 60, previous: 50 } as never)).toMatchObject({ previous: 50, points: 10 });
  });
  it('notification ids must be integers', () => {
    expect(notificationHref({ type: '', data: { submission_id: 4 } })).toBe('/(app)/reports/4');
    for (const bad of ['4', '4/../x', 1.5]) expect(pushHref({ submission_id: bad, announcement_id: bad })).toBeNull();
  });
  it('a station is named as one only when its name does not say it', () => {
    expect(zoneHeading('Kampala Station', 'station', 'Station')).toBe('Kampala Station');
    expect(zoneHeading('Kampala', 'station', 'Station')).toBe('Kampala · Station');
    expect(zoneHeading('Central Zone', 'zone', 'Station')).toBe('Central Zone');
  });
  it('a draft or hidden announcement is not marked read', () => {
    const a = (id: number, published_at: string | null) => ({ id, published_at, read: false }) as InboxAnnouncement;
    const rows = [a(3, '2026-12-03T00:00:00Z'), a(1, '2026-12-01T00:00:00Z')];
    expect(mayMarkRead(rows[0], rows, false)).toBe(true);
    expect(mayMarkRead(a(9, null), rows, true)).toBe(false); // a draft
    expect(mayMarkRead(a(2, '2026-12-02T00:00:00Z'), rows, true)).toBe(false); // left out of its own range: hidden
    expect(mayMarkRead(a(4, '2026-11-01T00:00:00Z'), rows, true)).toBe(true); // on a later page
    expect(mayMarkRead(a(4, '2026-11-01T00:00:00Z'), rows, false)).toBe(false);
  });
  it('L212.4: only a published one is marked read, whatever the inbox holds', () => {
    const a = (state: 'draft' | 'published' | 'hidden') => ({ id: 2, published_at: '2026-12-02T00:00:00Z', read: false, state }) as InboxAnnouncement;
    expect(mayMarkRead(a('published'), [], false)).toBe(true);
    expect(mayMarkRead(a('hidden'), [a('hidden')], true)).toBe(false);
    expect(mayMarkRead(a('draft'), [], false)).toBe(false);
  });
  it('the sign-out dialog counts typed changes only, as the panel does', async () => {
    const mem = new Map<string, string>();
    (globalThis as { localStorage?: unknown }).localStorage = {
      getItem: (k: string) => mem.get(k) ?? null,
      setItem: (k: string, v: string) => void mem.set(k, v),
      removeItem: (k: string) => void mem.delete(k),
      key: (i: number) => [...mem.keys()][i] ?? null,
      get length() { return mem.size; },
    };
    setOwner(1);
    const definition = { sections: [{ key: 'a', layout: 'fields', fields: [{ key: 'x' }, { key: 'sum', calc: '$x' }] }] };
    await storage.set('offline:u1:sub:2', { submission: { definition } });
    await storage.set('offline:u1:queue:2', [{ paths: ['a.x', 'a.sum'], values: {}, base_version: 1, queued_at: '' }]);
    expect(await unsentCount(1)).toBe(1);
  });
});
