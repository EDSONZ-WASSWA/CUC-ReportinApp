/** Audit entries as cards, each opening its detail; the audit and security pages share it. */
import { useState } from 'react';
import { Pressable, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useConfDate } from '../../lib/useConfDate';
import { GlassCard } from '../../ui/GlassCard';
import { Heading, Line } from '../accounts/parts';
import { AuditDetail, useSubjectText } from '../admin/AuditDetail';
import { actionName, type AuditRow } from './model';

export function AuditList({ rows }: { rows: AuditRow[] }) {
  const { t } = useTranslation();
  const date = useConfDate();
  const subject = useSubjectText();
  const [open, setOpen] = useState<AuditRow | null>(null);
  return (
    <>
      {rows.map((row) => {
        const name = actionName(t, row.action);
        const who = row.user?.name ?? t('admin.system_actor');
        return (
          <Pressable key={row.id} accessibilityRole="button" accessibilityLabel={`${name}, ${who}: ${t('builder.audit.open')}`} onPress={() => setOpen(row)}>
            <GlassCard style={styles.row}>
              <Heading>{name}</Heading>
              <Line>{[who, date.dateTime(row.at), subject(row), row.ip].filter(Boolean).join(' · ')}</Line>
              {row.redacted?.length ? <Line>{t('audit.note_hidden')}</Line> : null}
            </GlassCard>
          </Pressable>
        );
      })}
      <AuditDetail row={open} onClose={() => setOpen(null)} />
    </>
  );
}

const styles = StyleSheet.create({ row: { marginBottom: 8 } });
