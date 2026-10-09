// New task (optionally linked to a lead or deal via route params).
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { View } from 'react-native';
import { Button, Chip, Field, Label, Muted, Screen } from '../../components/ui';
import { WhenPicker } from '../../components/WhenPicker';
import { api } from '../../lib/api';
import { notice } from '../../lib/dialog';

export default function NewTask() {
  const p = useLocalSearchParams<{ title?: string; related_type?: string; related_id?: string; related_label?: string }>();
  const tomorrow9 = (() => { const d = new Date(); d.setDate(d.getDate() + 1); d.setHours(9, 0, 0, 0); return d; })();
  const [title, setTitle] = useState(p.title ?? '');
  const [notes, setNotes] = useState('');
  const [when, setWhen] = useState<Date | null>(tomorrow9);
  const [priority, setPriority] = useState<'low' | 'normal' | 'high'>('normal');
  const [busy, setBusy] = useState(false);

  const save = async () => {
    if (!title.trim()) { notice('Give the task a title'); return; }
    setBusy(true);
    try {
      await api('/tasks', { method: 'POST', body: { title: title.trim(), notes: notes.trim() || null, due_at: when ? when.toISOString() : null, priority,
        related_type: p.related_type || undefined, related_id: p.related_id ? Number(p.related_id) : undefined } });
      router.back();
    } catch (e: any) {
      setBusy(false);
      notice('Not saved', e.message);
    }
  };

  return (
    <Screen>
      {p.related_label ? <Muted>Linked to {p.related_label}</Muted> : null}
      <Field label="Task *" value={title} onChangeText={setTitle} placeholder="e.g. Call back about the offer" autoFocus={!p.title} />
      <WhenPicker label="Due" value={when} onChange={setWhen} />
      <Button title="No due date" small variant="secondary" onPress={() => setWhen(null)} style={{ alignSelf: 'flex-start' }} />
      <View style={{ gap: 8 }}>
        <Label>Priority</Label>
        <View style={{ flexDirection: 'row', gap: 8 }}>
          {(['low', 'normal', 'high'] as const).map((k) => <Chip key={k} label={k[0].toUpperCase() + k.slice(1)} active={priority === k} onPress={() => setPriority(k)} />)}
        </View>
      </View>
      <Field label="Notes" value={notes} onChangeText={setNotes} multiline />
      <Button title="Add task" icon="checkmark" onPress={save} loading={busy} />
    </Screen>
  );
}
