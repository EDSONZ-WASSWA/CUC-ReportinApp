/** L335: a repeating table's rows are named by `_row`, ten random lowercase letters and digits. It says nothing about the row. */
const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

export function rowId(): string {
  const bytes = new Uint8Array(10);
  // A phone without Web Crypto still needs ids; they only have to differ within one report.
  if (globalThis.crypto?.getRandomValues) globalThis.crypto.getRandomValues(bytes);
  else bytes.forEach((_, i) => (bytes[i] = Math.floor(Math.random() * 256)));
  return Array.from(bytes, (b) => ALPHABET[b % ALPHABET.length]).join('');
}

/** The id of the printed blank row: a new one once the table holds a row with it, so a removed row's id is never reused (L337). */
export const spareFor = (spare: string, rows: unknown[]) => (rows.some((r) => (r as { _row?: unknown } | null)?._row === spare) ? rowId() : spare);

/** The rows on the way to `path` that the write just made (the screen had none there) get their ids. */
export function nameNewRows(before: unknown, after: unknown, path: string): void {
  let was = before;
  let is = after;
  for (const part of path.split('.')) {
    const inList = Array.isArray(is);
    was = (was as Record<string, unknown> | undefined)?.[part];
    is = (is as Record<string, unknown> | undefined)?.[part];
    if (inList && /^\d+$/.test(part) && was === undefined && is && typeof is === 'object') (is as Record<string, unknown>)._row ??= rowId();
  }
}
