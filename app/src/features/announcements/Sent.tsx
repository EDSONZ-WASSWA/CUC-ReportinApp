import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { ApiError } from '../../lib/api';
import { notStored } from '../../lib/loadState';
import { useAuth } from '../../lib/auth';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { EmptyState, LoadNotice, SkeletonBlock } from '../../ui/states';
import { useSent, useSentAction } from './api';
import { AttachmentLink } from './Attachment';
import { ComposeForm } from './Compose';
import { audienceKey, sentActions, type SentAction, type SentAnnouncement } from './model';
import { withReference } from '../../lib/requestRef';

/** The caller's own announcements (the IT admin sees every author's, named), with Edit, Hide, Unhide and Delete. */
export function SentList() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { can } = useAuth();
  const cd = useConfDate();
  const [page, setPage] = useState(1);
  const sent = useSent(page);
  const { data, error } = sent;
  const action = useSentAction();
  const [editing, setEditing] = useState<SentAnnouncement | null>(null);
  const [deleting, setDeleting] = useState<SentAnnouncement | null>(null);
  const [failed, setFailed] = useState<string | null>(null);
  const moderator = can('announcements.moderate');

  const run = (row: SentAnnouncement, a: Exclude<SentAction, 'edit'>) => {
    setFailed(null);
    action.mutate({ id: row.id, action: a }, {
      onSettled: () => setDeleting(null),
      onError: (e) => setFailed(e instanceof ApiError ? withReference(t(`announcements.err.${e.code}`, { defaultValue: e.message }), e) : e.message),
    });
  };

  const rows = data?.data ?? [];
  return (
    <>
      {!data && !error && !notStored(sent) ? <SkeletonBlock lines={3} /> : null}
      <LoadNotice of={sent} />
      {data && rows.length === 0 ? <EmptyState title={t('announcements.sent_empty')} /> : null}
      {failed ? <InlineMessage kind="error">{failed}</InlineMessage> : null}
      {rows.map((a) => {
        const tone = a.status === 'published' ? theme.report.pillGood : a.status === 'hidden' ? theme.report.pillWarn : theme.report.pillDraft;
        return (
          <GlassCard key={a.id} style={styles.card}>
            <View style={styles.head}>
              <Text style={[styles.name, { color: theme.text }]}>{a.title}</Text>
              <View style={[styles.pill, { backgroundColor: tone.bg }]}>
                <Text style={[styles.pillText, { color: tone.fg }]}>{t(`announcements.state_${a.status}`)}</Text>
              </View>
            </View>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {[
                t(audienceKey(a.audience_kind)),
                cd.day(a.published_at ?? a.created_at, true),
                a.edited_at ? t('announcements.edited') : null,
                moderator && a.author ? t('announcements.by', { name: a.author.name }) : null,
                t('admin.reads', { count: a.reads_count }),
              ].filter(Boolean).join(' · ')}
            </Text>
            <Text style={[styles.body, { color: theme.text }]} numberOfLines={3}>{a.body}</Text>
            {a.attachment ? <AttachmentLink id={a.id} attachment={a.attachment} /> : null}
            <View style={styles.buttons}>
              {sentActions(a).map((x) => (
                <NeuButton
                  key={x}
                  title={t(`announcements.action_${x}`)}
                  size="sm"
                  variant={x === 'delete' ? 'danger' : 'secondary'}
                  disabled={action.isPending}
                  accessibilityLabel={`${t(`announcements.action_${x}`)}: ${a.title}`}
                  onPress={() => (x === 'edit' ? setEditing(a) : x === 'delete' ? setDeleting(a) : run(a, x))}
                />
              ))}
            </View>
          </GlassCard>
        );
      })}
      {data && data.meta.last_page > 1 ? (
        <View style={styles.pager}>
          <NeuButton title={t('common.prev')} variant="secondary" size="sm" disabled={page <= 1} onPress={() => setPage((p) => p - 1)} />
          <Text style={[styles.meta, { color: theme.textSoft }]}>{t('common.page_x_of_y', { page: data.meta.current_page, total: data.meta.last_page })}</Text>
          <NeuButton title={t('common.next')} variant="secondary" size="sm" disabled={page >= data.meta.last_page} onPress={() => setPage((p) => p + 1)} />
        </View>
      ) : null}

      <Modal visible={!!editing} title={t('announcements.edit_title')} onClose={() => setEditing(null)}>
        {editing ? <ComposeForm key={editing.id} row={editing} onDone={() => setEditing(null)} /> : null}
      </Modal>
      <Modal visible={!!deleting} title={t('announcements.delete_title')} onClose={() => setDeleting(null)}>
        <Text style={[styles.body, { color: theme.text }]}>{t('announcements.delete_body', { title: deleting?.title ?? '' })}</Text>
        <View style={styles.buttons}>
          <NeuButton title={t('announcements.action_delete')} variant="danger" loading={action.isPending} onPress={() => deleting && run(deleting, 'delete')} />
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => setDeleting(null)} />
        </View>
      </Modal>
    </>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 8 },
  head: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: 8 },
  name: { flex: 1, fontFamily: Fonts.bodySemi, fontSize: FontSize.base },
  pill: { borderRadius: Radius.pill, paddingHorizontal: 10, paddingVertical: 3 },
  pillText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 4 },
  body: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 6 },
  buttons: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 10 },
  pager: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 16, marginVertical: 10 },
});
