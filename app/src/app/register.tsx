import { router } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, LightTheme, Radius } from '../constants/theme';
import { api, ApiError } from '../lib/api';
import { GlassCard } from '../ui/GlassCard';
import { NeuButton } from '../ui/NeuButton';
import { NeuInput } from '../ui/NeuInput';
import { Screen } from '../ui/Screen';

type District = { id: number; name: string };
type Zone = { id: number; code: string; name: string; type: string; districts: District[] };
type Directory = { conferences: { id: number; name: string; zones: Zone[] }[] };

const POSITIONS = [
  { key: 'district_pastor', label: 'District Pastor', hint: 'Leads the district. Only one per district.' },
  { key: 'associate', label: 'Associate Pastor', hint: 'Assists the district pastor.' },
] as const;

export default function Register() {
  const [zones, setZones] = useState<Zone[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [position, setPosition] = useState<'district_pastor' | 'associate'>('district_pastor');
  const [zoneId, setZoneId] = useState<number | null>(null);
  const [districtId, setDistrictId] = useState<number | null>(null);
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});

  useEffect(() => {
    api<Directory>('directory/registration', { auth: false })
      .then((data) => {
        const first = data.conferences[0];
        setZones(first?.zones ?? []);
        if (!first) setLoadError('No conference is open for registration yet.');
      })
      .catch((e) => setLoadError(e instanceof ApiError ? e.message : 'Could not load the district list.'));
  }, []);

  const selectedZone = zones.find((z) => z.id === zoneId) ?? null;
  const valid =
    name.trim().length >= 2 &&
    phone.trim() &&
    email.includes('@') &&
    password.length >= 8 &&
    password === confirm &&
    districtId !== null &&
    accepted;

  async function submit() {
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
          position,
          accept_policy: true,
        },
      });
      router.replace({ pathname: '/pending', params: { fresh: '1' } });
    } catch (e) {
      if (e instanceof ApiError) {
        setError(e.message);
        if (e.fields) setFieldErrors(e.fields);
      } else setError('Registration failed. Please try again.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Screen>
      <View style={styles.page}>
        <Text style={styles.heading}>Register as a pastor</Text>
        <Text style={styles.sub}>
          Your account is reviewed by a conference officer before you can use the app.
        </Text>

        <GlassCard>
          {loadError ? <Text style={styles.errorBanner}>{loadError}</Text> : null}
          {error ? <Text style={styles.errorBanner}>{error}</Text> : null}

          <NeuInput label="Full name" value={name} onChangeText={setName} error={fieldErrors.name?.[0]} />
          <NeuInput
            label="Phone (e.g. 0772 123 456)"
            keyboardType="phone-pad"
            value={phone}
            onChangeText={setPhone}
            error={fieldErrors.phone?.[0]}
          />
          <NeuInput
            label="Email"
            autoCapitalize="none"
            keyboardType="email-address"
            value={email}
            onChangeText={setEmail}
            error={fieldErrors.email?.[0]}
          />
          <NeuInput
            label="Password (8+ characters, letters and numbers)"
            secureTextEntry
            value={password}
            onChangeText={setPassword}
            error={fieldErrors.password?.[0]}
          />
          <NeuInput
            label="Confirm password"
            secureTextEntry
            value={confirm}
            onChangeText={setConfirm}
            error={confirm && password !== confirm ? 'Passwords do not match.' : undefined}
          />

          <Text style={styles.sectionLabel}>Your position</Text>
          {POSITIONS.map((p) => (
            <Pressable
              key={p.key}
              onPress={() => setPosition(p.key)}
              style={[styles.choice, position === p.key && styles.choiceActive]}
              accessibilityRole="radio"
              accessibilityState={{ selected: position === p.key }}
            >
              <Text style={[styles.choiceTitle, position === p.key && styles.choiceTitleActive]}>{p.label}</Text>
              <Text style={styles.choiceHint}>{p.hint}</Text>
            </Pressable>
          ))}

          <Text style={styles.sectionLabel}>Zone / station</Text>
          <View style={styles.zoneRow}>
            {zones.map((z) => (
              <Pressable
                key={z.id}
                onPress={() => {
                  setZoneId(z.id);
                  setDistrictId(null);
                }}
                style={[styles.chip, zoneId === z.id && styles.chipActive]}
                accessibilityRole="button"
              >
                <Text style={[styles.chipText, zoneId === z.id && styles.chipTextActive]}>{z.name}</Text>
              </Pressable>
            ))}
          </View>

          {selectedZone ? (
            <>
              <Text style={styles.sectionLabel}>District in {selectedZone.name}</Text>
              <View style={styles.districtList}>
                {selectedZone.districts.map((d) => (
                  <Pressable
                    key={d.id}
                    onPress={() => setDistrictId(d.id)}
                    style={[styles.districtRow, districtId === d.id && styles.districtRowActive]}
                    accessibilityRole="button"
                  >
                    <Text style={[styles.districtName, districtId === d.id && styles.choiceTitleActive]}>{d.name}</Text>
                  </Pressable>
                ))}
              </View>
            </>
          ) : null}
          {fieldErrors.district_id ? <Text style={styles.errText}>{fieldErrors.district_id[0]}</Text> : null}

          <Pressable onPress={() => setAccepted(!accepted)} style={styles.policyRow} accessibilityRole="checkbox" accessibilityState={{ checked: accepted }}>
            <View style={[styles.checkbox, accepted && styles.checkboxOn]}>{accepted ? <Text style={styles.tick}>✓</Text> : null}</View>
            <Text style={styles.policyText}>
              I accept that my data is used for the Conference&apos;s reporting work, as described in the data policy.
            </Text>
          </Pressable>

          <NeuButton title="Submit registration" onPress={submit} loading={busy} disabled={!valid} />
          <Pressable onPress={() => router.back()} style={styles.backRow} accessibilityRole="button">
            <Text style={styles.backLink}>Back to sign in</Text>
          </Pressable>
        </GlassCard>
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  page: { width: '100%', maxWidth: 560, alignSelf: 'center' },
  heading: { fontSize: FontSize.xl, fontWeight: '700', color: Colors.navy, marginBottom: 4 },
  sub: { fontSize: FontSize.sm, color: LightTheme.textSoft, marginBottom: 16 },
  sectionLabel: { fontSize: FontSize.sm, fontWeight: '700', color: LightTheme.textSoft, marginTop: 10, marginBottom: 6 },
  zoneRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: {
    borderRadius: Radius.pill,
    backgroundColor: Colors.neuBase,
    paddingVertical: 8,
    paddingHorizontal: 14,
    borderWidth: 1,
    borderColor: 'rgba(0,51,101,0.18)',
  },
  chipActive: { backgroundColor: Colors.navy, borderColor: Colors.navy },
  chipText: { color: LightTheme.text, fontSize: FontSize.sm, fontWeight: '600' },
  chipTextActive: { color: Colors.white },
  districtList: { maxHeight: 220 },
  districtRow: {
    paddingVertical: 10,
    paddingHorizontal: 12,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: 'rgba(0,51,101,0.12)',
    marginBottom: 6,
    backgroundColor: 'rgba(255,255,255,0.4)',
  },
  districtRowActive: { borderColor: Colors.navy, backgroundColor: 'rgba(0,51,101,0.08)' },
  districtName: { fontSize: FontSize.base, color: LightTheme.text },
  choice: {
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: 'rgba(0,51,101,0.15)',
    backgroundColor: Colors.neuBase,
    padding: 12,
    marginBottom: 8,
  },
  choiceActive: { borderColor: Colors.navy, backgroundColor: 'rgba(0,51,101,0.08)' },
  choiceTitle: { fontWeight: '700', color: LightTheme.text, fontSize: FontSize.base },
  choiceTitleActive: { color: Colors.navy },
  choiceHint: { fontSize: FontSize.xs, color: LightTheme.textSoft, marginTop: 2 },
  policyRow: { flexDirection: 'row', alignItems: 'flex-start', marginVertical: 14, gap: 10 },
  checkbox: {
    width: 24,
    height: 24,
    borderRadius: 8,
    borderWidth: 2,
    borderColor: Colors.navy,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: 1,
  },
  checkboxOn: { backgroundColor: Colors.navy },
  tick: { color: Colors.white, fontWeight: '800' },
  policyText: { flex: 1, fontSize: FontSize.sm, color: LightTheme.text },
  errorBanner: {
    color: Colors.danger,
    backgroundColor: 'rgba(179, 38, 30, 0.08)',
    borderRadius: 12,
    padding: 10,
    marginBottom: 12,
    overflow: 'hidden',
  },
  errText: { color: Colors.danger, fontSize: FontSize.xs, marginTop: 4 },
  backRow: { alignItems: 'center', marginTop: 8 },
  backLink: { color: Colors.teal, fontWeight: '600', fontSize: FontSize.sm },
});
