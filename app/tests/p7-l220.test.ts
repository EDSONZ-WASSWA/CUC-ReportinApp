import { describe, expect, it } from 'vitest';

import { loadState, notStored, screenState, type Loadable } from '../src/lib/loadState';

const lost = { status: 0 }; // the API client's error for no connection
const refused = { status: 403 };
const q = (over: Partial<Loadable> = {}): Loadable => ({ data: undefined, error: null, fetchStatus: 'idle', ...over });

describe('L220.1: no screen is blank offline', () => {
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
