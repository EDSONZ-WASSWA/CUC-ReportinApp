import { useEffect, useState } from 'react';

import { queueStates, subscribeQueue, type QueueStates } from '../../offline/queue';

/** The signed-in person's reports with changes not sent yet (L207.3), kept current as the queue changes. */
export function useQueueStates(): QueueStates {
  const [states, setStates] = useState<QueueStates>({});
  useEffect(() => {
    let alive = true;
    const read = () => void queueStates().then((s) => { if (alive) setStates(s); });
    read();
    const off = subscribeQueue(read);
    return () => {
      alive = false;
      off();
    };
  }, []);
  return states;
}
