/** The audit detail drawer (F10): who did what and when, with the before and after of the change in two columns. */
import { ScrollView, StyleSheet, Text, View, useWindowDimensions } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../constants/theme';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { NeuButton } from '../../ui/NeuButton';
import { Overlay } from '../../ui/Overlay';
import { actionName, type AuditRow as Entry } from '../audit/model';
import { auditDetail, type AuditRow } from './auditMeta';

export function useSubjectText() {
  const { t } = useTranslation();
  return (row: Entry): string | null =>
    row.subject.type ? `${t(`audit.subjects.${row.subject.type}`, { defaultValue: row.subject.type })} #${row.subject.id ?? ''}` : null;
}

export function AuditDetail({ row, onClose }: { row: Entry | null; onClose: () => void }) {
  const { t } = useTranslation();
  const date = useConfDate();
  const subject = useSubjectText();
  const { theme } = useTheme();
  const { height } = useWindowDimensions();
  const d = auditDetail(row?.meta, row?.redacted, t('audit.note_hidden'), { offline_store: t('audit.offline_store') });
  return (
    <Overlay visible={row !== null} onClose={onClose} variant="sheet" title={row ? actionName(t, row.action) : ''} panelStyle={{ maxHeight: Math.round(height * 0.9) }}>
      <ScrollView style={styles.scroll}>
        {row ? (
          <View>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {[row.user?.name ?? t('admin.system_actor'), date.dateTime(row.at), subject(row)].filter(Boolean).join(' · ')}
            </Text>
            <Text style={[styles.meta, { color: theme.textSoft }]} selectable>
              {[t(`audit.categories.${row.category}`, { defaultValue: row.category }), row.action, row.ip, row.user_agent].filter(Boolean).join(' · ')}
            </Text>
            {d.rows.length > 0 ? <Table title={t('builder.audit.before_after')} rows={d.rows} /> : null}
            {d.changes.length > 0 ? <Table title={t('builder.audit.changes', { count: d.changes.length })} rows={d.changes} /> : null}
            {d.truncated ? <Text style={[styles.meta, { color: theme.warnText }]}>{t('builder.audit.truncated')}</Text> : null}
            {d.facts.length > 0 ? (
              <View style={styles.facts}>
                <Text style={[styles.head, { color: theme.text }]}>{t('builder.audit.facts')}</Text>
                {d.facts.map((f) => (
                  <Text key={f.label} style={[styles.fact, { color: theme.text }]} selectable>
                    <Text style={{ color: theme.textSoft }}>{f.label}: </Text>{f.value}
                  </Text>
                ))}
              </View>
            ) : null}
            {d.rows.length === 0 && d.changes.length === 0 && d.facts.length === 0 ? <Text style={[styles.meta, { color: theme.textSoft }]}>{t('builder.audit.no_detail')}</Text> : null}
          </View>
        ) : null}
      </ScrollView>
      <View style={styles.close}><NeuButton title={t('common.close')} variant="secondary" onPress={onClose} /></View>
    </Overlay>
  );
}

function Table({ title, rows }: { title: string; rows: AuditRow[] }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <View style={styles.table} accessibilityRole="list" accessibilityLabel={title}>
      <Text style={[styles.head, { color: theme.text }]}>{title}</Text>
      <View style={[styles.line, { borderColor: theme.borderStrong }]}>
        <Text style={[styles.cell, styles.th, { color: theme.textSoft }]}>{t('builder.audit.where')}</Text>
        <Text style={[styles.cell, styles.th, { color: theme.textSoft }]}>{t('builder.audit.before')}</Text>
        <Text style={[styles.cell, styles.th, { color: theme.textSoft }]}>{t('builder.audit.after')}</Text>
      </View>
      {rows.map((r, i) => (
        <View key={i} style={[styles.line, { borderColor: theme.border }]}>
          <Text style={[styles.cell, { color: theme.textSoft }]} selectable>{r.label}</Text>
          <Text style={[styles.cell, { color: theme.text, backgroundColor: r.before !== '' && r.before !== r.after ? theme.dangerBg : undefined }]} selectable>{r.before || '—'}</Text>
          <Text style={[styles.cell, { color: theme.text, backgroundColor: r.after !== '' && r.before !== r.after ? theme.infoBg : undefined }]} selectable>{r.after || '—'}</Text>
        </View>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  scroll: { maxHeight: 520, flexGrow: 0, flexShrink: 1 },
  close: { marginTop: 12 },
  meta: { fontSize: FontSize.sm, marginBottom: 8 },
  head: { fontSize: FontSize.sm, fontWeight: '800', marginTop: 8, marginBottom: 4 },
  table: { marginBottom: 8 },
  line: { flexDirection: 'row', borderBottomWidth: 1, gap: 8 },
  cell: { flex: 1, minWidth: 0, fontSize: FontSize.sm, paddingVertical: 6, paddingHorizontal: 4 },
  th: { fontWeight: '800', fontSize: FontSize.xs, textTransform: 'uppercase' },
  facts: { marginBottom: 12 },
  fact: { fontSize: FontSize.sm, marginVertical: 2 },
});
