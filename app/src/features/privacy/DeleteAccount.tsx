/** "Ask to delete my account" (L254.2): needs the password and a reason; a waiting request can be withdrawn. */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { api, ApiError } from '../../lib/api';
import { useConfDate } from '../../lib/useConfDate';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { LoadNotice } from '../../ui/states';
import { Buttons, Heading, Line, useFailText } from '../accounts/parts';
import { lengthOk, type DeletionRequest } from './model';

export function DeleteAccount() {
  const { t } = useTranslation();
  const date = useConfDate();
  const qc = useQueryClient();
  const failText = useFailText();
  const current = useQuery({
    queryKey: ['my-deletion-request'],
    queryFn: () => api<{ deletion_request: DeletionRequest | null }>('me/deletion-request'),
    select: (d) => d.deletion_request,
  });
  const [open, setOpen] = useState(false);
  const [password, setPassword] = useState('');
  const [reason, setReason] = useState('');
  const [error, setError] = useState<{ text: string; password?: string } | null>(null);
  const refresh = () => void qc.invalidateQueries({ queryKey: ['my-deletion-request'] });
  const ask = useMutation({ mutationFn: () => api('me/deletion-request', { method: 'POST', body: { password, reason: reason.trim() } }), onSuccess: refresh });
  const withdraw = useMutation({ mutationFn: () => api('me/deletion-request', { method: 'DELETE' }), onSuccess: refresh });
  const close = () => { setOpen(false); setPassword(''); setReason(''); setError(null); };
  const send = () => {
    setError(null);
    ask.mutateAsync().then(close).catch((e) => {
      const wrong = e instanceof ApiError && e.code === 'current_password_wrong';
      setError({ text: failText(e), password: wrong ? failText(e) : undefined });
    });
  };
  const pending = current.data?.status === 'pending' ? current.data : null;
  const refused = current.data?.status === 'refused' ? current.data : null;

  return (
    <View>
      <Heading>{t('deletion.title')}</Heading>
      <LoadNotice of={current} />
      {pending ? (
        <>
          <Line soft={false}>{t('deletion.pending', { date: date.day(pending.requested_at, true) })}</Line>
          {withdraw.error ? <InlineMessage kind="error">{failText(withdraw.error)}</InlineMessage> : null}
          <Buttons>
            <NeuButton title={t('deletion.withdraw')} variant="secondary" loading={withdraw.isPending} onPress={() => withdraw.mutate()} />
          </Buttons>
        </>
      ) : (
        <>
          {refused ? (
            <>
              <Line soft={false}>{t('deletion.was_refused', { date: date.day(refused.decided_at ?? refused.requested_at, true) })}</Line>
              {refused.note ? <Line soft={false}>{t('deletion.refused_note', { note: refused.note })}</Line> : null}
            </>
          ) : null}
          <Line>{t('deletion.hint')}</Line>
          <Buttons>
            <NeuButton title={t('deletion.ask')} variant="ghost" flushStart onPress={() => setOpen(true)} />
          </Buttons>
        </>
      )}
      <Modal visible={open} title={t('deletion.ask')} onClose={close}>
        <Line soft={false}>{t('deletion.body')}</Line>
        <NeuInput label={t('common.password')} value={password} onChangeText={setPassword} secureTextEntry autoCapitalize="none" error={error?.password} />
        <NeuInput label={t('deletion.reason')} value={reason} onChangeText={setReason} variant="multiline" maxLength={1000} />
        {error && !error.password ? <InlineMessage kind="error">{error.text}</InlineMessage> : null}
        <Buttons>
          <NeuButton title={t('deletion.send')} variant="danger" loading={ask.isPending} disabled={!password || !lengthOk(reason, 5, 1000)} onPress={send} />
        </Buttons>
      </Modal>
    </View>
  );
}
