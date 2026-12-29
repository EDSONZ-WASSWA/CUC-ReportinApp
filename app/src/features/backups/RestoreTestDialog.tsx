/** Record a restore test (L242, L261.3): when it was done, whether it worked, and any notes. */
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { api } from '../../lib/api';
import { useConfDate } from '../../lib/useConfDate';
import { DatePicker } from '../../ui/DatePicker';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { NeuSelect } from '../../ui/NeuSelect';
import { Line, useFailText } from '../accounts/parts';
import { restoreBody, restoreReady, type Backup, type RestoreDraft } from './model';

export function RestoreTestDialog({ backup, onClose, onSaved }: { backup: Backup | null; onClose: () => void; onSaved: () => void }) {
  const { t } = useTranslation();
  return (
    <Modal visible={backup !== null} title={t('backups.record_restore')} onClose={onClose}>
      {backup ? <Fields backup={backup} onSaved={onSaved} /> : null}
    </Modal>
  );
}

function Fields({ backup, onSaved }: { backup: Backup; onSaved: () => void }) {
  const { t } = useTranslation();
  const today = useConfDate().today();
  const failText = useFailText();
  const qc = useQueryClient();
  const [draft, setDraft] = useState<RestoreDraft>({ tested_on: today, result: 'passed', notes: '' });
  const save = useMutation({
    mutationFn: () => api(`backups/${backup.id}/restore-tests`, { method: 'POST', body: restoreBody(draft) }),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['backups'] });
      void qc.invalidateQueries({ queryKey: ['admin-overview'] });
      onSaved();
    },
  });
  return (
    <>
      <Line>{backup.file_name ?? t('backups.no_file')}</Line>
      <DatePicker label={t('backups.tested_on')} value={draft.tested_on} onChange={(tested_on) => setDraft({ ...draft, tested_on })} max={today} />
      <NeuSelect
        label={t('backups.restore_result')}
        value={draft.result}
        options={[{ value: 'passed', label: t('backups.result.passed') }, { value: 'failed', label: t('backups.result.failed') }]}
        onChange={(result) => setDraft({ ...draft, result: result as RestoreDraft['result'] })}
      />
      <NeuInput label={t('backups.restore_notes')} variant="multiline" value={draft.notes} onChangeText={(notes) => setDraft({ ...draft, notes })} maxLength={2000} />
      {save.error ? <InlineMessage kind="error">{failText(save.error)}</InlineMessage> : null}
      <NeuButton title={t('common.save')} loading={save.isPending} disabled={!restoreReady(draft, today)} onPress={() => save.mutate()} />
    </>
  );
}
