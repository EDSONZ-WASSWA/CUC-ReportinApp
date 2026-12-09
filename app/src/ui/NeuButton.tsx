import { ActivityIndicator, Pressable, StyleSheet, Text } from 'react-native';

import { Colors, FontSize, Radius } from '../constants/theme';

type Props = {
  title: string;
  onPress: () => void;
  variant?: 'primary' | 'secondary' | 'danger';
  disabled?: boolean;
  loading?: boolean;
};

/** Neumorphic control (spec 7.4): raised soft shadows, navy primary. Touch target >= 44pt. */
export function NeuButton({ title, onPress, variant = 'primary', disabled, loading }: Props) {
  const pressedStyle = variant === 'primary' ? styles.primaryPressed : styles.softPressed;
  return (
    <Pressable
      accessibilityRole="button"
      disabled={disabled || loading}
      onPress={onPress}
      style={({ pressed }) => [
        styles.base,
        variant === 'primary' && styles.primary,
        variant === 'secondary' && styles.soft,
        variant === 'danger' && styles.danger,
        (pressed || loading) && pressedStyle,
        (disabled || loading) && styles.disabled,
      ]}
    >
      {loading ? (
        <ActivityIndicator color={variant === 'secondary' ? Colors.navy : Colors.white} />
      ) : (
        <Text style={[styles.label, variant === 'secondary' ? styles.labelDark : styles.labelLight]}>{title}</Text>
      )}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  base: {
    minHeight: 48,
    borderRadius: Radius.control,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 20,
    marginVertical: 6,
  },
  primary: {
    backgroundColor: Colors.navy,
    shadowColor: '#ffffff',
    shadowOpacity: 0.9,
    shadowRadius: 8,
    shadowOffset: { width: -3, height: -3 },
    elevation: 5,
  },
  primaryPressed: { opacity: 0.85, transform: [{ scale: 0.985 }] },
  soft: {
    backgroundColor: Colors.neuBase,
    shadowColor: '#003365',
    shadowOpacity: 0.18,
    shadowRadius: 14,
    shadowOffset: { width: 6, height: 6 },
    elevation: 3,
    borderWidth: 1,
    borderColor: 'rgba(255,255,255,0.9)',
  },
  softPressed: { opacity: 0.8, transform: [{ scale: 0.985 }] },
  danger: { backgroundColor: Colors.danger },
  disabled: { opacity: 0.55 },
  label: { fontSize: FontSize.base, fontWeight: '600' },
  labelLight: { color: Colors.white },
  labelDark: { color: Colors.navy },
});
