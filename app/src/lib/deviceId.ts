/**
 * A random id for this device (L239.1): 32 hexadecimal characters. It only tells the server whether a device has
 * been seen; it opens nothing. A phone engine without `crypto` falls back to `Math.random`.
 */
export function newDeviceId(source: { getRandomValues?: (bytes: Uint8Array<ArrayBuffer>) => unknown } | undefined = globalThis.crypto): string {
  const bytes = new Uint8Array(16);
  if (source?.getRandomValues) source.getRandomValues(bytes);
  else for (let i = 0; i < bytes.length; i += 1) bytes[i] = Math.floor(Math.random() * 256);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}
