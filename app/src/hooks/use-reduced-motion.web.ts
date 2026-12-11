import { useSyncExternalStore } from 'react';

function subscribe(onChange: () => void) {
  const media = window.matchMedia('(prefers-reduced-motion: reduce)');
  media.addEventListener('change', onChange);
  return () => media.removeEventListener('change', onChange);
}

function snapshot(): boolean {
  return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** prefers-reduced-motion (spec 7.6 — all decorative motion stops when set). */
export function useReducedMotion(): boolean {
  return useSyncExternalStore(subscribe, snapshot, () => false);
}
