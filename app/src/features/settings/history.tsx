/** Who changed a setting, from what, to what and when (L248.3), read from the audit log. */
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { api } from '../../lib/api';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { Modal } from '../../ui/Modal';
import { EmptyState, LoadNotice, SkeletonList } from '../../ui/states';
import { Line, Pager } from '../accounts/parts';
import { historyText, type SettingChange } from './model';

type Page = { data: SettingChange[]; meta: { total: number; current_page: number; last_page: number } };

export function HistoryButton({ settingKey, label }: { settingKey: string; label: string }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [open, setOpen] = useState(false);
  return (
    <>
      <Pressable accessibilityRole="button" accessibilityLabel={t('settings.history_of', { label })} onPress={() => setOpen(true)} style={styles.button}>
        <Text style={[styles.text, { color: theme.link }]}>{t('settings.history')}</Text>
      </Pressable>
      <Modal visible={open} title={t('settings.history_of', { label })} onClose={() => setOpen(false)}>
        {open ? <History settingKey={settingKey} /> : null}
      </Modal>
    </>
  );
}

function History({ settingKey }: { settingKey: string }) {
  const { t } = useTranslation();
  const date = useConfDate();
  const [page, setPage] = useState(1);
  const list = useQuery({
    queryKey: ['admin-settings-history', settingKey, page],
    queryFn: () => api<Page>(`admin/settings/history?key=${encodeURIComponent(settingKey)}&page=${page}`),
    placeholderData: (previous) => previous,
  });
  const meta = list.data?.meta;
  return (
    <View>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={3} /> : null}
      {list.data?.data.length === 0 ? <EmptyState title={t('settings.no_history')} /> : null}
      {(list.data?.data ?? []).map((c, i) => (
        <View key={`${c.at}-${i}`} style={styles.entry}>
          <Line soft={false}>{[date.dateTime(c.at), c.by?.name ?? t('admin.system_actor')].join(' · ')}</Line>
          <Line>{t('settings.history_change', { old: historyText(c.old), new: historyText(c.new) })}</Line>
          {c.applies_from ? <Line>{t('settings.history_applies', { date: date.day(c.applies_from, true) })}</Line> : null}
        </View>
      ))}
      {meta && meta.last_page > 1 ? <Pager page={meta.current_page} last={meta.last_page} total={meta.total} onPage={setPage} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  button: { minHeight: 44, minWidth: 44, alignSelf: 'flex-start', justifyContent: 'center' },
  text: { fontFamily: Fonts.bodySemi, fontSize: FontSize.xs },
  entry: { marginBottom: 12 },
});
