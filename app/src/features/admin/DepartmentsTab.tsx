/** The departments of the console: create, rename, members, retire and restore, each with its history. */
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { api } from '../../lib/api';
import { useConfDate } from '../../lib/useConfDate';
import { useTerms } from '../../i18n/useTerms';
import { DatePicker } from '../../ui/DatePicker';
import { GlassCard } from '../../ui/GlassCard';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { EmptyState, LoadNotice, SkeletonList } from '../../ui/states';
import { Buttons, Heading, Line, useFailText } from '../accounts/parts';
import { useAdminMutation, useDepartmentMembers, useDepartments } from './api';
import { changeLines, departmentActions, inUseOf, type DepartmentRow, type HistoryEntry } from './departments';
import { UserPicker, type PickedUser } from './UserPicker';

type Dialog = { kind: 'members' | 'rename' | 'retire' | 'history'; row: DepartmentRow };

export function DepartmentsTab() {
  const { t } = useTranslation();
  const terms = useTerms();
  const date = useConfDate();
  const list = useDepartments(true);
  const failText = useFailText();
  const [dialog, setDialog] = useState<Dialog | null>(null);
  const [key, setKey] = useState('');
  const [name, setName] = useState('');
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);
  const create = useAdminMutation((b: { key: string; name: string }) => api('admin/departments', { method: 'POST', body: b }), ['admin-departments']);
  const restore = useAdminMutation((id: number) => api(`admin/departments/${id}/restore`, { method: 'POST' }), ['admin-departments', 'admin-department-history']);
  const done = (text: string) => { setDialog(null); setMessage({ ok: true, text }); };

  return (
    <>
      <GlassCard style={styles.card}>
        <Heading>{t('departments.add')}</Heading>
        <NeuInput label={t('admin.key_placeholder')} value={key} onChangeText={setKey} autoCapitalize="none" autoCorrect={false} />
        <NeuInput label={t('common.name')} value={name} onChangeText={setName} />
        <Buttons>
          <NeuButton
            title={t('common.add')}
            loading={create.isPending}
            disabled={!key.trim() || !name.trim()}
            onPress={() => {
              setMessage(null);
              create.mutateAsync({ key: key.trim(), name: name.trim() })
                .then(() => { setKey(''); setName(''); })
                .catch((e) => setMessage({ ok: false, text: failText(e) }));
            }}
          />
        </Buttons>
      </GlassCard>
      {message ? <InlineMessage kind={message.ok ? 'ok' : 'error'}>{message.text}</InlineMessage> : null}
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={4} /> : null}
      {(list.data ?? []).map((d) => {
        const shownName = terms.department(d.key, d.name);
        const actions = departmentActions(d);
        const about = (action: string) => `${action}: ${shownName}`;
        return (
          <GlassCard key={d.id} style={styles.card}>
            <Heading>{shownName}</Heading>
            <Line>
              {[d.key, d.kind === 'office' ? t('departments.office') : null, t('admin.members_count', { count: d.members }), d.retired_on ? t('departments.retired_on', { date: date.day(d.retired_on, true) }) : null].filter(Boolean).join(' · ')}
            </Line>
            <Buttons>
              {actions.includes('members') ? <NeuButton title={t('admin.members')} variant="secondary" accessibilityLabel={about(t('admin.members'))} onPress={() => setDialog({ kind: 'members', row: d })} /> : null}
              {actions.includes('rename') ? <NeuButton title={t('departments.rename')} variant="secondary" accessibilityLabel={about(t('departments.rename'))} onPress={() => { setMessage(null); setDialog({ kind: 'rename', row: d }); }} /> : null}
              {actions.includes('retire') ? <NeuButton title={t('departments.retire')} variant="ghost" accessibilityLabel={about(t('departments.retire'))} onPress={() => { setMessage(null); setDialog({ kind: 'retire', row: d }); }} /> : null}
              {actions.includes('restore') ? (
                <NeuButton
                  title={t('departments.restore')}
                  accessibilityLabel={about(t('departments.restore'))}
                  onPress={() => {
                    setMessage(null);
                    restore.mutateAsync(d.id).then(() => done(t('departments.restored'))).catch((e) => setMessage({ ok: false, text: failText(e) }));
                  }}
                />
              ) : null}
              <NeuButton title={t('departments.history')} variant="ghost" accessibilityLabel={about(t('departments.history'))} onPress={() => setDialog({ kind: 'history', row: d })} />
            </Buttons>
          </GlassCard>
        );
      })}
      <Modal visible={dialog !== null} title={dialog ? `${t(`departments.dialog.${dialog.kind}`)}: ${terms.department(dialog.row.key, dialog.row.name)}` : ''} onClose={() => setDialog(null)}>
        {dialog?.kind === 'members' ? <Members id={dialog.row.id} /> : null}
        {dialog?.kind === 'rename' ? <Rename row={dialog.row} onDone={() => done(t('common.saved'))} /> : null}
        {dialog?.kind === 'retire' ? <Retire row={dialog.row} onDone={() => done(t('departments.retired'))} /> : null}
        {dialog?.kind === 'history' ? <History id={dialog.row.id} /> : null}
      </Modal>
    </>
  );
}

function Members({ id }: { id: number }) {
  const { t } = useTranslation();
  const { data: members } = useDepartmentMembers(id);
  const failText = useFailText();
  const [person, setPerson] = useState<PickedUser | null>(null);
  const [error, setError] = useState<string | null>(null);
  const add = useAdminMutation((user_id: number) => api(`admin/departments/${id}/members`, { method: 'POST', body: { user_id } }), ['admin-dept-members', 'admin-departments']);
  const remove = useAdminMutation((user_id: number) => api(`admin/departments/${id}/members/${user_id}`, { method: 'DELETE' }), ['admin-dept-members', 'admin-departments']);
  return (
    <View>
      <UserPicker label={t('admin.add_member')} value={person} onChange={setPerson} />
      <Buttons>
        <NeuButton
          title={t('admin.add_member')}
          disabled={!person}
          onPress={() => { setError(null); if (person) add.mutateAsync(person.id).then(() => setPerson(null)).catch((e) => setError(failText(e))); }}
        />
      </Buttons>
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      {(members ?? []).map((m) => (
        <View key={m.id} style={styles.member}>
          <View style={{ flex: 1 }}><Line soft={false}>{m.name}</Line></View>
          <NeuButton title={t('common.remove')} variant="ghost" accessibilityLabel={`${t('common.remove')}: ${m.name}`} onPress={() => { setError(null); remove.mutateAsync(m.user_id).catch((e) => setError(failText(e))); }} />
        </View>
      ))}
    </View>
  );
}

function Rename({ row, onDone }: { row: DepartmentRow; onDone: () => void }) {
  const { t } = useTranslation();
  const failText = useFailText();
  const [name, setName] = useState(row.name);
  const [error, setError] = useState<string | null>(null);
  const save = useAdminMutation((b: { name: string }) => api(`admin/departments/${row.id}`, { method: 'PUT', body: b }), ['admin-departments', 'admin-department-history', 'config']);
  return (
    <View>
      <NeuInput label={t('common.name')} value={name} onChangeText={(v) => { setName(v); setError(null); }} maxLength={200} />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <Buttons>
        <NeuButton title={t('common.save')} loading={save.isPending} disabled={!name.trim() || name.trim() === row.name} onPress={() => save.mutateAsync({ name: name.trim() }).then(onDone).catch((e) => setError(failText(e)))} />
      </Buttons>
    </View>
  );
}

function Retire({ row, onDone }: { row: DepartmentRow; onDone: () => void }) {
  const { t } = useTranslation();
  const failText = useFailText();
  const today = useConfDate().today();
  const [on, setOn] = useState(today);
  const [error, setError] = useState<string | null>(null);
  const retire = useAdminMutation((b: { on: string }) => api(`admin/departments/${row.id}/retire`, { method: 'POST', body: b }), ['admin-departments', 'admin-department-history']);
  const send = () => {
    setError(null);
    retire.mutateAsync({ on }).then(onDone).catch((e) => {
      const used = inUseOf(e);
      if (!used) setError(failText(e));
      else {
        setError([
          used.members > 0 ? t('departments.in_use_members', { count: used.members }) : null,
          used.forms.length > 0 ? t('departments.in_use_forms', { forms: used.forms.join(', ') }) : null,
        ].filter(Boolean).join(' ') || failText(e));
      }
    });
  };
  return (
    <View>
      <Line>{t('departments.retire_body')}</Line>
      <DatePicker label={t('departments.retire_on')} value={on} onChange={(v) => { setOn(v); setError(null); }} min={today} />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <Buttons>
        <NeuButton title={t('departments.retire')} variant="danger" loading={retire.isPending} disabled={!on} onPress={send} />
      </Buttons>
    </View>
  );
}

function History({ id }: { id: number }) {
  const { t } = useTranslation();
  const date = useConfDate();
  const history = useQuery({
    queryKey: ['admin-department-history', id],
    queryFn: () => api<{ data: HistoryEntry[] }>(`admin/departments/${id}/history`),
    select: (d) => d.data,
  });
  return (
    <View>
      <LoadNotice of={history} />
      {history.isLoading ? <SkeletonList rows={2} /> : null}
      {history.data?.length === 0 ? <EmptyState title={t('departments.no_history')} /> : null}
      {(history.data ?? []).map((h) => (
        <View key={h.id} style={styles.entry}>
          <Line soft={false}>{`${t(`departments.action.${h.action.replace('department.', '')}`, h.action)} · ${date.dateTime(h.at)}${h.by ? ` · ${h.by.name}` : ''}`}</Line>
          {changeLines(h, (f) => t(`departments.field.${f}`, f)).map((line) => <Line key={line}>{line}</Line>)}
        </View>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  member: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 8 },
  entry: { marginBottom: 12 },
});
