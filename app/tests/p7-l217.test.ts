import { describe, expect, it, vi } from 'vitest';

import { screenPrefetcher } from '../src/lib/prefetchScreens';

const web = { platform: 'web', online: true, signedIn: true, screens: ['/(app)/dashboard'] };

describe('L217.2: the screen scripts are fetched ahead', () => {
  it('only on the web, only online, only signed in', () => {
    const load = vi.fn(async () => undefined);
    const run = screenPrefetcher(load);
    expect(run({ ...web, platform: 'android' })).toBe(false);
    expect(run({ ...web, platform: 'ios' })).toBe(false);
    expect(run({ ...web, online: false })).toBe(false);
    expect(run({ ...web, signedIn: false })).toBe(false);
    expect(load).not.toHaveBeenCalled();
    expect(run(web)).toBe(true);
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('once per screen', () => {
    const load = vi.fn(async () => undefined);
    const run = screenPrefetcher(load);
    run(web);
    expect(run(web)).toBe(false);
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('tries again after a fetch that failed', async () => {
    const load = vi.fn(async () => {
      throw new Error('offline');
    });
    const run = screenPrefetcher(load);
    run(web);
    await new Promise((r) => setTimeout(r, 0));
    expect(run(web)).toBe(true);
  });
});
