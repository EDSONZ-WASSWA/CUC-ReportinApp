import { Colors } from '../../constants/theme';
import { useTheme } from '../../lib/theme';

/**
 * Colours of the Reports inbox (mockup Reports.dc.html). The three status
 * accents are the mockup's own; on the light theme they are deepened so the
 * text stays readable on white glass (the mockup is dark-only). Everything
 * else comes from the theme tokens.
 */
export function useReportsPalette() {
  const { theme, resolved } = useTheme();
  const dark = resolved === 'dark';
  return {
    theme,
    dark,
    submitted: dark ? '#6cc3e6' : Colors.teal,
    late: dark ? '#e0a43a' : '#9a5b00',
    missing: dark ? '#a9b4f0' : '#4b56a8',
    /** Thin separators between tree rows. */
    line: dark ? 'rgba(200,206,233,0.15)' : 'rgba(0,51,101,0.10)',
    /** Church-table outline and header rule. */
    tableBorder: dark ? 'rgba(200,206,233,0.22)' : 'rgba(0,51,101,0.14)',
    tableRow: dark ? 'rgba(200,206,233,0.12)' : 'rgba(0,51,101,0.08)',
    /** Raised table header/footer fill. */
    raised: dark ? 'rgba(255,255,255,0.10)' : 'rgba(0,51,101,0.05)',
    track: dark ? 'rgba(255,255,255,0.14)' : 'rgba(0,51,101,0.10)',
    chipBg: dark ? 'rgba(255,255,255,0.08)' : 'rgba(255,255,255,0.65)',
    chipBorder: dark ? 'rgba(200,206,233,0.30)' : 'rgba(0,51,101,0.18)',
  };
}

export type ReportsPalette = ReturnType<typeof useReportsPalette>;
