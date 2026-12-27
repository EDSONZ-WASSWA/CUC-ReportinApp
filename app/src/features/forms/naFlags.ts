/** The "not applicable" marks of a saved report: truthy entries only; a missing field (older server) is no marks. */
export function naFromSubmission(flags: Record<string, unknown> | null | undefined): Record<string, boolean> {
  if (!flags || typeof flags !== 'object') return {};
  return Object.fromEntries(Object.entries(flags).filter(([, v]) => !!v).map(([k]) => [k, true]));
}

/** Church names by row key from the answers' `_church_name` (a fallback when the payload has no `church_rows`). */
export function answerChurchNames(answers: Record<string, unknown> | null | undefined): Record<string, string> {
  const out: Record<string, string> = {};
  for (const section of Object.values(answers ?? {})) {
    if (!section || typeof section !== 'object' || Array.isArray(section)) continue;
    for (const [k, v] of Object.entries(section as Record<string, unknown>)) {
      const n = (v as { _church_name?: unknown } | null)?._church_name;
      if (/^church_\d+$/.test(k) && typeof n === 'string') out[k] = n;
    }
  }
  return out;
}
