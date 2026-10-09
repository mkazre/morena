// Book a viewing / valuation / meeting (optionally from a lead).
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { View } from 'react-native';
import { Button, Chip, Field, Label, Screen } from '../../components/ui';
import { WhenPicker } from '../../components/WhenPicker';
import { api } from '../../lib/api';
import { notice } from '../../lib/dialog';

const TYPES = [['viewing', 'Viewing'], ['valuation', 'Valuation'], ['meeting', 'Meeting'], ['signing', 'Signing'], ['inspection', 'Inspection'], ['other', 'Other']] as const;
const LENGTHS = [30, 60, 90, 120];

export default function NewAppointment() {
  const p = useLocalSearchParams<{ lead_id?: string; attendee_name?: string; attendee_phone?: string; type?: string }>();
  const [type, setType] = useState<string>(p.type ?? 'viewing');
  const [title, setTitle] = useState(p.attendee_name ? `${p.type === 'viewing' ? 'Viewing' : 'Meeting'} with ${p.attendee_name}` : '');
  const [when, setWhen] = useState<Date | null>(() => { const d = new Date(); d.setDate(d.getDate() + 1); d.setHours(10, 0, 0, 0); return d; });
  const [minutes, setMinutes] = useState(60);
  const [location, setLocation] = useState('');
  const [name, setName] = useState(p.attendee_name ?? '');
  const [phone, setPhone] = useState(p.attendee_phone ?? '');
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);

  const save = async () => {
    if (!title.trim() || !when) { notice('Add a title and pick a day and time'); return; }
    setBusy(true);
    try {
      await api('/appointments', { method: 'POST', body: {
        type, title: title.trim(), starts_at: when.toISOString(), ends_at: new Date(when.getTime() + minutes * 60000).toISOString(),
        location: location.trim() || null, attendee_name: name.trim() || null, attendee_phone: phone.trim() || null, notes: notes.trim() || null,
        lead_id: p.lead_id ? Number(p.lead_id) : undefined,
      } });
      router.back();
    } catch (e: any) {
      setBusy(false);
      notice('Not booked', e.message);
    }
  };

  return (
    <Screen>
      <View style={{ gap: 8 }}>
        <Label>Type</Label>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>{TYPES.map(([k, l]) => <Chip key={k} label={l} active={type === k} onPress={() => setType(k)} />)}</View>
      </View>
      <Field label="Title *" value={title} onChangeText={setTitle} placeholder="e.g. Viewing — 14 Rivonia Rd" />
      <WhenPicker value={when} onChange={setWhen} />
      <View style={{ gap: 8 }}>
        <Label>Length</Label>
        <View style={{ flexDirection: 'row', gap: 8 }}>{LENGTHS.map((m) => <Chip key={m} label={m < 60 ? m + ' min' : m / 60 + ' h'} active={minutes === m} onPress={() => setMinutes(m)} />)}</View>
      </View>
      <Field label="Location" value={location} onChangeText={setLocation} placeholder="Address or meeting point" />
      <Field label="Client name" value={name} onChangeText={setName} />
      <Field label="Client phone" value={phone} onChangeText={setPhone} keyboardType="phone-pad" />
      <Field label="Notes" value={notes} onChangeText={setNotes} multiline />
      <Button title="Book" icon="calendar" onPress={save} loading={busy} />
    </Screen>
  );
}
