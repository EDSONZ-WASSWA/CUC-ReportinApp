/** Label every bar up to 12 bars, every second up to 24, every third above (L194.12). */
export function labelStep(bars: number): number {
  return bars <= 12 ? 1 : bars <= 24 ? 2 : 3;
}

/**
 * Line charts (L213.2): the bar rule, thinned further until labelled points are at least 56 px
 * apart, so month labels do not overlap on a phone. `width` is the drawn width of the chart.
 */
export function lineLabelStep(points: number, width: number): number {
  const slot = (width - 20) / Math.max(1, points - 1);
  return Math.max(labelStep(points), Math.ceil(56 / Math.max(1, slot)));
}

/** The latest point is always labelled; the others every `step` points back from it. */
export function labelled(i: number, points: number, step: number): boolean {
  return (points - 1 - i) % step === 0;
}
