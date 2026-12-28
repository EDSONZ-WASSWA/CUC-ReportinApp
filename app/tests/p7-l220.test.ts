import { afterAll, beforeAll, describe, expect, it } from 'vitest';

import { rememberOnline } from '../src/lib/deviceOnline';
import { loadState, notStored, screenState, type Loadable } from '../src/lib/loadState';

const lost = { status: 0 }; // the API client's error for no connection
const refused = { status: 403 };
const q = (over: Partial<Loadable> = {}): Loadable => ({ data: undefined, error: null, fetchStatus: 'idle', ...over });

describe('L220.1: no screen is blank offline', () => {
  beforeAll(() => rememberOnline(false));
  afterAll(() => rememberOnline(true));

  it('says a page is not stored when the read failed or is paused and there is no copy', () => {
    expect(loadState(q({ error: lost }))).toBe('not_stored');
    expect(loadState(q({ fetchStatus: 'paused' }))).toBe('not_stored');
  });

  it('keeps a stored copy showing', () => {
    expect(loadState(q({ error: lost, data: [] }))).toBe('stored_offline');
    expect(loadState(q({ fetchStatus: 'paused', data: [] }))).toBe('ok');
  });

  it('leaves loading, a read that is not asked for and a refusal as they were', () => {
    expect(loadState(q({ fetchStatus: 'fetching' }))).toBe('ok');
    expect(notStored(q())).toBe(false);
    expect(loadState(q({ error: refused }))).toBe('error');
  });

  it('speaks of the missing read first when a screen has several', () => {
    const missing = q({ error: lost });
    expect(screenState([q({ error: refused }), missing])).toEqual({ state: 'not_stored', query: missing });
    expect(screenState([q({ data: 1 })]).state).toBe('ok');
  });
});

describe('L235.4: a silent server is not "not saved on this device"', () => {
  const timedOut = { status: 0 }; // the 30 s limit, with the device online

  it('is a failure with Try again while the device is online', () => {
    expect(loadState(q({ error: timedOut }), true)).toBe('error');
  });

  it('is "not saved" only offline with no stored copy', () => {
    expect(loadState(q({ error: timedOut }), false)).toBe('not_stored');
    expect(loadState(q({ fetchStatus: 'paused' }), false)).toBe('not_stored');
  });

  it('keeps showing a stored copy either way', () => {
    expect(loadState(q({ error: timedOut, data: [] }), true)).toBe('stored_offline');
    expect(loadState(q({ error: timedOut, data: [] }), false)).toBe('stored_offline');
  });
});
