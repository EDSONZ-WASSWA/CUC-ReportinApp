import { useEffect } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { ApiError } from '../../lib/api';
import { Colors, FontSize, Fonts } from '../../constants/theme';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { EmptyState, ErrorState, SkeletonBlock } from '../../ui/states';
import { useAnnouncement, useInbox, useMarkAnnouncementRead } from './api';
import { AttachmentLink } from './Attachment';
import { mayMarkRead, type InboxAnnouncement } from './model';

/**
 * Everyone's announcement inbox, 25 a page. Unread items are emphasised and tapping marks them read.
 * `openId` (from a notification) reads that one announcement and opens it (L203.5).
 */
export function AnnouncementInbox({ openId, onClose }: { openId?: number; onClose?: () => void }) {
  const { data, error, refetch, hasNextPage, isFetchingNextPage, fetchNextPage } = useInbox();
  const { t } = useTranslation();
  const markRead = useMarkAnnouncementRead();
  const rows = (data?.pages ?? []).flatMap((p) => p.data);
  const one = useAnnouncement(openId);
  const gone = one.error instanceof ApiError && one.error.status === 404;
  const target = openId && !gone ? one.data : undefined;

  // Its own state says whether it is published; without one (an older server) the inbox tells.
  const unread = target && (target.state || data) && mayMarkRead(target, rows, !!hasNextPage) ? target.id : undefined;
  const { mutate } = markRead;
  useEffect(() => {
    if (unread) mutate(unread);
  }, [unread, mutate]);

  return (
    <>
      {!data && !error ? <SkeletonBlock lines={4} /> : null}
      {error ? <ErrorState message={error.message} onRetry={() => void refetch()} /> : null}
      {data && rows.length === 0 ? <EmptyState title={t('announcements.empty')} /> : null}
      {openId && gone ? <EmptyState title={t('announcements.gone')} /> : null}
      {openId && one.error && !gone ? <ErrorState message={one.error.message} onRetry={() => void one.refetch()} /> : null}
      {rows.map((a) => (
        <GlassCard key={a.id} style={[styles.card, !a.read && styles.unread]}>
          <Pressable onPress={() => !a.read && mutate(a.id)} accessibilityRole="button" accessibilityLabel={a.read ? undefined : `${t('announcements.unread')}. ${a.title}. ${a.body}`}>
            <Body a={a} />
          </Pressable>
          {a.attachment ? <AttachmentLink id={a.id} attachment={a.attachment} /> : null}
        </GlassCard>
      ))}
      {hasNextPage ? (
        <View style={styles.more}>
          <NeuButton title={t('announcements.load_more')} variant="secondary" loading={isFetchingNextPage} onPress={() => void fetchNextPage()} />
        </View>
      ) : null}
      <Modal visible={!!target} title={target?.title ?? ''} onClose={() => onClose?.()}>
        {target ? (
          <>
            <Body a={target} hideTitle />
            {target.attachment ? <AttachmentLink id={target.id} attachment={target.attachment} /> : null}
          </>
        ) : null}
      </Modal>
    </>
  );
}

function Body({ a, hideTitle }: { a: InboxAnnouncement; hideTitle?: boolean }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const cd = useConfDate();
  return (
    <View>
      {hideTitle ? null : (
        <View style={styles.titleRow}>
          <Text style={[styles.name, { color: !a.read ? theme.accent : theme.text }]}>{a.title}</Text>
          {!a.read ? <Text style={styles.dot} aria-hidden>●</Text> : null}
        </View>
      )}
      <Text style={[styles.meta, { color: theme.textSoft }]}>
        {[a.author ?? t('announcements.office'), cd.day(a.published_at, true), a.edited_at ? t('announcements.edited') : null].filter(Boolean).join(' · ')}
      </Text>
      <Text style={[styles.body, { color: theme.text }]}>{a.body}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 8 },
  unread: { borderLeftWidth: 3, borderLeftColor: Colors.teal },
  titleRow: { flexDirection: 'row', justifyContent: 'space-between', gap: 8 },
  name: { flex: 1, fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  body: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 6 },
  dot: { color: Colors.teal, fontSize: 10, marginTop: 4 },
  more: { alignItems: 'center', marginVertical: 8 },
});
