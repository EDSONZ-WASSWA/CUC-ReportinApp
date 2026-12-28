/**
 * L220.1: what a screen says about a read. Free of React, so Vitest runs it in node.
 *
 * With no connection a query either fails with status 0 or, when the browser already reports offline, is paused by
 * TanStack with no error at all. Either way, a screen with no copy to show says so; it is never blank.
 *
 * L235.4: status 0 with the device online means the server did not answer (the 30 s limit, or it cannot be
 * reached). That is a failure with Try again, not a page that was never saved.
 */
import { deviceOnline } from './deviceOnline';

export type Loadable = { data: unknown; error: unknown; fetchStatus: string };

export type LoadState = 'ok' | 'stored_offline' | 'not_stored' | 'error';

/** No answer at all: offline, or a server that is silent. */
export const unanswered = (error: unknown): boolean => (error as { status?: number } | null | undefined)?.status === 0;

export function loadState({ data, error, fetchStatus }: Loadable, online: boolean = deviceOnline()): LoadState {
  const lost = unanswered(error);
  if (error && !lost) return 'error';
  if (lost && online && data === undefined) return 'error';
  if ((lost || fetchStatus === 'paused') && data === undefined) return 'not_stored';
  return lost ? 'stored_offline' : 'ok';
}

export const notStored = (query: Loadable): boolean => loadState(query) === 'not_stored';

/** Of several reads of one screen, the state to speak of: nothing to show first, then a failure. */
export function screenState<Q extends Loadable>(queries: Q[]): { state: LoadState; query: Q | undefined } {
  for (const state of ['not_stored', 'error', 'stored_offline'] as const) {
    const query = queries.find((q) => loadState(q) === state);
    if (query) return { state, query };
  }
  return { state: 'ok', query: undefined };
}
