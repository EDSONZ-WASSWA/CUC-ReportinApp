/** `2026-11` in words; another period key as it is (pure). */
export function periodName(period: string, month: (year: number, month: number) => string): string {
  const m = /^(\d{4})-(\d{2})$/.exec(period);
  return m ? `${month(Number(m[1]), Number(m[2]))} ${m[1]}` : period;
}
