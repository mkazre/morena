// One rental: pipeline stages (tap to move), landlord & tenant (call / WhatsApp), lease & fees, trust balances
// (admin / finance), documents, notes and activity. Money actions (rent, payouts, refunds) run on the web app.
import { Stack, useLocalSearchParams } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useState } from 'react';
import { Linking, Pressable, Text, View } from 'react-native';
import { Badge, Button, Card, ErrorBox, Field, H2, Icon, Loading, Muted, Row, Screen } from '../../components/ui';
import { api, openFile } from '../../lib/api';
import { confirm, notice } from '../../lib/dialog';
import { ago, date, rand, telUrl, waUrl } from '../../lib/format';
import { colors } from '../../lib/theme';
import { useApi } from '../../lib/useApi';
import { RENTAL_STATUS, type RentalRow } from '../rentals';

type Detail = RentalRow & {
  stage_id: number; mandate_type: string; started_on: string | null;
  detail: Record<string, any>;
  stages: { id: number; name: string; effect: string; reached_on: string | null }[];
  required_documents: { name: string; received: boolean; download_url: string | null }[];
  documents: { id: number; name: string; category: string | null; uploaded: string; download_url: string }[];
  activity: { id: number; type: string; body: string; by: string | null; at: string }[];
  letting_fee: number;
  trust: { landlord_balance: number; deposit_held: number; deposit_interest: number; arrears: number; payable_to_landlord: number; fees_due: { total: number } } | null;
};

export default function RentalScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { data: x, error, loading, refreshing, refresh, reload, setData } = useApi<Detail>('/rentals/' + id);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);

  if (loading) return <Loading />;
  if (error || !x) return <Screen><ErrorBox message={error ?? 'Rental not found'} onRetry={reload} /></Screen>;
  const d = x.detail;
  const cur = x.stages.findIndex((s) => s.id === x.stage_id);

  const move = async (s: Detail['stages'][number]) => {
    if (s.id === x.stage_id) return;
    const extra = s.effect === 'active' ? ' The lease becomes active and rent is invoiced monthly.' : s.effect === 'ended' ? ' This ends the rental.' : '';
    if (!(await confirm('Move rental?', `Move ${x.title} to “${s.name}” (today)?${extra}`, 'Move'))) return;
    setBusy(true);
    try { setData(await api<Detail>('/rentals/' + id + '/move', { method: 'POST', body: { rental_stage_id: s.id } })); Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {}); }
    catch (e: any) { notice('Not moved', e.message); }
    finally { setBusy(false); }
  };
  const post = async () => {
    if (!note.trim()) return;
    setBusy(true);
    try { setData(await api<Detail>('/rentals/' + id + '/notes', { method: 'POST', body: { body: note.trim() } })); setNote(''); }
    catch (e: any) { notice('Not added', e.message); }
    finally { setBusy(false); }
  };
  const open = async (url: string, name: string) => { try { await openFile(url, name); } catch (e: any) { notice('Could not open', e.message); } };
  const contacts = (name: string | null, phone: string | null, mail: string | null) => (phone || mail ? (
    <View style={{ flexDirection: 'row', gap: 16 }}>
      {mail ? <Pressable hitSlop={10} onPress={() => Linking.openURL('mailto:' + mail)} accessibilityLabel="Email"><Icon name="mail-outline" /></Pressable> : null}
      {phone ? <Pressable hitSlop={10} onPress={() => Linking.openURL(telUrl(phone))} accessibilityLabel="Call"><Icon name="call-outline" /></Pressable> : null}
      {phone ? <Pressable hitSlop={10} onPress={() => Linking.openURL(waUrl(phone, `Hi ${(name || '').split(' ')[0]}, about ${x.title}: `))} accessibilityLabel="WhatsApp"><Icon name="logo-whatsapp" color={colors.whatsapp} /></Pressable> : null}
    </View>
  ) : undefined);
  const [statusLabel, tone] = RENTAL_STATUS[x.status];

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ title: x.reference }} />
      <Card style={{ gap: 6 }}>
        <Text style={{ fontSize: 20, fontWeight: '700', color: colors.ink }}>{x.title}</Text>
        <Muted>{x.reference} · {x.mandate_type === 'managed' ? 'Full management' : 'Letting only'}{x.agent ? ' · ' + x.agent : ''}</Muted>
        <Text style={{ fontSize: 22, fontWeight: '800', color: colors.success }}>{d.monthly_rent ? rand(d.monthly_rent) + ' pm' : 'Rent not set'}</Text>
        <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }}>
          <Badge label={statusLabel} tone={tone} />
          {x.stage ? <Badge label={x.stage} /> : null}
          {d.lease_start ? <Badge label={date(d.lease_start) + ' – ' + (d.lease_end ? date(d.lease_end) : 'open')} /> : null}
        </View>
      </Card>

      <Card>
        <H2>Rentals pipeline</H2>
        <Muted>Tap a stage to move the rental there. Back-dating stages is done on the web app (Edit dates).</Muted>
        {x.stages.map((s, i) => (
          <Pressable key={s.id} disabled={busy} onPress={() => move(s)} style={{ flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 7 }}>
            <Icon name={i < cur ? 'checkmark-circle' : i === cur ? 'radio-button-on' : 'ellipse-outline'} color={i < cur ? colors.success : i === cur ? colors.maroon : '#c4bfba'} size={20} />
            <Text style={{ flex: 1, fontSize: 14, color: i === cur ? colors.ink : colors.ash, fontWeight: i === cur ? '700' : '500' }}>{i + 1}. {s.name}</Text>
            {s.reached_on ? <Text style={{ fontSize: 12, color: colors.ash }}>{date(s.reached_on)}</Text> : null}
          </Pressable>
        ))}
      </Card>

      <Card>
        <H2>Landlord & tenant</H2>
        <Row title="Landlord" subtitle={d.landlord_name || 'Not captured yet'} right={contacts(d.landlord_name, d.landlord_phone, d.landlord_email)} />
        <Row title="Tenant" subtitle={d.tenant_name || 'Not captured yet'} right={contacts(d.tenant_name, d.tenant_phone, d.tenant_email)} last />
      </Card>

      <Card>
        <H2>Lease & fees</H2>
        <Row title="Deposit" right={<Text style={{ fontWeight: '600' }}>{d.deposit ? rand(d.deposit) : '—'}</Text>} />
        <Row title="Management fee" right={<Text style={{ fontWeight: '600' }}>{d.management_fee_percent ? d.management_fee_percent + '% of rent' : '—'}</Text>} />
        <Row title="Letting fee" right={<Text style={{ fontWeight: '600' }}>{rand(x.letting_fee)}</Text>} last />
      </Card>

      {x.trust ? (
        <Card>
          <H2>Trust account</H2>
          <Row title="Held for landlord" subtitle={'Payable now ' + rand(x.trust.payable_to_landlord)} right={<Text style={{ fontWeight: '700' }}>{rand(x.trust.landlord_balance)}</Text>} />
          <Row title="Tenant owes" right={<Text style={{ fontWeight: '700', color: x.trust.arrears > 0 ? colors.danger : colors.ink }}>{rand(x.trust.arrears)}</Text>} />
          <Row title="Deposit held" subtitle={'Interest ' + rand(x.trust.deposit_interest)} right={<Text style={{ fontWeight: '700' }}>{rand(x.trust.deposit_held)}</Text>} />
          <Row title="Fees due to agency" right={<Text style={{ fontWeight: '700' }}>{rand(x.trust.fees_due.total)}</Text>} last />
        </Card>
      ) : null}

      <Card>
        <H2>Documents</H2>
        {x.required_documents.length === 0 ? <Muted>No documents required at this stage yet.</Muted> : x.required_documents.map((r, i) => (
          <Row key={r.name} title={r.name} last={i === x.required_documents.length - 1} subtitle={r.download_url ? 'Tap to open' : undefined}
            onPress={r.download_url ? () => open(r.download_url!, r.name) : undefined}
            right={<Badge label={r.received ? 'Received' : 'Outstanding'} tone={r.received ? 'success' : 'warning'} />} />
        ))}
        {x.documents.map((f, i, all) => (
          <Row key={f.id} last={i === all.length - 1} title={f.name} subtitle={[f.category, date(f.uploaded)].filter(Boolean).join(' · ')}
            left={<Icon name="document-text-outline" />} right={<Icon name="download-outline" size={20} />} onPress={() => open(f.download_url, f.name)} />
        ))}
      </Card>

      <Card style={{ gap: 10 }}>
        <H2>Notes & activity</H2>
        <Field label="Add a note" value={note} onChangeText={setNote} multiline placeholder="e.g. Tenant viewing Saturday 10:00" />
        <Button title="Add note" icon="send-outline" small onPress={post} loading={busy} disabled={!note.trim()} style={{ alignSelf: 'flex-end' }} />
        {x.activity.map((a) => (
          <View key={a.id} style={{ borderTopWidth: 1, borderTopColor: colors.lineSoft, paddingTop: 10 }}>
            <Text style={{ fontSize: 12, color: colors.ash }}><Text style={{ fontWeight: '700', color: colors.ink }}>{a.by || 'System'}</Text> · {ago(a.at)}</Text>
            <Text style={{ fontSize: 14, color: a.type === 'note' ? colors.ink : colors.ash, marginTop: 3, lineHeight: 20 }}>{a.body}</Text>
          </View>
        ))}
      </Card>
    </Screen>
  );
}
