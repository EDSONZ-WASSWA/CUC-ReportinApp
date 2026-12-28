import { router } from 'expo-router';

import { NotSentCard } from './NotSentCard';
import type { MyFormItem } from './types';
import { useNotSent } from './useNotSent';

const NONE: MyFormItem[] = [];

/** L209.5: Home views without the reminders card list every queued report of the signed-in person. */
export function HomeNotSent() {
  const reports = useNotSent(NONE);
  return <NotSentCard reports={reports} onOpen={(id) => router.push(`/(app)/forms/${id}` as never)} />;
}
