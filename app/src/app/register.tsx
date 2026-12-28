import { router } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize } from '../constants/theme';
import { CascadeFields } from '../features/accounts/CascadePicker';
import { EMPTY_PICK, type Choice } from '../features/accounts/model';
import { api, ApiError } from '../lib/api';
import { useTerms } from '../i18n/useTerms';
import { isValidPassword, passwordErrorText, passwordRuleText } from '../lib/passwordRule';
import {
  churchesOf, churchIdForRequest, churchStep, placeComplete, registerErrorKey, registerPosition, registerReviewKey, REGISTER_ROLES, type RegisterPosition,
} from '../lib/registration';
import { useTheme } from '../lib/theme';
import { GlassCard } from '../ui/GlassCard';
import { NeuButton } from '../ui/NeuButton';
import { NeuInput } from '../ui/NeuInput';
import { Screen } from '../ui/Screen';

type District = { id: number; name: string; churches?: { id: number; name: string }[] };
type Zone = { id: number; code: string; name: string; type: string; districts: District[] };
type Directory = { conferences: { id: number; name: string; zones: Zone[] }[] };

export default function Register() {
  const { t } = useTranslation();
  const terms = useTerms();
  const { theme } = useTheme();
  const [zones, setZones] = useState<Zone[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [pick, setPick] = useState<Choice>(EMPTY_PICK);
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});

  useEffect(() => {
    api<Directory>('directory/registration', { auth: false })
      .then((data) => {
        const first = data.conferences[0];
        setZones(first?.zones ?? []);
        if (!first) setLoadError(t('auth.no_conference_open'));
      })
      .catch((e) => setLoadError(e instanceof ApiError ? e.message : t('auth.load_districts_failed')));
  }, [t]);

  const position = registerPosition(pick);
  const { zone_id: zoneId, district_id: districtId, church_id: churchId } = pick;
  const districts = zones.find((z) => z.id === zoneId)?.districts ?? [];
  const churches = churchesOf(districts, districtId);
  const HINTS: Record<RegisterPosition, string> = {
    district_pastor: t('auth.position_pastor_hint'),
    associate_pastor: t('auth.position_associate_hint'),
    church_treasurer: t('auth.position_treasurer_hint'),
    assistant_treasurer: t('auth.position_assistant_treasurer_hint'),
  };
  const valid =
    name.trim().length >= 2 &&
    phone.trim() &&
    email.includes('@') &&
    isValidPassword(password) &&
    password === confirm &&
    position !== null &&
    placeComplete({ position, districtId, churchId, districts }) &&
    accepted;

  async function submit() {
    if (!position) return;
    const churchForRequest = churchIdForRequest({ position, districtId, churchId, districts });
    setError(null);
    setFieldErrors({});
    setBusy(true);
    try {
      await api('auth/register', {
        method: 'POST',
        auth: false,
        body: {
          name: name.trim(),
          phone: phone.trim(),
          email: email.trim(),
          password,
          zone_id: zoneId,
          district_id: districtId,
          ...(churchForRequest !== undefined ? { church_id: churchForRequest } : {}),
          position,
          claims_zone_leadership: position === 'district_pastor' && pick.zone_leader,
          accept_policy: true,
        },
      });
      router.replace({ pathname: '/pending', params: { fresh: '1' } });
    } catch (e) {
      if (e instanceof ApiError) {
        const key = e.status === 422 ? registerErrorKey(e.code) : null;
        setError(key ? t(key) : e.message);
        if (e.fields) setFieldErrors(e.fields);
      } else setError(t('auth.register_failed'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Screen>
      <View style={styles.page}>
        <Text style={[styles.heading, { color: theme.text }]}>{t('auth.register_title')}</Text>
        <Text style={[styles.sub, { color: theme.textSoft }]}>
          {t(registerReviewKey(position ?? 'district_pastor'), { approver: terms.role('district_pastor').toLowerCase() })}
        </Text>

        <GlassCard>
          {loadError ? <Text style={[styles.errorBanner, { color: theme.danger, backgroundColor: theme.dangerBg }]}>{loadError}</Text> : null}
          {error ? <Text style={[styles.errorBanner, { color: theme.danger, backgroundColor: theme.dangerBg }]}>{error}</Text> : null}

          <NeuInput label={t('common.full_name')} value={name} onChangeText={setName} error={fieldErrors.name?.[0]} />
          <NeuInput
            label={t('auth.phone_label')}
            keyboardType="phone-pad"
            value={phone}
            onChangeText={setPhone}
            error={fieldErrors.phone?.[0]}
          />
          <NeuInput
            label={t('common.email')}
            autoCapitalize="none"
            keyboardType="email-address"
            value={email}
            onChangeText={setEmail}
            error={fieldErrors.email?.[0]}
          />
          <NeuInput
            label={t('auth.password_label')}
            secureTextEntry
            value={password}
            onChangeText={setPassword}
            error={fieldErrors.password?.[0] ?? passwordErrorText(password, t)}
            hint={passwordRuleText(t)}
          />
          <NeuInput
            label={t('auth.confirm_password')}
            secureTextEntry
            value={confirm}
            onChangeText={setConfirm}
            error={confirm && password !== confirm ? t('auth.passwords_mismatch') : undefined}
          />

          <CascadeFields
            options={REGISTER_ROLES}
            value={pick}
            onChange={setPick}
            zones={zones}
            churches={churches}
            errorAt={['district_id', 'church_id', 'zone_id'].map((field) => ({ field, message: fieldErrors[field]?.[0] ?? '' })).find((e) => e.message) ?? null}
          />
          {position ? <Text style={[styles.choiceHint, { color: theme.textSoft }]}>{HINTS[position]}</Text> : null}
          {position && churchStep(position) !== 'none' && districtId !== null && churches.length === 0 ? (
            <Text style={[styles.choiceHint, { color: theme.textSoft }]}>{t('auth.no_churches_listed')}</Text>
          ) : null}
          {position === 'associate_pastor' && districtId !== null ? <Text style={[styles.choiceHint, { color: theme.textSoft }]}>{t('auth.church_optional_hint')}</Text> : null}
          {pick.zone_leader ? <Text style={[styles.choiceHint, { color: theme.textSoft }]}>{t('auth.claim_leadership_hint')}</Text> : null}

          <Pressable onPress={() => setAccepted(!accepted)} style={styles.policyRow} accessibilityRole="checkbox" accessibilityState={{ checked: accepted }}>
            <View style={[styles.checkbox, { borderColor: theme.accent }, accepted && { backgroundColor: theme.accent }]}>{accepted ? <Text style={[styles.tick, { color: theme.card }]}>✓</Text> : null}</View>
            <Text style={[styles.policyText, { color: theme.text }]}>
              {t('auth.policy_accept')}
            </Text>
          </Pressable>

          <NeuButton title={t('auth.submit_registration')} onPress={submit} loading={busy} disabled={!valid} />
          <Pressable onPress={() => (router.canGoBack() ? router.back() : router.replace('/login' as never))} style={styles.backRow} accessibilityRole="button">
            <Text style={[styles.backLink, { color: theme.link }]}>{t('auth.back_to_signin')}</Text>
          </Pressable>
        </GlassCard>
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  page: { width: '100%', maxWidth: 560, alignSelf: 'center' },
  heading: { fontSize: FontSize.xl, fontWeight: '700', marginBottom: 4 },
  sub: { fontSize: FontSize.sm, marginBottom: 16 },
  choiceHint: { fontSize: FontSize.xs, marginTop: 2 },
  policyRow: { flexDirection: 'row', alignItems: 'flex-start', marginVertical: 14, gap: 10 },
  checkbox: {
    width: 24,
    height: 24,
    borderRadius: 8,
    borderWidth: 2,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: 1,
  },
  tick: { fontWeight: '800' },
  policyText: { flex: 1, fontSize: FontSize.sm },
  errorBanner: {
    borderRadius: 12,
    padding: 10,
    marginBottom: 12,
    overflow: 'hidden',
  },
  backRow: { alignItems: 'center', marginTop: 8 },
  backLink: { color: Colors.teal, fontWeight: '600', fontSize: FontSize.sm },
});
