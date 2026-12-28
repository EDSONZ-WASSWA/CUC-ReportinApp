/** L235.3: a change from nothing is not a trend, so only an earlier figure other than none and zero is compared with. */
export const hasEarlier = (previous: number | string | null | undefined): boolean => previous != null && Number(previous) !== 0;
