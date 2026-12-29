/** Small pieces the account and posting screens share. */
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { copyText } from '../../lib/copy';
import { ApiError } from '../../lib/api';
import { formatDateTime } from '../../lib/format';
import { useTheme } from '../../lib/theme';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { retiredErrorKey } from '../structure/model';
import { useHolders } from './api';
import { holderQueries, type Choice } from './model';

export function Line({ children, soft = true }: { children: React.ReactNode; soft?: boolean }) {
  const { theme } = useTheme();
  return <Text style={[styles.line, { color: soft ? theme.textSoft : theme.text }]}>{children}</Text>;
}

export function Heading({ children }: { children: React.ReactNode }) {
  const { theme } = useTheme();
  return <Text accessibilityRole="header" style={[styles.heading, { color: theme.text }]}>{children}</Text>;
}

export function Buttons({ children }: { children: React.ReactNode }) {
  return <View style={styles.buttons}>{children}</View>;
}

export function Pager({ page, last, total, onPage }: { page: number; last: number; total: number; onPage: (page: number) => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  if (last <= 1) return null;
  return (
    <View style={styles.pager}>
      <NeuButton title={t('accounts.previous')} variant="secondary" disabled={page <= 1} onPress={() => onPage(page - 1)} />
      <Text style={[styles.line, { color: theme.textSoft }]}>{t('accounts.page_of', { page, last, total })}</Text>
      <NeuButton title={t('accounts.next')} variant="secondary" disabled={page >= last} onPress={() => onPage(page + 1)} />
    </View>
  );
}

export type Ask = { title: string; body: string; action: string; danger?: boolean; run: () => void };

/** One question before an action that cannot be undone from the same place. */
export function ConfirmDialog({ ask, onClose }: { ask: Ask | null; onClose: () => void }) {
  const { t } = useTranslation();
  return (
    <Modal visible={ask !== null} title={ask?.title ?? ''} onClose={onClose}>
      {ask ? (
        <>
          <Line soft={false}>{ask.body}</Line>
          <Buttons>
            <NeuButton title={ask.action} variant={ask.danger ? 'danger' : 'primary'} onPress={() => { onClose(); ask.run(); }} />
            <NeuButton title={t('common.cancel')} variant="secondary" onPress={onClose} />
          </Buttons>
        </>
      ) : null}
    </Modal>
  );
}

const CODES = ['privileged_account', 'invalid_status', 'self_action', 'posting_self', 'it_admin_role_conflict', 'district_not_in_zone', 'church_not_in_district', 'second_step_not_enabled', 'grant_not_live', 'not_pending'];

/** A refusal of an account or posting write, in the app's words where it has them. */
export function useFailText(): (error: unknown) => string {
  const { t } = useTranslation();
  return (error) => {
    const retired = retiredErrorKey(error);
    if (retired) return t(retired);
    if (error instanceof ApiError) {
      if (error.status === 0) return t('accounts.no_connection');
      if (CODES.includes(error.code)) return t(`accounts.error.${error.code}`);
      const first = error.fields ? Object.values(error.fields).flat()[0] : undefined;
      return first ?? error.message;
    }
    return error instanceof Error ? error.message : t('common.failed');
  };
}

export function warningText(t: (key: string, fallback: string) => string, code: string): string {
  return t(`admin.posting_warning.${code}`, code.replace(/_/g, ' '));
}

export function Warnings({ codes }: { codes: string[] }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  if (codes.length === 0) return null;
  return (
    <View style={[styles.warn, { borderColor: theme.warnText }]} accessibilityRole="alert">
      {codes.map((c) => <Text key={c} style={[styles.line, { color: theme.warnText }]}>{warningText(t, c)}</Text>)}
    </View>
  );
}

/** Who already holds the posts the choice would fill, shown before saving (D31). */
export function HolderWarnings({ pick, enabled, exceptUserId }: { pick: Choice; enabled: boolean; exceptUserId?: number }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const holders = useHolders(holderQueries(pick), enabled).filter((p) => p.user?.id !== exceptUserId);
  const loose = pick.role === 'associate_pastor' && pick.district_id !== null && pick.church_id === null;
  if (holders.length === 0 && !loose) return null;
  return (
    <View style={[styles.warn, { borderColor: theme.warnText }]} accessibilityRole="alert">
      {holders.map((p) => (
        <Text key={p.id} style={[styles.line, { color: theme.warnText }]}>
          {t('accounts.held_by', { position: t(`accounts.position.${p.position}`, p.position), name: p.user?.name ?? '' })}
        </Text>
      ))}
      {loose ? <Text style={[styles.line, { color: theme.warnText }]}>{t('accounts.associate_without_church')}</Text> : null}
    </View>
  );
}

export type Issued = { name: string; temporary_password: string; temporary_password_expires_at: string; warnings?: string[] };

/** The temporary password (D76), shown once and then dropped. */
export function TemporaryPasswordModal({ issued, onClose }: { issued: Issued | null; onClose: () => void }) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const [copied, setCopied] = useState<boolean | null>(null);
  const close = () => { setCopied(null); onClose(); };
  return (
    <Modal visible={issued !== null} title={t('admin.temp_password_title')} onClose={close}>
      {issued ? (
        <>
          <Line>{t('admin.temp_password_for_name', { name: issued.name })}</Line>
          <Text selectable style={[styles.password, { color: theme.text, backgroundColor: theme.inputBg, borderColor: theme.glassBorder }]} accessibilityLabel={t('admin.temp_password_title')}>
            {issued.temporary_password}
          </Text>
          <Line>{t('admin.temp_password_expires', { date: formatDateTime(issued.temporary_password_expires_at, i18n.language) })}</Line>
          <Line soft={false}>{t('admin.temp_password_tell')}</Line>
          <Line>{t('admin.temp_password_once')}</Line>
          <Warnings codes={issued.warnings ?? []} />
          <Buttons>
            <NeuButton title={copied ? t('admin.temp_password_copied') : t('admin.temp_password_copy')} onPress={() => void copyText(issued.temporary_password).then(setCopied)} />
            <NeuButton title={t('common.close')} variant="secondary" onPress={close} />
          </Buttons>
          {copied === false ? <InlineMessage kind="error">{t('admin.temp_password_copy_failed')}</InlineMessage> : null}
        </>
      ) : null}
    </Modal>
  );
}

const styles = StyleSheet.create({
  line: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 4, lineHeight: 20 },
  heading: { fontSize: FontSize.base, fontFamily: Fonts.headingSemi, marginBottom: 4 },
  buttons: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 12 },
  pager: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, alignItems: 'center', justifyContent: 'center', marginTop: 12 },
  warn: { borderWidth: 1, borderRadius: 8, padding: 10, marginTop: 8 },
  password: { fontSize: FontSize.lg, fontWeight: '800', letterSpacing: 1, borderWidth: 1, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 12, marginVertical: 10, textAlign: 'center' },
});
