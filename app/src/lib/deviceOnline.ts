/**
 * Whether the device itself has a connection, asked at the moment it matters (L235.4): a slow or silent server is
 * not the same as being offline. The web answers through `navigator.onLine`; elsewhere the last answer of
 * `offline/net` is kept, and a device not yet asked counts as online. Free of React, so Vitest runs it in node.
 */
let lastKnown = true;

export const rememberOnline = (online: boolean): void => {
  lastKnown = online;
};

export function deviceOnline(): boolean {
  if (typeof navigator !== 'undefined' && typeof navigator.onLine === 'boolean') return navigator.onLine;
  return lastKnown;
}
