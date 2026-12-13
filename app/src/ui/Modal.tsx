import type { ReactNode } from 'react';
import { Modal as RnModal, Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../constants/theme';
import { useTheme } from '../lib/theme';
import { GlassCard } from './GlassCard';

/**
 * Simple centred dialog used for notes/confirmations.
 *
 * The backdrop click-catcher is a sibling of the card, never a parent: on web a
 * Pressable renders as <button>, and nesting the card's own buttons inside it
 * produced invalid <button>-in-<button> markup. onStartShouldSetResponder keeps
 * taps on the card's empty areas from reaching the backdrop on native.
 */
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
      <View style={styles.backdrop}>
        <Pressable
          style={StyleSheet.absoluteFill}
          onPress={onClose}
          accessibilityRole="button"
          accessibilityLabel={t('common.close')}
        />
        <View style={styles.cardWrap} onStartShouldSetResponder={() => true}>
          <GlassCard>
            <Text style={[styles.title, { color: theme.text }]}>{title}</Text>
            {children}
          </GlassCard>
        </View>
      </View>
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
  cardWrap: { width: '100%', maxWidth: 480, zIndex: 1, elevation: 4 },
  title: { fontSize: FontSize.lg, fontWeight: '700', marginBottom: 12 },
});
