/**
 * The paper scans on a request as links (D4): the IT admin opens the paper form they are to build. The
 * download goes through the one API client with the bearer token (`forms.design` may read the files).
 */
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { InlineMessage } from '../../ui/InlineMessage';
import type { FormRequest } from '../builder/api';
import { downloadExport } from '../reports/download';

export function RequestScans({ request }: { request: Pick<FormRequest, 'id' | 'files'> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [error, setError] = useState<string | null>(null);
  if (request.files.length === 0) return null;
  const open = async (id: number, name: string) => {
    setError(null);
    try { await downloadExport(`form-requests/${request.id}/files/${id}`, name); } catch { setError(t('builder.req.scan_failed')); }
  };
  return (
    <View>
      {request.files.map((f) => (
        <Text
          key={f.id}
          accessibilityRole="link"
          accessibilityLabel={t('builder.req.open_scan', { name: f.name })}
          style={[styles.link, { color: theme.link }]}
          numberOfLines={1}
          onPress={() => void open(f.id, f.name)}
        >
          {f.name}
        </Text>
      ))}
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
    </View>
  );
}

const styles = StyleSheet.create({ link: { fontSize: FontSize.sm, fontWeight: '600', paddingVertical: 10, minHeight: 44, textDecorationLine: 'underline' } });
