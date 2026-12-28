/** Short labels for chart axes, pure. */

/** "Q3 2026" → "Q3 '26"; anything else is passed through. */
export function shortQuarter(label: string): string {
  const m = /^Q(\d)\s*(\d{4})$/i.exec(label.trim());
  return m ? `Q${m[1]} '${m[2]!.slice(2)}` : label;
}

/** Cuts a long name with an ellipsis, to `n` characters. */
export const trunc = (s: string, n = 12): string => (s.length > n ? `${s.slice(0, n - 1)}…` : s);
