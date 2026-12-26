import { useTranslation } from 'react-i18next';

import { formatDateTime } from './format';
import { useConfig } from './ConfigProvider';
import { currentMonthIn, daysLeftFrom, formatDay, monthName, todayIn } from './confDate';

/** The one date formatter of the screens (L187): app language, conference time zone. */
export function useConfDate() {
  const { i18n } = useTranslation();
  const { config } = useConfig();
  const tz = config.signed_in?.calendar.timezone;
  const lang = i18n.language;
  return {
    tz,
    lang,
    day: (v: string | null | undefined, withYear = false) => formatDay(v, lang, tz, withYear),
    dateTime: (v: string | null | undefined) => formatDateTime(v, lang, tz),
    month: (y: number, m: number, long = false) => monthName(y, m, lang, long),
    today: () => todayIn(tz),
    currentMonth: () => currentMonthIn(tz),
    daysLeft: (dueOn: string) => daysLeftFrom(dueOn, tz),
  };
}
