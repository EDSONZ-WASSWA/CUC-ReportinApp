/**
 * CUC design tokens (spec section 7.1). Light theme default; dark derived.
 */
export const Colors = {
  navy: '#003365',
  white: '#ffffff',
  mist: '#c8cee9',
  teal: '#2c6e8a',
  ink: '#0b1f33',
  inkSoft: '#3d5166',
  neuBase: '#e8ebf7',
  success: '#1e7f5c',
  warning: '#b26a00',
  danger: '#b3261e',
  chartPalette: ['#003365', '#2c6e8a', '#7a86c9', '#e0a43a', '#c0504d', '#4aa37b', '#8d6bb0'],
};

export const Radius = { card: 24, control: 16, pill: 999 };

export const FontSize = { xs: 12, sm: 14, base: 16, lg: 20, xl: 24, xxl: 32, hero: 44 };

/**
 * Bundled type families (spec 7.1): Plus Jakarta Sans for headings, Inter for
 * body text. Loaded locally via expo-font in src/app/_layout.tsx — the @expo-
 * google-fonts packages ship .ttf files in the bundle, so nothing is fetched
 * at runtime.
 */
export const Fonts = {
  heading: 'PlusJakartaSans_700Bold',
  headingSemi: 'PlusJakartaSans_600SemiBold',
  headingExtra: 'PlusJakartaSans_800ExtraBold',
  body: 'Inter_400Regular',
  bodyMedium: 'Inter_500Medium',
  bodySemi: 'Inter_600SemiBold',
  bodyBold: 'Inter_700Bold',
};

export const Spacing = (n: number) => n * 4;

export type Theme = {
  background: string;
  gradientEnd: string;
  surface: string;
  glassFill: string;
  glassBorder: string;
  text: string;
  textSoft: string;
  /** Emphasis text (active tabs, unread titles, section accents) — stays AA-legible on each background. */
  accent: string;
  inputBg: string;
};

export const LightTheme: Theme = {
  background: '#ffffff',
  gradientEnd: Colors.mist,
  surface: '#ffffff',
  glassFill: 'rgba(255, 255, 255, 0.62)',
  glassBorder: 'rgba(255, 255, 255, 0.6)',
  text: Colors.ink,
  textSoft: Colors.inkSoft,
  accent: Colors.navy,
  inputBg: Colors.neuBase,
};

export const DarkTheme: Theme = {
  background: '#061528',
  gradientEnd: '#0a2340',
  surface: '#0e2a4a',
  glassFill: 'rgba(0, 51, 101, 0.48)',
  glassBorder: 'rgba(255, 255, 255, 0.18)',
  text: '#f2f6ff',
  textSoft: '#b9c6dd',
  accent: '#8ecbff',
  inputBg: '#123155',
};
