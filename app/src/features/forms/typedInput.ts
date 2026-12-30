/**
 * L335.4: what a field passes on while it is being typed. `undefined` means nothing yet: a half-typed date, month or
 * number is shown as typed and passed on only when it is complete and valid. An empty text is null.
 */
export function typedValue(type: string, text: string): string | number | null | undefined {
  if (type === 'integer') {
    if (text === '') return null;
    return /^-?\d+$/.test(text) ? Number(text) : undefined;
  }
  if (type === 'decimal' || type === 'percent' || type === 'currency') {
    if (text === '') return null;
    return /^-?(\d+\.?\d*|\.\d+)$/.test(text) ? Number(text) : undefined;
  }
  if (type === 'date') {
    if (text === '') return null;
    const [, y, m, d] = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text) ?? [];
    if (!d) return undefined;
    return new Date(Date.UTC(Number(y), Number(m) - 1, Number(d))).toISOString().startsWith(text) ? text : undefined;
  }
  if (type === 'month') {
    if (text === '') return null;
    return /^\d{4}-(0[1-9]|1[0-2])$/.test(text) ? text : undefined;
  }
  return text;
}

/** The characters a numeric field takes; thousand separators and anything else are left out. */
export const numericText = (type: string, text: string) => text.replace(type === 'integer' ? /[^0-9-]/g : /[^0-9.-]/g, '');
