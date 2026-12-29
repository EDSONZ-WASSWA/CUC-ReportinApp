/** `X-Request-Id`, shown as "Reference" so a person can quote it to support (L269.3, L274.1). Pure. */
import i18n from 'i18next';

const REQUEST_ID = /^[0-9A-HJKMNP-TV-Z]{12}$/;

export function requestIdOf(headers: { get?: (name: string) => string | null } | Record<string, string> | null | undefined): string | undefined {
  if (!headers) return undefined;
  const value = typeof headers.get === 'function'
    ? headers.get('X-Request-Id')
    : Object.entries(headers as Record<string, string>).find(([k]) => k.toLowerCase() === 'x-request-id')?.[1];
  return value && REQUEST_ID.test(value) ? value : undefined;
}

export function referenceText(requestId: string): string {
  // eslint-disable-next-line import/no-named-as-default-member -- the app's instance, not a detached function
  return i18n.isInitialized ? i18n.t('common.request_reference', { id: requestId }) : `Reference: ${requestId}`;
}

/** `text` with the reference of `source` (an error or an id) under it, once. */
export function withReference(text: string, source: unknown): string {
  const id = typeof source === 'string' ? source : (source as { requestId?: unknown } | null | undefined)?.requestId;
  return typeof id === 'string' && !text.includes(id) ? `${text}\n${referenceText(id)}` : text;
}
