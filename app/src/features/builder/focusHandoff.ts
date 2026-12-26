/**
 * Keeps keyboard focus on the toolbar after a move (WCAG 2.1.1, 2.5.7; R7). Blocks are keyed by position and
 * only the selected block shows its toolbar, so "Move up" unmounts the toolbar that holds focus and mounts a
 * new one on the neighbour. The pressed button's key is remembered for a moment; the toolbar that mounts
 * next on the same surface takes it and focuses the same button (or the nearest one that is enabled, when the
 * item has reached the end of its list).
 */
export type ToolbarKey = 'move_up' | 'move_down' | 'move_to' | 'duplicate' | 'remove';
export type Surface = 'canvas' | 'outline';

const FALLBACK: readonly ToolbarKey[] = ['move_down', 'move_up', 'move_to', 'duplicate'];
const WINDOW_MS = 600;

let pending: { surface: Surface; key: ToolbarKey; at: number } | null = null;

export function markFocus(surface: Surface, key: ToolbarKey, now = Date.now()): void {
  pending = { surface, key, at: now };
}

/** The button to focus on a toolbar that just mounted, or null when nothing was pressed lately on this surface. */
export function takeFocus(surface: Surface, disabled: readonly ToolbarKey[], now = Date.now()): ToolbarKey | null {
  const p = pending;
  if (!p || p.surface !== surface || now - p.at > WINDOW_MS) return null;
  pending = null;
  return pickTarget(p.key, disabled);
}

export function pickTarget(want: ToolbarKey, disabled: readonly ToolbarKey[]): ToolbarKey | null {
  if (!disabled.includes(want)) return want;
  return FALLBACK.find((k) => !disabled.includes(k)) ?? null;
}

export function clearFocusRequest(): void {
  pending = null;
}
