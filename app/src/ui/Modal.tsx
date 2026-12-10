import type { ReactNode } from 'react';
import { Modal as RnModal, Pressable, StyleSheet, Text } from 'react-native';

import { Colors, FontSize } from '../constants/theme';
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
  return (
    <RnModal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <Pressable style={styles.backdrop} onPress={onClose}>
        <Pressable onPress={(e) => e.stopPropagation()} style={styles.cardWrap}>
          <GlassCard>
            <Text style={styles.title}>{title}</Text>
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
  title: { fontSize: FontSize.lg, fontWeight: '700', color: Colors.navy, marginBottom: 12 },
});
