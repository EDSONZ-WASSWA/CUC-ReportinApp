import { describe, expect, it } from 'vitest';

import { base32Bytes, stepAt, totp } from '../e2e/totp';

describe('the TOTP the real-API specs type (RFC 6238, SHA-1)', () => {
  const key = Buffer.from('12345678901234567890', 'ascii');
  it.each([
    [59, '94287082'],
    [1111111109, '07081804'],
    [1111111111, '14050471'],
    [1234567890, '89005924'],
    [2000000000, '69279037'],
    [20000000000, '65353130'],
  ])('at %i seconds', (seconds, expected) => {
    expect(totp(key, stepAt(seconds), 8)).toBe(expected);
    expect(totp(key, stepAt(seconds))).toBe(expected.slice(2));
  });

  it('reads a Base32 secret (RFC 4648)', () => {
    expect(base32Bytes('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ').toString('ascii')).toBe('12345678901234567890');
    expect(base32Bytes('mzxw6ytboi======').toString('ascii')).toBe('foobar');
  });
});
