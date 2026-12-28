import { useEffect, useState } from 'react';

import { cacheGet, cacheKeys } from '../../offline/cache';
import type { Submission } from './types';
import { upgradeSubmission } from './upgradeSubmission';

/** The copy this device keeps of a report (L210.6): undefined while it is read, null when there is none. */
export function useCachedSubmission(id: number | null, wanted: boolean): Submission | null | undefined {
  const [state, setState] = useState<{ id: number; copy: Submission | null } | null>(null);
  useEffect(() => {
    if (!wanted || id === null) return;
    let alive = true;
    void cacheGet<{ submission: Submission }>(cacheKeys.submission(id)).then((kept) => {
      if (alive) setState({ id, copy: kept ? upgradeSubmission(kept.submission) : null });
    });
    return () => {
      alive = false;
    };
  }, [id, wanted]);
  return state && state.id === id ? state.copy : undefined;
}
