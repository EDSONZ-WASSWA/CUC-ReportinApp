/** The per-warning note problems of a `422 validation_failed` (`details: [{field: "warning_notes.<warning id>", message}]`, L195), by warning id. */
export function noteErrors(e: unknown): Record<string, string> {
  const out: Record<string, string> = {};
  const fields = (e as { fields?: Record<string, string[]> } | null)?.fields;
  if (!fields || typeof fields !== 'object') return out;
  for (const [field, messages] of Object.entries(fields)) {
    if (field.startsWith('warning_notes.') && messages[0]) out[field.slice('warning_notes.'.length)] = messages[0];
  }
  return out;
}

/** The longest warning note the server takes. */
export const NOTE_MAX = 2000;
