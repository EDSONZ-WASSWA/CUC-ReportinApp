import { useEffect, useRef } from 'react';

import { api } from '../../lib/api';
import { getToken } from '../../lib/storage';
import { isOnline } from '../../offline/net';
import { storeForOffline, storeReadPath } from './readyOffline';
import type { MyFormItem } from './types';

/** L219.2: runs once for each load of My Forms, in the background, while signed in and online. */
export function useReadyOffline(items: MyFormItem[] | undefined, loadedAt: number, ready: boolean): void {
  const done = useRef(0);
  const running = useRef(false);
  useEffect(() => {
    if (!ready || !items || loadedAt === done.current || running.current) return;
    done.current = loadedAt;
    running.current = true;
    void storeForOffline(items, { getToken, online: isOnline, fetchReport: (id) => api(storeReadPath(id)) })
      .catch(() => undefined)
      .finally(() => {
        running.current = false;
      });
  }, [items, loadedAt, ready]);
}
