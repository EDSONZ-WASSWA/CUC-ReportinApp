/**
 * Web lite-look detection (spec 7.9): fall back to solid surfaces when the
 * browser cannot do backdrop blur or the user asked for reduced transparency.
 * Detected once and cached.
 */
let cached: boolean | null = null;

export function detectLiteLook(): boolean {
  if (cached !== null) return cached;
  try {
    const noBlur = typeof CSS !== 'undefined' && CSS.supports
      ? !CSS.supports('backdrop-filter', 'blur(1px)') && !CSS.supports('-webkit-backdrop-filter', 'blur(1px)')
      : false;
    const reducedTransparency =
      typeof window !== 'undefined' &&
      window.matchMedia?.('(prefers-reduced-transparency: reduce)').matches === true;
    cached = noBlur || reducedTransparency;
  } catch {
    cached = false;
  }
  return cached;
}
