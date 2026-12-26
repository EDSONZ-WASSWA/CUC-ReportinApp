/**
 * Pane widths from the content width. Under 900 px the property panel goes below the canvas, so the canvas
 * keeps at least 360 px (at a 1024 px window the content is about 720 px wide).
 */
export function paneLayout(content: number): { left: number; right: number; stacked: boolean } {
  const stacked = content < 900;
  return { left: stacked ? 190 : content >= 1100 ? 260 : 220, right: content >= 1100 ? 360 : 300, stacked };
}

export type PreviewPane = 'phone' | 'pc' | 'paper';

/** L166: phone, computer and paper side by side only when the measured content is at least this wide. */
export const THREE_PANES_MIN = 1240;
/** Weights of the three panes (phone, computer, paper). The phone frame is a fixed 394 px, so its weight is its own width; the computer and paper panes share the rest 1.2 : 1.4. */
export const PANE_WEIGHTS = { phone: 1, pc: 1.2, paper: 1.4 } as const;

/** Preview panes from the content width: three panes at 1240 px and up, tabs below (without the paper pane, 900 px). */
export function previewLayout(content: number, withPaper = true): { three: boolean } {
  return { three: content >= (withPaper ? THREE_PANES_MIN : 900) };
}

/** The tab shown first: the owner's review opens on the paper (the form as it is printed); the builder keeps the phone. */
export function defaultPreviewPane(screen: 'builder' | 'review'): PreviewPane {
  return screen === 'review' ? 'paper' : 'phone';
}
