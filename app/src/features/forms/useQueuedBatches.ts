import { useEffect, useState } from 'react';

import { getQueue, subscribeQueue, type QueuedBatch } from '../../offline/queue';

const NONE: QueuedBatch[] = [];

/** One report's queued changes (L208.1), kept current as the queue changes. */
export function useQueuedBatches(submissionId: number | null): QueuedBatch[] {
  const [state, setState] = useState<{ id: number | null; queue: QueuedBatch[] }>({ id: null, queue: NONE });
  useEffect(() => {
    if (submissionId === null) return;
    let alive = true;
    const read = () => void getQueue(submissionId).then((queue) => { if (alive) setState({ id: submissionId, queue }); });
    read();
    const off = subscribeQueue(read);
    return () => {
      alive = false;
      off();
    };
  }, [submissionId]);
  return state.id === submissionId ? state.queue : NONE;
}
