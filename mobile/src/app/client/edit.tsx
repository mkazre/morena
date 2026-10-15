// Add or edit a client in the company database (?id= to edit).
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, Switch, Text, View } from 'react-native';
import { Button, Card, Chip, Field, H2, Label, Loading, Muted, Screen } from '../../components/ui';
import { api } from '../../lib/api';
import { notice } from '../../lib/dialog';
import { colors } from '../../lib/theme';
import { CLIENT_GROUPS } from '../../lib/types';
import type { ClientDetail } from './[id]';

export default function EditClient() {
  const { id } = useLocalSearchParams<{ id?: string }>();
  const [loaded, setLoaded] = useState(!id);
  const [f, setF] = useState({ name: '', type: 'individual', id_number: '', phone: '', email: '', area: '', date_of_birth: '', interest: '', notes: '' });
  const [groups, setGroups] = useState<string[]>([]);
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!id) return;
    api<ClientDetail>('/clients/' + id).then((c) => {
      setF({ name: c.name, type: c.type, id_number: c.id_number ?? '', phone: c.phone ?? '', email: c.email ?? '', area: c.area ?? '',
        date_of_birth: c.date_of_birth ?? '', interest: c.interest ?? '', notes: c.notes ?? '' });
      setGroups(c.groups);
      setConsent(c.marketing_consent);
      setLoaded(true);
    }).catch((e) => { notice('Could not load', e.message); router.back(); });
  }, [id]);

  if (!loaded) return <Loading />;
  const set = (k: keyof typeof f) => (v: string) => setF({ ...f, [k]: v });

  const save = async () => {
    if (!f.name.trim()) { notice('Name needed'); return; }
    if (f.date_of_birth && !/^\d{4}-\d{2}-\d{2}$/.test(f.date_of_birth)) { notice('Birthday', 'Use the format YYYY-MM-DD, e.g. 1985-04-23'); return; }
    const body: Record<string, unknown> = { ...f, groups, marketing_consent: consent };
    for (const k of Object.keys(f)) if (body[k] === '') body[k] = null;
    body.name = f.name.trim(); body.type = f.type;
    setBusy(true);
    try {
      const out = await api<{ id: number }>(id ? '/clients/' + id : '/clients', { method: id ? 'PUT' : 'POST', body });
      if (id) router.back(); else router.replace(`/client/${out.id}`);
    } catch (e: any) {
      setBusy(false);
      notice('Not saved', e.message);
    }
  };

  return (
    <Screen>
      <Stack.Screen options={{ title: id ? 'Edit client' : 'Add client' }} />
      <Card style={{ gap: 12 }}>
        <Field label="Full name / registered name *" value={f.name} onChangeText={set('name')} autoCapitalize="words" />
        <View style={{ gap: 8 }}>
          <Label>Type</Label>
          <View style={{ flexDirection: 'row', gap: 8 }}>
            {[['individual', 'Individual'], ['company', 'Company'], ['trust', 'Trust']].map(([k, l]) => <Chip key={k} label={l} active={f.type === k} onPress={() => set('type')(k)} />)}
          </View>
        </View>
        <Field label="ID / registration number" value={f.id_number} onChangeText={set('id_number')} autoCapitalize="characters" />
        <Field label="Phone" value={f.phone} onChangeText={set('phone')} keyboardType="phone-pad" />
        <Field label="Email" value={f.email} onChangeText={set('email')} keyboardType="email-address" autoCapitalize="none" />
        <Field label="Area / suburb" value={f.area} onChangeText={set('area')} />
        <Field label="Birthday (YYYY-MM-DD)" value={f.date_of_birth} onChangeText={set('date_of_birth')} placeholder="For the automatic birthday message" />
      </Card>
      <Card style={{ gap: 10 }}>
        <H2>Groups</H2>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
          {Object.entries(CLIENT_GROUPS).map(([k, l]) => (
            <Chip key={k} label={l} active={groups.includes(k)} onPress={() => setGroups(groups.includes(k) ? groups.filter((g) => g !== k) : [...groups, k])} />
          ))}
        </View>
        <Field label="Looking for / interested in" value={f.interest} onChangeText={set('interest')} placeholder="e.g. 3-bed in Akasia under R1.5m" />
      </Card>
      <Card style={{ gap: 8 }}>
        <Pressable onPress={() => setConsent(!consent)} style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
          <Switch value={consent} onValueChange={setConsent} trackColor={{ true: colors.maroon, false: '#d6d1cc' }} thumbColor="#fff" />
          <Text style={{ flex: 1, fontSize: 14, color: colors.ink }}>Agreed to receive marketing (new listings, newsletters)</Text>
        </Pressable>
        <Muted>POPIA: only switch on if they said yes. Existing customers may get messages about similar services, always with an opt-out.</Muted>
      </Card>
      <Field label="Notes" value={f.notes} onChangeText={set('notes')} multiline />
      <Button title={id ? 'Save client' : 'Add client'} icon="checkmark" loading={busy} onPress={save} />
    </Screen>
  );
}
