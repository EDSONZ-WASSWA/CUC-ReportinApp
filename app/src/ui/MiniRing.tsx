import Svg, { Circle, Text as SvgText } from 'react-native-svg';

import { Fonts } from '../constants/theme';

/** Small completeness/submission ring used inside cards (due-now, hero, per-zone status). */
export function MiniRing({ pct, size = 56, center, color, track }: {
  pct: number; size?: number; center?: string; color: string; track: string;
}) {
  const r = size / 2 - 6;
  const c = size / 2;
  const circ = 2 * Math.PI * r;
  const p = Math.max(0, Math.min(100, pct));
  return (
    <Svg width={size} height={size}>
      <Circle cx={c} cy={c} r={r} fill="none" stroke={track} strokeWidth={7} />
      <Circle
        cx={c} cy={c} r={r} fill="none" stroke={color} strokeWidth={7} strokeLinecap="round"
        strokeDasharray={`${(p / 100) * circ} ${circ}`} transform={`rotate(-90 ${c} ${c})`}
      />
      <SvgText x={c} y={c + 4} fontSize={size > 44 ? 13 : 11} fontFamily={Fonts.heading} fill={color} textAnchor="middle">
        {center ?? `${Math.round(p)}%`}
      </SvgText>
    </Svg>
  );
}
