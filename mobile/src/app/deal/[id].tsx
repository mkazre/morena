// One deal: pipeline progress, parties, commission, documents, team notes (@mentions) and activity.
import { Stack, useLocalSearchParams } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useCallback, useState } from 'react';
import { Linking, Pressable, Text, View } from 'react-native';
import { Badge, Button, Card, Field, H2, Icon, Loading, Muted, Row, Screen, ErrorBox } from '../../components/ui';
import { api } from '../../lib/api';
import { confirm, notice } from '../../lib/dialog';
import { ago, date, rand, telUrl, waUrl } from '../../lib/format';
import { colors } from '../../lib/theme';
import { useApi } from '../../lib/useApi';

type Detail = {
  deal: { id: number; property: string; value: number; stage: string; status: string; expected_close_date: string | null; my_commission: number | null };
  listing: { suburb: string; beds: number; baths: number } | null;
  buyer_name: string | null; seller_name: string | null; buyer_phone: string | null; seller_phone: string | null;
  listing_agent: string | null; selling_agent: string | null; mandate_type: string; bond_required: boolean;
  stages: { name: string; done: boolean; active: boolean }[];
  activity: { text: string; at: string }[];
  required_documents: { name: string; received: boolean }[];
  commission: { commission_amount: number; vat_amount: number; agent_share: number; agency_share: number; rate_percent: number; tier: string | null } | null;
  is_final_stage: boolean;
};
type Comment = { id: number; body: string; by: string; at: string; mine: boolean };

export default function DealScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { data: x, error, loading, refreshing, refresh, reload } = useApi<Detail>('/deals/' + id);
  const comments = useApi<{ data: Comment[] }>('/deals/' + id + '/comments');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);

  const refreshAll = useCallback(() => { refresh(); comments.refresh(); }, [refresh, comments]);

  if (loading) return <Loading />;
  if (error || !x) return <Screen><ErrorBox message={error ?? 'Deal not found'} onRetry={reload} /></Screen>;
  const d = x.deal;
  const next = x.stages.find((s, i, all) => all[i - 1]?.active);

  const advance = async () => {
    if (!(await confirm('Advance stage?', `Move ${d.property} to “${next?.name ?? 'the next stage'}”?`, 'Advance'))) return;
    setBusy(true);
    try { await api('/deals/' + id + '/advance-stage', { method: 'POST' }); Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {}); refreshAll(); }
    catch (e: any) { notice('Not moved', e.message); }
    finally { setBusy(false); }
  };
  const post = async () => {
    const body = note.trim();
    if (!body) return;
    setBusy(true);
    try { await api('/deals/' + id + '/comments', { method: 'POST', body: { body } }); setNote(''); comments.refresh(); }
    catch (e: any) { notice('Not posted', e.message); }
    finally { setBusy(false); }
  };
  const party = (role: string, name: string | null, phone: string | null) => (
    <Row title={role} subtitle={name || '—'} right={phone ? (
      <View style={{ flexDirection: 'row', gap: 16 }}>
        <Pressable hitSlop={10} onPress={() => Linking.openURL(telUrl(phone))}><Icon name="call-outline" /></Pressable>
        <Pressable hitSlop={10} onPress={() => Linking.openURL(waUrl(phone, `Hi ${(name || '').split(' ')[0]}, an update on ${d.property}: `))}><Icon name="logo-whatsapp" color={colors.whatsapp} /></Pressable>
      </View>
    ) : undefined} />
  );

  return (
    <Screen refreshing={refreshing} onRefresh={refreshAll}>
      <Stack.Screen options={{ title: d.property }} />
      <Card style={{ gap: 6 }}>
        <Text style={{ fontSize: 20, fontWeight: '700', color: colors.ink }}>{d.property}</Text>
        <Muted>{x.listing ? `${x.listing.suburb} · ${x.listing.beds} bed · ${x.listing.baths} bath` : ''}</Muted>
        <Text style={{ fontSize: 24, fontWeight: '800', color: colors.maroon }}>{rand(d.value)}</Text>
        <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }}>
          <Badge label={d.status === 'open' ? d.stage : d.status === 'closed' ? 'Closed' : 'Lost'} tone={d.status === 'closed' ? 'success' : d.status === 'lost' ? 'neutral' : 'brand'} />
          {d.expected_close_date ? <Badge label={'Close ' + date(d.expected_close_date)} /> : null}
        </View>
        {d.status === 'open' && !x.is_final_stage ? <Button title={'Advance to ' + (next?.name ?? 'next stage')} icon="arrow-forward" onPress={advance} loading={busy} style={{ marginTop: 6 }} /> : null}
      </Card>

      <Card>
        <H2>Pipeline progress</H2>
        {x.stages.map((s, i) => (
          <View key={s.name} style={{ flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 6 }}>
            <Icon name={s.done ? 'checkmark-circle' : s.active ? 'radio-button-on' : 'ellipse-outline'} color={s.done ? colors.success : s.active ? colors.maroon : '#c4bfba'} size={20} />
            <Text style={{ fontSize: 14, color: s.active ? colors.ink : colors.ash, fontWeight: s.active ? '700' : '500' }}>{i + 1}. {s.name}</Text>
          </View>
        ))}
      </Card>

      <Card>
        <H2>People</H2>
        {party('Buyer', x.buyer_name, x.buyer_phone)}
        {party('Seller', x.seller_name, x.seller_phone)}
        <Row title="Listing agent" subtitle={x.listing_agent || '—'} />
        <Row title="Selling agent" subtitle={x.selling_agent || '—'} />
        <Row title="Mandate · bond" subtitle={(x.mandate_type === 'open' ? 'Open mandate' : 'Sole mandate') + ' · ' + (x.bond_required ? 'bond required' : 'cash')} last />
      </Card>

      {x.commission ? (
        <Card>
          <H2>Commission</H2>
          <Row title={`Commission (${x.commission.rate_percent}%)`} right={<Text style={{ fontWeight: '600' }}>{rand(x.commission.commission_amount)}</Text>} />
          <Row title="VAT" right={<Text style={{ fontWeight: '600' }}>{rand(x.commission.vat_amount)}</Text>} />
          <Row title={'Agent share' + (x.commission.tier ? ' · ' + x.commission.tier : '')} right={<Text style={{ fontWeight: '700', color: colors.maroon }}>{rand(x.commission.agent_share)}</Text>} />
          <Row title="Agency share" right={<Text style={{ fontWeight: '600' }}>{rand(x.commission.agency_share)}</Text>} last />
        </Card>
      ) : null}

      <Card>
        <H2>Required documents</H2>
        {x.required_documents.length === 0 ? <Muted>No documents required at this stage yet.</Muted> : x.required_documents.map((r, i) => (
          <Row key={r.name} title={r.name} last={i === x.required_documents.length - 1} right={<Badge label={r.received ? 'Received' : 'Pending'} tone={r.received ? 'success' : 'warning'} />} />
        ))}
      </Card>

      <Card style={{ gap: 10 }}>
        <H2>Team notes</H2>
        <Field label="Add a note — type @Name to notify a colleague" value={note} onChangeText={setNote} multiline placeholder="e.g. @Thandiwe bond approved, waiting on guarantees" />
        <Button title="Post note" icon="send-outline" small onPress={post} loading={busy} disabled={!note.trim()} style={{ alignSelf: 'flex-end' }} />
        {(comments.data?.data ?? []).map((c) => (
          <View key={c.id} style={{ borderTopWidth: 1, borderTopColor: colors.lineSoft, paddingTop: 10 }}>
            <Text style={{ fontSize: 12, color: colors.ash }}><Text style={{ fontWeight: '700', color: colors.ink }}>{c.by}</Text> · {ago(c.at)}</Text>
            <Text style={{ fontSize: 14, color: colors.ink, marginTop: 3, lineHeight: 20 }}>{c.body}</Text>
          </View>
        ))}
      </Card>

      <Card>
        <H2>Activity</H2>
        {x.activity.length === 0 ? <Muted>No activity yet.</Muted> : x.activity.map((a, i) => <Row key={i} title={a.text} subtitle={ago(a.at)} last={i === x.activity.length - 1} />)}
      </Card>
    </Screen>
  );
}
