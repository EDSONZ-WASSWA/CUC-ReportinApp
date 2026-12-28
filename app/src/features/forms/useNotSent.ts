import { useEffect, useState } from 'react';

import { notSentReports, type NotSentReport } from './notSent';
import type { MyFormItem } from './types';
import { useQueueStates } from './useQueueStates';

const NONE: NotSentReport[] = [];

/** `listed` is the whole server list; undefined while it is still loading, so nothing is called missing too soon. */
export function useNotSent(listed: MyFormItem[] | undefined): NotSentReport[] {
  const states = useQueueStates();
  const [reports, setReports] = useState<NotSentReport[]>(NONE);
  const ready = listed !== undefined;
  const ids = (listed ?? []).map((i) => i.submission_id).join(',');
  useEffect(() => {
    if (!ready) return;
    let alive = true;
    const known = ids.split(',').filter(Boolean).map((id) => ({ submission_id: Number(id) }));
    void notSentReports(known).then((r) => { if (alive) setReports(r); });
    return () => {
      alive = false;
    };
  }, [ready, ids, states]);
  return ready ? reports : NONE;
}
