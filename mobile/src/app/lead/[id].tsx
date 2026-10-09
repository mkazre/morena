// One lead: contact actions (call / WhatsApp / email), status, consent, follow-up task.
import { router, Stack, useLocalSearchParams } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useState } from 'react';
import { Linking, Text, View } from 'react-native';
import { Badge, Button, Card, Chip, ErrorBox, H2, Loading, Muted, Row, Screen } from '../../components/ui';
import { api } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { confirm, notice } from '../../lib/dialog';
import { ago, date, LEAD_STATUS, scoreTone, telUrl, waUrl } from '../../lib/format';
import { colors } from '../../lib/theme';
import { useApi } from '../../lib/useApi';
import type { Lead } from '../../lib/types';

const STATUSES = ['new', 'contacted', 'qualified', 'lost'] as const;

export default function LeadScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { session } = useAuth();
  const { data, setData, error, loading, refreshing, refresh, reload } = useApi<{ data: Lead }>('/leads/' + id);
  const [saving, setSaving] = useState(false);
  const lead = data?.data;
  const me = session?.user.name.split(' ')[0] ?? '';

  const update = async (body: Record<string, unknown>, message?: string) => {
    setSaving(true);
    try {
      const res = await api<{ data: Lead }>('/leads/' + id, { method: 'PUT', body });
      setData(res);
      Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
      if (message) notice(message);
    } catch (e: any) {
      notice('Not saved', e.message);
    } finally {
      setSaving(false);
    }
  };
  const open = (url: string) => {
    if (!url) return;
    update({ contacted: true });
    Linking.openURL(url);
  };

  if (loading) return <Loading />;
  if (error || !lead) return <Screen><ErrorBox message={error ?? 'Lead not found'} onRetry={reload} /></Screen>;
  const st = LEAD_STATUS[lead.status] ?? { label: lead.status, tone: 'neutral' as const };
  const wa = waUrl(lead.phone, `Hi ${lead.name.split(' ')[0]}, this is ${me} from Morena Properties. `);

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ title: lead.name }} />
      <Card style={{ gap: 10 }}>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
          <Badge label={'Score ' + (lead.score ?? 0)} tone={scoreTone(lead.score)} />
          <Badge label={st.label} tone={st.tone} />
          {lead.marketing_consent ? <Badge label="Marketing opt-in" tone="success" /> : null}
        </View>
        <Text style={{ fontSize: 21, fontWeight: '700', color: colors.ink }}>{lead.name}</Text>
        <Muted>{lead.interest || 'No brief yet'}</Muted>
        <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap', marginTop: 4 }}>
          {lead.phone ? <Button title="Call" icon="call-outline" small variant="secondary" onPress={() => open(telUrl(lead.phone))} style={{ flexGrow: 1 }} /> : null}
          {wa ? <Button title="WhatsApp" icon="logo-whatsapp" small variant="whatsapp" onPress={() => open(wa)} style={{ flexGrow: 1 }} /> : null}
          {lead.email ? <Button title="Email" icon="mail-outline" small variant="secondary" onPress={() => open(`mailto:${lead.email}?subject=${encodeURIComponent('Your property search with Morena Properties')}`)} style={{ flexGrow: 1 }} /> : null}
        </View>
      </Card>

      <Card>
        <H2>Details</H2>
        <Row title="Phone" subtitle={lead.phone || '—'} />
        <Row title="Email" subtitle={lead.email || '—'} />
        <Row title="Source" subtitle={lead.source_label} />
        <Row title="Agent" subtitle={lead.agent || 'Unassigned'} />
        <Row title="Added" subtitle={date(lead.created_at)} />
        <Row title="Last contact" subtitle={lead.last_contacted_at ? ago(lead.last_contacted_at) : 'Never'} last />
      </Card>

      {lead.status !== 'converted' ? (
        <Card style={{ gap: 10 }}>
          <H2>Status</H2>
          <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }}>
            {STATUSES.map((k) => <Chip key={k} label={LEAD_STATUS[k].label} active={lead.status === k} onPress={() => !saving && lead.status !== k && update({ status: k })} />)}
          </View>
          {!lead.marketing_consent ? (
            <Button title="Client agreed to marketing (POPIA)" icon="shield-checkmark-outline" small variant="secondary" loading={saving}
              onPress={async () => {
                if (await confirm('Record consent?', 'Only if the client said yes to receiving new listings and newsletters.', 'Yes, record it')) {
                  update({ marketing_consent: true, consent_source: 'Recorded in mobile app' }, 'Consent recorded');
                }
              }} />
          ) : <Muted>Marketing consent recorded.</Muted>}
        </Card>
      ) : null}

      <Button title="Add follow-up task" icon="add" variant="secondary"
        onPress={() => router.push({ pathname: '/task/new', params: { title: 'Follow up ' + lead.name, related_type: 'lead', related_id: String(lead.id), related_label: lead.name } })} />
      <Button title="Book a viewing" icon="calendar-outline" variant="secondary"
        onPress={() => router.push({ pathname: '/appointment/new', params: { lead_id: String(lead.id), attendee_name: lead.name, attendee_phone: lead.phone ?? '', type: 'viewing' } })} />
    </Screen>
  );
}
