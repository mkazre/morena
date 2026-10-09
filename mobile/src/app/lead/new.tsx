// New lead with the same duplicate guard as the web (HTTP 409 → confirm) and POPIA consent.
import { router } from 'expo-router';
import { useState } from 'react';
import { Switch, Text, View } from 'react-native';
import { Button, Chip, Field, Label, Muted, Screen } from '../../components/ui';
import { api, ApiError } from '../../lib/api';
import { confirm, notice } from '../../lib/dialog';
import { colors } from '../../lib/theme';

const SOURCES = [['referral', 'Referral'], ['walk_in', 'Walk-in'], ['website', 'Website'], ['whatsapp', 'WhatsApp'], ['portal', 'Portals']] as const;

export default function NewLead() {
  const [f, setF] = useState({ name: '', phone: '', email: '', interest_description: '', source: 'referral', marketing_consent: false });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof f) => (v: any) => setF((x) => ({ ...x, [k]: v }));

  const save = async (confirmDuplicate = false) => {
    if (!f.name.trim()) { setErrors({ name: 'Required' }); return; }
    setBusy(true);
    setErrors({});
    try {
      const body = { ...f, name: f.name.trim(), consent_source: f.marketing_consent ? 'Recorded in mobile app' : undefined, confirm_duplicate: confirmDuplicate || undefined };
      const res = await api<{ data: { id: number } }>('/leads', { method: 'POST', body });
      router.replace(`/lead/${res.data.id}`);
    } catch (e: any) {
      setBusy(false);
      if (e instanceof ApiError && e.status === 409 && e.data?.duplicates) {
        const list = e.data.duplicates.map((d: any) => `• ${d.name}${d.phone ? ' · ' + d.phone : ''} — ${d.agent || 'unassigned'}, ${d.status}`).join('\n');
        if (await confirm('Already in the CRM?', 'This client may already exist:\n\n' + list, 'Add anyway')) save(true);
        return;
      }
      if (e instanceof ApiError && Object.keys(e.errors).length) {
        setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])));
        return;
      }
      notice('Not saved', e.message);
    }
  };

  return (
    <Screen>
      <Field label="Name *" value={f.name} onChangeText={set('name')} autoCapitalize="words" error={errors.name} />
      <Field label="Phone" value={f.phone} onChangeText={set('phone')} keyboardType="phone-pad" placeholder="082 123 4567" error={errors.phone} />
      <Field label="Email" value={f.email} onChangeText={set('email')} keyboardType="email-address" autoCapitalize="none" error={errors.email} />
      <Field label="Interested in" value={f.interest_description} onChangeText={set('interest_description')} placeholder="e.g. 3-bed, Sandton, up to R2.5m" error={errors.interest_description} />
      <View style={{ gap: 8 }}>
        <Label>Source</Label>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
          {SOURCES.map(([k, label]) => <Chip key={k} label={label} active={f.source === k} onPress={() => set('source')(k)} />)}
        </View>
      </View>
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#fff', borderRadius: 12, borderWidth: 1, borderColor: colors.line, padding: 14 }}>
        <View style={{ flex: 1 }}>
          <Text style={{ fontWeight: '600', color: colors.ink }}>Client agreed to marketing</Text>
          <Muted>POPIA: only switch on if they said yes to new listings and newsletters.</Muted>
        </View>
        <Switch value={f.marketing_consent} onValueChange={set('marketing_consent')} trackColor={{ true: colors.maroonLight }} thumbColor={f.marketing_consent ? colors.maroon : '#f4f3f4'} />
      </View>
      <Button title="Add lead" icon="checkmark" onPress={() => save()} loading={busy} />
    </Screen>
  );
}
