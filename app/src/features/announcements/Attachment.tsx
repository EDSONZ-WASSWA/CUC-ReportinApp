import { useState } from 'react';
import { View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { InlineMessage } from '../../ui/InlineMessage';
import { NeuButton } from '../../ui/NeuButton';
import { downloadExport } from '../reports/download';
import type { AnnouncementAttachment } from './model';

/** The attached file of an announcement, downloaded through the signed-in API (never a public link). */
export function AttachmentLink({ id, attachment }: { id: number; attachment: AnnouncementAttachment }) {
  const { t } = useTranslation();
  const [error, setError] = useState<string | null>(null);
  const name = attachment.name ?? t('announcements.attachment');
  return (
    <View style={{ marginTop: 8, alignItems: 'flex-start' }}>
      <NeuButton
        title={t('announcements.open_attachment', { name })}
        variant="secondary"
        size="sm"
        maxLines={2}
        onPress={() => {
          setError(null);
          void downloadExport(`announcements/${id}/attachment`, attachment.name ?? `attachment-${id}`)
            .catch((e: unknown) => setError(e instanceof Error ? e.message : String(e)));
        }}
      />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
    </View>
  );
}
