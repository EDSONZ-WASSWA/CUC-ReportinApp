/**
 * Pane widths from the content width. Under 900 px the property panel goes below the canvas, so the canvas
 * keeps at least 360 px (at a 1024 px window the content is about 720 px wide).
 */
export function paneLayout(content: number): { left: number; right: number; stacked: boolean } {
  const stacked = content < 900;
  return { left: stacked ? 190 : content >= 1100 ? 260 : 220, right: content >= 1100 ? 360 : 300, stacked };
}
