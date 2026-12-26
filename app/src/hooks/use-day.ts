import { useCallback } from 'react';

import { useConfig } from '../lib/ConfigProvider';
import { formatDay } from '../lib/format';

/** `day(iso)`: the date of a timestamp in the conference's time zone (R17). */
export function useDay() {
  const { config } = useConfig();
  const zone = config.signed_in?.calendar.timezone;
  return useCallback((iso: string | null | undefined) => formatDay(iso, zone), [zone]);
}
