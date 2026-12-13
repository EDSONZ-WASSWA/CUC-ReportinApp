import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Circle, G, Path, Polyline, Rect, Svg, Text as SvgText } from 'react-native-svg';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Fonts, Radius } from '../constants/theme';
import { useTheme } from '../lib/theme';
import { GlassCard } from './GlassCard';

export type ChartDatum = { label: string; value: number; color?: string };
export type ChartSeries = { name: string; color?: string; data: number[] };

type Props = {
  title: string;
  kind: 'bar' | 'line' | 'donut' | 'stacked' | 'ring';
  /** Single-series charts (bar/line/donut/ring). */
  data?: ChartDatum[];
  /** Stacked bars: one value array per series, shared `labels`. */
  series?: ChartSeries[];
  labels?: string[];
  /** ring only: 0–100 progress. */
  progress?: number;
  height?: number;
};

const W = 300;

function seriesColor(i: number): string {
  return Colors.chartPalette[i % Colors.chartPalette.length];
}

/**
 * Chart card (spec 7.5/7.7): bar, line, donut, stacked bars and progress ring
 * drawn with react-native-svg (bundled — no chart-service round-trip). Every
 * chart ships a data-table alternative so screen readers and colour-blind
 * users get the same figures (7.9).
 */
export function ChartCard({ title, kind, data = [], series = [], labels = [], progress, height = 180 }: Props) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [table, setTable] = useState(false);
  const palette = (i: number, d?: ChartDatum) => d?.color ?? seriesColor(i);

  const rows: { label: string; values: number[] }[] =
    kind === 'stacked'
      ? labels.map((label, i) => ({ label, values: series.map((s) => s.data[i] ?? 0) }))
      : data.map((d) => ({ label: d.label, values: [d.value] }));

  const chart = () => {
    const max = Math.max(1, ...data.map((d) => d.value), ...series.flatMap((s) => s.data));
    switch (kind) {
      case 'bar':
        return (
          <Svg width="100%" height={height} viewBox={`0 0 ${W} ${height}`} accessibilityElementsHidden>
            {data.map((d, i) => {
              const n = data.length;
              const bw = Math.min(44, (W - 20) / Math.max(1, n) - 10);
              const x = 10 + i * ((W - 20) / Math.max(1, n)) + 5;
              const bh = Math.max(2, (d.value / max) * (height - 42));
              return (
                <G key={`${d.label}-${i}`}>
                  <Rect x={x} y={height - 26 - bh} width={bw} height={bh} rx={4} fill={palette(i, d)} />
                  {/* side face gives the bar its soft extrusion (7.5) */}
                  <Path d={`M ${x + bw} ${height - 26 - bh} l 5 -5 v ${bh} l -5 5 z`} fill={palette(i, d)} opacity={0.55} />
                  <SvgText x={x + bw / 2} y={height - 8} fontSize={10} fill={theme.textSoft} textAnchor="middle">
                    {d.label.length > 8 ? `${d.label.slice(0, 7)}…` : d.label}
                  </SvgText>
                </G>
              );
            })}
          </Svg>
        );
      case 'line': {
        const pts = data
          .map((d, i) => `${10 + (i / Math.max(1, data.length - 1)) * (W - 20)},${height - 30 - (d.value / max) * (height - 56)}`)
          .join(' ');
        return (
          <Svg width="100%" height={height} viewBox={`0 0 ${W} ${height}`} accessibilityElementsHidden>
            {/* glow under the line (7.5) */}
            <Polyline points={pts} fill="none" stroke={palette(0)} strokeWidth={8} opacity={0.15} strokeLinecap="round" />
            <Polyline points={pts} fill="none" stroke={palette(0)} strokeWidth={2.5} strokeLinecap="round" />
            {data.map((d, i) => (
              <SvgText
                key={`${d.label}-${i}`}
                x={10 + (i / Math.max(1, data.length - 1)) * (W - 20)}
                y={height - 8}
                fontSize={10}
                fill={theme.textSoft}
                textAnchor="middle"
              >
                {d.label.length > 8 ? `${d.label.slice(0, 7)}…` : d.label}
              </SvgText>
            ))}
          </Svg>
        );
      }
      case 'donut': {
        const total = Math.max(1, data.reduce((s, d) => s + d.value, 0));
        const r = Math.min(height, W) / 2 - 14;
        const cx = W / 2;
        const cy = height / 2;
        const circ = 2 * Math.PI * r;
        let offset = 0;
        return (
          <View style={styles.donutWrap}>
            <Svg width="100%" height={height} viewBox={`0 0 ${W} ${height}`} accessibilityElementsHidden>
              {/* ground shadow under the ring (7.5) */}
              <Circle cx={cx} cy={cy + r * 0.92} r={r * 0.7} fill={Colors.navy} opacity={0.06} />
              <Circle cx={cx} cy={cy} r={r} fill="none" stroke={theme.inputBg} strokeWidth={22} />
              {data.map((d, i) => {
                const len = (d.value / total) * circ;
                const el = (
                  <Circle
                    key={`${d.label}-${i}`}
                    cx={cx}
                    cy={cy}
                    r={r}
                    fill="none"
                    stroke={palette(i, d)}
                    strokeWidth={22}
                    strokeDasharray={`${len} ${circ - len}`}
                    strokeDashoffset={-offset}
                    transform={`rotate(-90 ${cx} ${cy})`}
                  />
                );
                offset += len;
                return el;
              })}
            </Svg>
            <View style={styles.legend}>
              {data.map((d, i) => (
                <View key={`${d.label}-${i}`} style={styles.legendRow}>
                  <View style={[styles.swatch, { backgroundColor: palette(i, d) }]} />
                  <Text style={[styles.legendText, { color: theme.text }]}>{d.label}</Text>
                </View>
              ))}
            </View>
          </View>
        );
      }
      case 'stacked': {
        const n = labels.length;
        const totals = labels.map((_, i) => series.reduce((s, sr) => s + (sr.data[i] ?? 0), 0));
        const stackMax = Math.max(1, ...totals);
        return (
          <Svg width="100%" height={height} viewBox={`0 0 ${W} ${height}`} accessibilityElementsHidden>
            {labels.map((label, i) => {
              const bw = Math.min(44, (W - 20) / Math.max(1, n) - 10);
              const x = 10 + i * ((W - 20) / Math.max(1, n)) + 5;
              let y = height - 26;
              return (
                <G key={`${label}-${i}`}>
                  {series.map((s, si) => {
                    const bh = Math.max(0, ((s.data[i] ?? 0) / stackMax) * (height - 42));
                    y -= bh;
                    return <Rect key={`${s.name}-${si}`} x={x} y={y} width={bw} height={bh} fill={s.color ?? seriesColor(si)} />;
                  })}
                  <SvgText x={x + bw / 2} y={height - 8} fontSize={10} fill={theme.textSoft} textAnchor="middle">
                    {label.length > 8 ? `${label.slice(0, 7)}…` : label}
                  </SvgText>
                </G>
              );
            })}
          </Svg>
        );
      }
      case 'ring': {
        const pct = Math.max(0, Math.min(100, progress ?? data[0]?.value ?? 0));
        const r = Math.min(height, W) / 2 - 14;
        const cx = W / 2;
        const cy = height / 2;
        const circ = 2 * Math.PI * r;
        return (
          <Svg width="100%" height={height} viewBox={`0 0 ${W} ${height}`} accessibilityElementsHidden>
            <Circle cx={cx} cy={cy} r={r} fill="none" stroke={theme.inputBg} strokeWidth={18} />
            <Circle
              cx={cx}
              cy={cy}
              r={r}
              fill="none"
              stroke={palette(0)}
              strokeWidth={18}
              strokeLinecap="round"
              strokeDasharray={`${(pct / 100) * circ} ${circ}`}
              transform={`rotate(-90 ${cx} ${cy})`}
            />
            <SvgText x={cx} y={cy + 8} fontSize={24} fontFamily={Fonts.heading} fill={theme.text} textAnchor="middle">
              {`${Math.round(pct)}%`}
            </SvgText>
          </Svg>
        );
      }
      default:
        return null;
    }
  };

  return (
    <GlassCard style={styles.card}>
      <View style={styles.header}>
        <Text style={[styles.title, { color: theme.text }]}>{title}</Text>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={`${title}: ${t('common.data_table')}`}
          onPress={() => setTable((v) => !v)}
          style={[styles.tableBtn, { borderColor: theme.glassBorder }]}
        >
          <Text style={[styles.tableBtnText, { color: theme.textSoft }]}>{table ? '▾' : '▸'} {t('common.data_table')}</Text>
        </Pressable>
      </View>
      <View accessibilityLabel={`${title} — ${rows.map((r) => `${r.label} ${r.values.join('/')}`).join(', ')}`}>
        {chart()}
      </View>
      {table ? (
        <View style={[styles.tableWrap, { borderColor: theme.glassBorder }]}>
          {kind === 'stacked' ? (
            <View style={styles.tHead}>
              <Text style={[styles.tCell, styles.tHeadText, { color: theme.textSoft }]}>{t('common.period')}</Text>
              {series.map((s, i) => (
                <Text key={`${s.name}-${i}`} style={[styles.tCell, styles.tHeadText, { color: s.color ?? seriesColor(i) }]}>{s.name}</Text>
              ))}
            </View>
          ) : null}
          {rows.map((row, ri) => (
            <View key={`${row.label}-${ri}`} style={styles.tRow}>
              <Text style={[styles.tCell, { color: theme.text }]}>{row.label}</Text>
              {row.values.map((v, i) => (
                <Text key={i} style={[styles.tCell, { color: theme.text }]}>{v.toLocaleString()}</Text>
              ))}
            </View>
          ))}
        </View>
      ) : null}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  header: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 8 },
  title: { fontSize: FontSize.lg, fontFamily: Fonts.heading, flex: 1 },
  tableBtn: { minHeight: 32, paddingHorizontal: 10, borderRadius: Radius.pill, borderWidth: 1, justifyContent: 'center' },
  tableBtnText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  donutWrap: { flexDirection: 'row', alignItems: 'center' },
  legend: { flexShrink: 1, marginLeft: 8, gap: 4 },
  legendRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  swatch: { width: 10, height: 10, borderRadius: 3 },
  legendText: { fontSize: FontSize.xs, fontFamily: Fonts.body },
  tableWrap: { marginTop: 10, borderTopWidth: 1, paddingTop: 8, gap: 4 },
  tHead: { flexDirection: 'row', gap: 12 },
  tRow: { flexDirection: 'row', gap: 12 },
  tCell: { flex: 1, fontSize: FontSize.xs, fontFamily: Fonts.body },
  tHeadText: { fontFamily: Fonts.bodySemi },
});
