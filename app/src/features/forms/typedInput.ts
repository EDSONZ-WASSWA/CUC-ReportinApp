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

/**
 * The characters a numeric field takes; thousand separators and anything else are left out. A whole-number field
 * refuses a decimal point (null: the keystroke is not taken), as dropping it would turn 1.5 into 15.
 */
export const numericText = (type: string, text: string) => (type === 'integer' && text.includes('.') ? null : text.replace(/[^0-9.-]/g, ''));

/** What the field keeps as typed. `over` is the value it stood over when the cursor left; none while it has the cursor. */
export type Draft = { text: string; over?: string } | null;

/** After the cursor leaves: half-typed text is kept, never dropped without a word; a complete value needs no copy. */
export const draftAfterBlur = (type: string, draft: Draft, value: string): Draft => (draft && halfTypedKey(type, draft.text) ? { text: draft.text, over: value } : null);

/** The kept text to show: while typing, or after it until a value arrives from elsewhere. */
export const shownDraft = (draft: Draft, focused: boolean, value: string): string | null => (draft && (focused || draft.over === value) ? draft.text : null);

/** The message for text that is not yet a value, shown once the cursor has left (L336). */
export function halfTypedKey(type: string, text: string): string | null {
  if (typedValue(type, text) !== undefined) return null;
  return type === 'date' ? 'forms.err_date' : type === 'month' ? 'forms.err_month' : type === 'integer' ? 'forms.err_integer' : 'forms.err_number';
}
