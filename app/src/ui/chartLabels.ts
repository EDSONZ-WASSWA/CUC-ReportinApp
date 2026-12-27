/** Label every bar up to 12 bars, every second up to 24, every third above (L194.12). */
export function labelStep(bars: number): number {
  return bars <= 12 ? 1 : bars <= 24 ? 2 : 3;
}
