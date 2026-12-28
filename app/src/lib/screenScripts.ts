/** L217.2: Home, My Forms, the fill screen and its preview, the report page and Announcements. */
export const prefetchScreens = () =>
  Promise.all([
    import('../app/(app)/dashboard'),
    import('../app/(app)/forms/index'),
    import('../app/(app)/forms/[id]/index'),
    import('../app/(app)/forms/[id]/preview'),
    import('../app/(app)/reports/[id]'),
    import('../app/(app)/announcements'),
  ]);
