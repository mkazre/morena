// One client: contact (call / WhatsApp / email), groups, marketing consent & opt-out, properties and messages sent.
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { Linking, Pressable, Text, View } from 'react-native';
import { Badge, Button, Card, ErrorBox, H2, Icon, Loading, Muted, Row, Screen } from '../../components/ui';
import { api } from '../../lib/api';
import { confirm, notice } from '../../lib/dialog';
import { ago, date, telUrl, waUrl } from '../../lib/format';
import { colors } from '../../lib/theme';
import { CLIENT_GROUPS, type Client } from '../../lib/types';
import { useApi } from '../../lib/useApi';

export type ClientDetail = Client & {
  notes: string | null; consent_recorded_at: string | null; consent_source: string | null; opt_out_reason: string | null;
  properties: { id: number; role: 'buyer' | 'seller'; property: string; deal_id: number | null; registered_on: string | null; stage: string | null }[];
  emails: { subject: string; status: string; at: string; by: string; body: string }[];
};

export default function ClientScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { data: c, setData, error, loading, refreshing, refresh, reload } = useApi<ClientDetail>('/clients/' + id);
  if (loading) return <Loading />;
  if (error || !c) return <Screen><ErrorBox message={error ?? 'Client not found'} onRetry={reload} /></Screen>;
  const first = c.name.split(' ')[0];

  const toggleActive = async () => {
    if (c.is_active && !(await confirm('Deactivate ' + c.name + '?', 'They stay on record but get no messages.', 'Deactivate', true))) return;
    try { setData(await api<ClientDetail>('/clients/' + c.id, { method: 'PUT', body: { is_active: !c.is_active } })); }
    catch (e: any) { notice('Not saved', e.message); }
  };
  const status = c.opted_out_at ? ['Opted out ' + date(c.opted_out_at) + (c.opt_out_reason ? ' — “' + c.opt_out_reason + '”' : ''), 'danger']
    : !c.is_active ? ['Inactive', 'neutral'] : c.can_market ? ['Can receive marketing' + (c.marketing_consent ? ' (consent)' : ' (existing customer)'), 'success'] : ['No marketing consent', 'warning'];

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ title: c.name, headerRight: () => (
        <Pressable onPress={() => router.push({ pathname: '/client/edit', params: { id: String(c.id) } })} hitSlop={10} accessibilityLabel="Edit client"><Icon name="create-outline" size={22} /></Pressable>
      ) }} />
      <Card style={{ gap: 6 }}>
        <Text style={{ fontSize: 19, fontWeight: '700', color: colors.ink }}>{c.name}</Text>
        <Muted>{[c.type === 'individual' ? 'Individual' : c.type === 'trust' ? 'Trust' : 'Company', c.id_number, c.source_label].filter(Boolean).join(' · ')}</Muted>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6 }}>
          {c.groups.map((g) => <Badge key={g} label={(CLIENT_GROUPS[g] ?? g).replace(/s$/, '')} tone="brand" />)}
        </View>
        <View style={{ marginTop: 4 }}><Badge label={status[0]} tone={status[1] as any} /></View>
        <View style={{ flexDirection: 'row', gap: 10, marginTop: 8 }}>
          {c.phone ? <Button small title="Call" icon="call-outline" variant="secondary" onPress={() => Linking.openURL(telUrl(c.phone))} style={{ flex: 1 }} /> : null}
          {c.phone ? <Button small title="WhatsApp" icon="logo-whatsapp" variant="whatsapp" onPress={() => Linking.openURL(waUrl(c.phone, `Hi ${first}, `))} style={{ flex: 1 }} /> : null}
          {c.email ? <Button small title="Email" icon="mail-outline" variant="secondary" style={{ flex: 1 }}
            onPress={() => router.push({ pathname: '/compose', params: { to: c.email!, name: c.name, related_type: 'client', related_id: String(c.id), context: 'this client' } })} /> : null}
        </View>
      </Card>

      <Card style={{ paddingVertical: 4 }}>
        <Row title="Phone" subtitle={c.phone || '—'} />
        <Row title="Email" subtitle={c.email || '—'} />
        <Row title="Area" subtitle={c.area || '—'} />
        <Row title="Birthday" subtitle={c.date_of_birth ? date(c.date_of_birth) : '—'} />
        <Row title="Looking for" subtitle={c.interest || '—'} />
        <Row title="Last contacted" subtitle={c.last_contacted_at ? ago(c.last_contacted_at) : '—'} last />
      </Card>

      <Card>
        <H2>Properties</H2>
        {c.properties.length === 0 ? <Muted>None yet. Deals add these automatically.</Muted> : c.properties.map((p, i) => (
          <Row key={p.id} last={i === c.properties.length - 1} title={p.property}
            subtitle={(p.role === 'buyer' ? 'Bought' : 'Sold') + (p.registered_on ? ' · registered ' + date(p.registered_on) : p.stage ? ' · ' + p.stage : '')}
            onPress={p.deal_id ? () => router.push(`/deal/${p.deal_id}`) : undefined} />
        ))}
      </Card>

      <Card>
        <H2>Messages sent</H2>
        {c.emails.length === 0 ? <Muted>No emails yet.</Muted> : c.emails.map((e, i) => (
          <Row key={i} last={i === c.emails.length - 1} title={e.subject} subtitle={e.by + ' · ' + ago(e.at)}
            right={<Badge label={e.status === 'sent' ? 'Sent' : 'Failed'} tone={e.status === 'sent' ? 'success' : 'danger'} />} />
        ))}
      </Card>

      {c.notes ? <Card><H2>Notes</H2><Text style={{ fontSize: 14, color: colors.ink, lineHeight: 20 }}>{c.notes}</Text></Card> : null}
      <Button title={c.is_active ? 'Deactivate client' : 'Reactivate client'} variant={c.is_active ? 'danger' : 'secondary'} small onPress={toggleActive} style={{ alignSelf: 'flex-start' }} />
    </Screen>
  );
}
