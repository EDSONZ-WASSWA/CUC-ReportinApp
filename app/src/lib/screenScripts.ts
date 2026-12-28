/**
 * L217.2: Home, My Forms, the fill screen and its preview, the report page and Announcements. And the officer's
 * My Reports, Churches and Staff (G10, L227.4): without their scripts a tab that lost its connection shows a blank
 * page instead of the not-saved state.
 */
export const prefetchScreens = () =>
  Promise.all([
    import('../app/(app)/dashboard'),
    import('../app/(app)/forms/index'),
    import('../app/(app)/forms/[id]/index'),
    import('../app/(app)/forms/[id]/preview'),
    import('../app/(app)/reports/[id]'),
    import('../app/(app)/announcements'),
    import('../app/(app)/reports/index'),
    import('../app/(app)/churches'),
    import('../app/(app)/staff'),
  ]);
