// Send an email from the system (branded, and kept on the deal / client record it relates to).
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { Button, Field, Muted, Screen } from '../components/ui';
import { api } from '../lib/api';
import { useAuth } from '../lib/auth';
import { notice } from '../lib/dialog';

export default function Compose() {
  const p = useLocalSearchParams<{ to?: string; name?: string; subject?: string; related_type?: string; related_id?: string; context?: string }>();
  const { session } = useAuth();
  const first = (p.name || '').split(' ')[0] || 'there';
  const [to, setTo] = useState(p.to ?? '');
  const [subject, setSubject] = useState(p.subject ?? '');
  const [body, setBody] = useState(`Dear ${first}\n\n\n\nKind regards\n${session?.user.name ?? ''}\n${session?.settings.company_name ?? 'Morena Properties'}`);
  const [busy, setBusy] = useState(false);

  const send = async () => {
    if (!to.trim() || !subject.trim() || !body.trim()) { notice('Fill in the email address, subject and message'); return; }
    setBusy(true);
    try {
      await api('/emails', { method: 'POST', body: { to: to.trim(), subject: subject.trim(), body, related_type: p.related_type || undefined, related_id: p.related_id ? Number(p.related_id) : undefined } });
      notice('Email sent', 'A copy is kept' + (p.context ? ' on ' + p.context : '') + '.');
      router.back();
    } catch (e: any) {
      setBusy(false);
      notice('Not sent', e.message);
    }
  };

  return (
    <Screen>
      <Stack.Screen options={{ title: 'Email ' + (p.name || '') }} />
      {p.context ? <Muted>Saved under {p.context} so the record stays with it.</Muted> : null}
      <Field label="To" value={to} onChangeText={setTo} keyboardType="email-address" autoCapitalize="none" />
      <Field label="Subject" value={subject} onChangeText={setSubject} />
      <Field label="Message" value={body} onChangeText={setBody} multiline style={{ minHeight: 200 }} />
      <Button title="Send email" icon="send-outline" loading={busy} onPress={send} />
    </Screen>
  );
}
