/**
 * L217.2: the script of each screen that may be fetched ahead, by its route. Without its script, a tab that lost its
 * connection cannot show a screen. Which of them a person gets is `screensToPreload` (L235.1).
 */
export const SCREEN_SCRIPTS: Record<string, () => Promise<unknown>> = {
  '/(app)/dashboard': () => import('../app/(app)/dashboard'),
  '/(app)/forms': () => import('../app/(app)/forms/index'),
  '/(app)/forms/[id]': () => import('../app/(app)/forms/[id]/index'),
  '/(app)/forms/[id]/preview': () => import('../app/(app)/forms/[id]/preview'),
  '/(app)/reports': () => import('../app/(app)/reports/index'),
  '/(app)/reports/[id]': () => import('../app/(app)/reports/[id]'),
  '/(app)/union-reports': () => import('../app/(app)/union-reports'),
  '/(app)/churches': () => import('../app/(app)/churches'),
  '/(app)/staff': () => import('../app/(app)/staff'),
  '/(app)/approvals': () => import('../app/(app)/approvals'),
  '/(app)/announcements': () => import('../app/(app)/announcements'),
  '/(app)/sign-off': () => import('../app/(app)/sign-off'),
  '/(app)/admin': () => import('../app/(app)/admin/index'),
  '/(app)/backups': () => import('../app/(app)/backups'),
};

export const prefetchScreen = (screen: string): Promise<unknown> => SCREEN_SCRIPTS[screen]?.() ?? Promise.resolve();
