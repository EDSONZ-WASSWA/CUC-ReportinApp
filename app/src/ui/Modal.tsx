import type { ReactNode } from 'react';
import { Modal as RnModal, Pressable, StyleSheet, Text } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../constants/theme';
import { useTheme } from '../lib/theme';
import { GlassCard } from './GlassCard';

/** Simple centred dialog used for notes/confirmations. */
export function Modal({
  visible,
  title,
  onClose,
  children,
}: {
  visible: boolean;
  title: string;
  onClose: () => void;
  children: ReactNode;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <RnModal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <Pressable style={styles.backdrop} onPress={onClose} accessibilityRole="button" accessibilityLabel={t('common.close')}>
        <Pressable onPress={(e) => e.stopPropagation()} style={styles.cardWrap}>
          <GlassCard>
            <Text style={[styles.title, { color: theme.text }]}>{title}</Text>
            {children}
          </GlassCard>
        </Pressable>
      </Pressable>
    </RnModal>
  );
}

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    backgroundColor: 'rgba(11,31,51,0.4)',
    alignItems: 'center',
    justifyContent: 'center',
    padding: 20,
  },
  cardWrap: { width: '100%', maxWidth: 480 },
  title: { fontSize: FontSize.lg, fontWeight: '700', marginBottom: 12 },
});
