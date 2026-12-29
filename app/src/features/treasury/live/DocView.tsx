import { ScrollView, StyleSheet, Text, View } from 'react-native';

import { FontSize, Fonts, Paper } from '../../../constants/theme';
import type { PaperDoc } from './api';

/** Widths in pixels: the sheet keeps the paper's shape and scrolls sideways on a narrow screen. */
const NAME_WIDTH = 200;
const CELL_WIDTH = 92;
const NARROW_WIDTH = 44;
/** The widest a tabular digit of the small bold face takes. */
const CHAR_WIDTH = 8;

/** A column of figures is as wide as its longest one needs, so no amount breaks over two lines. */
const widthOf = (head: string, i: number, longest = 0) => (head === '#' || head === 'Sex' || head === 'Age' ? NARROW_WIDTH : i === 1 || (i === 0 && head !== '#') ? NAME_WIDTH : Math.max(CELL_WIDTH, longest * CHAR_WIDTH + 14));

const footRows = (foot: PaperDoc['tables'][number]['foot']): (string | number | null)[][] => {
  if (!foot || foot.length === 0) return [];
  return Array.isArray(foot[0]) ? (foot as (string | number | null)[][]) : [foot as (string | number | null)[]];
};

/**
 * The register (#19) and the analysis (#20) on screen (L308): the server's one document, the same model its PDF and
 * Excel print. White paper in both themes, no glass.
 */
export function DocView({ doc }: { doc: PaperDoc }) {
  return (
    <View style={styles.sheet} testID="paper-doc">
      {doc.organisation ? <Text style={styles.org}>{doc.organisation}</Text> : null}
      {doc.title ? <Text accessibilityRole="header" style={styles.title}>{doc.title}</Text> : null}
      {(doc.lines ?? []).map((line) => <Text key={line} style={styles.line}>{line}</Text>)}
      {doc.tables.map((table, t) => {
        const all = [...table.rows, ...footRows(table.foot)];
        const widths = table.head.map((h, i) => widthOf(h, i, Math.max(0, ...all.map((row) => String(row[i] ?? '').length))));
        return (
        <View key={t} style={styles.table}>
          {table.caption ? <Text style={styles.caption}>{table.caption}</Text> : null}
          <ScrollView horizontal>
            <View>
              <Row cells={table.head} widths={widths} align={table.align} style={styles.headRow} bold />
              {table.rows.map((row, r) => <Row key={r} cells={row} widths={widths} align={table.align} />)}
              {footRows(table.foot).map((row, r) => <Row key={`f${r}`} cells={row} widths={widths} align={table.align} style={styles.headRow} bold />)}
            </View>
          </ScrollView>
        </View>
        );
      })}
    </View>
  );
}

function Row({ cells, widths, align, style, bold }: { cells: (string | number | null)[]; widths: number[]; align?: ('left' | 'right' | 'center')[]; style?: object; bold?: boolean }) {
  return (
    <View style={[styles.row, style]}>
      {widths.map((width, i) => (
        <Text key={i} style={[styles.cell, { width, textAlign: align?.[i] ?? 'left' }, bold && styles.bold]}>{cells[i] ?? ''}</Text>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  sheet: { backgroundColor: Paper.bg, borderWidth: 1, borderColor: Paper.border, padding: 16, borderRadius: 4 },
  org: { color: Paper.ink, fontFamily: Fonts.bodyBold, fontSize: FontSize.sm, textAlign: 'center' },
  title: { color: Paper.ink, fontFamily: Fonts.bodyBold, fontSize: FontSize.lg, textAlign: 'center', marginTop: 4 },
  line: { color: Paper.muted, fontFamily: Fonts.body, fontSize: FontSize.xs, textAlign: 'center' },
  table: { marginTop: 14 },
  caption: { color: Paper.ink, fontFamily: Fonts.bodyBold, fontSize: FontSize.xs, marginBottom: 4 },
  row: { flexDirection: 'row', borderBottomWidth: StyleSheet.hairlineWidth, borderColor: Paper.grid },
  headRow: { backgroundColor: Paper.cellHead },
  cell: { color: Paper.ink, fontFamily: Fonts.body, fontSize: FontSize.xs, paddingHorizontal: 6, paddingVertical: 4, borderRightWidth: StyleSheet.hairlineWidth, borderColor: Paper.grid, fontVariant: ['tabular-nums'] },
  bold: { fontFamily: Fonts.bodyBold },
});
