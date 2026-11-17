// One deal: pipeline progress, parties (with ID / registration numbers), conveyancing attorneys, commission,
// client emails, documents, team notes (@mentions) and activity. Edit details from the header.
import { router, Stack, useLocalSearchParams } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useCallback, useState } from 'react';
import { Linking, Pressable, Text, View } from 'react-native';
import { Badge, Button, Card, Field, H2, Icon, Loading, Muted, Row, Screen, ErrorBox } from '../../components/ui';
import { api, openFile } from '../../lib/api';
import { confirm, notice } from '../../lib/dialog';
import { ago, date, rand, telUrl, waUrl } from '../../lib/format';
import { colors } from '../../lib/theme';
import { useApi } from '../../lib/useApi';

type Attorney = { firm: string | null; contact: string | null; phone: string | null; email: string | null };
export type DealDetail = {
  deal: { id: number; property: string; value: number; stage: string; status: string; expected_close_date: string | null; my_commission: number | null };
  listing: { suburb: string; beds: number; baths: number } | null;
  buyer_name: string | null; seller_name: string | null; buyer_phone: string | null; seller_phone: string | null;
  buyer_email: string | null; seller_email: string | null; buyer_type: string; seller_type: string; buyer_id_number: string | null; seller_id_number: string | null;
  attorneys: Record<'transfer' | 'bond', Attorney>; registration_date: string | null; commission_rate_percent: number;
  listing_agent: string | null; selling_agent: string | null; mandate_type: string; bond_required: boolean;
  stages: { name: string; done: boolean; active: boolean }[];
  activity: { text: string; at: string }[];
  required_documents: { name: string; received: boolean; download_url: string | null }[];
  documents: { id: number; name: string; category: string | null; type: string; version: number; uploaded_at: string; download_url: string }[];
  commission: { commission_amount: number | null; vat_amount: number | null; agent_share: number; agency_share: number | null; rate_percent: number; tier: string | null;
    mine_only?: boolean; my_share?: number; paid_total?: number; outstanding?: number; role?: string | null } | null;
  is_final_stage: boolean;
};
type Comment = { id: number; body: string; by: string; at: string; mine: boolean };
type Email = { subject: string; to: string; status: string; at: string; by: string | null; body: string };

const idLabel = (type: string, num: string | null) =>
  num ? (type === 'trust' ? 'Trust reg. ' : type === 'company' ? 'Company reg. ' : 'ID ') + num : type === 'trust' ? 'Trust' : type === 'company' ? 'Company' : '';

export default function DealScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { data: x, error, loading, refreshing, refresh, reload } = useApi<DealDetail>('/deals/' + id);
  const comments = useApi<{ data: Comment[] }>('/deals/' + id + '/comments');
  const emails = useApi<{ data: Email[] }>('/emails?related_type=deal&related_id=' + id);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);

  const refreshAll = useCallback(() => { refresh(); comments.refresh(); emails.refresh(); }, [refresh, comments, emails]);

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
  const email = (to: string, name: string | null) => router.push({ pathname: '/compose',
    params: { to, name: name ?? '', subject: d.property, related_type: 'deal', related_id: String(d.id), context: 'this deal' } });
  const edit = () => router.push(`/deal/edit/${d.id}`);
  const open = async (url: string, name: string) => { try { await openFile(url, name); } catch (e: any) { notice('Could not open', e.message); } };
  const contacts = (name: string | null, phone: string | null, mail: string | null) => (phone || mail ? (
    <View style={{ flexDirection: 'row', gap: 16 }}>
      {mail ? <Pressable hitSlop={10} onPress={() => email(mail, name)} accessibilityLabel="Email"><Icon name="mail-outline" /></Pressable> : null}
      {phone ? <Pressable hitSlop={10} onPress={() => Linking.openURL(telUrl(phone))} accessibilityLabel="Call"><Icon name="call-outline" /></Pressable> : null}
      {phone ? <Pressable hitSlop={10} onPress={() => Linking.openURL(waUrl(phone, `Hi ${(name || '').split(' ')[0]}, an update on ${d.property}: `))} accessibilityLabel="WhatsApp"><Icon name="logo-whatsapp" color={colors.whatsapp} /></Pressable> : null}
    </View>
  ) : undefined);
  const party = (role: string, name: string | null, phone: string | null, mail: string | null, idLine: string) => (
    <Row title={role} subtitle={(name || '—') + (idLine ? ' · ' + idLine : '')} right={contacts(name, phone, mail)} />
  );

  return (
    <Screen refreshing={refreshing} onRefresh={refreshAll}>
      <Stack.Screen options={{ title: d.property, headerRight: () => (
        <Pressable onPress={edit} hitSlop={10} accessibilityLabel="Edit deal details"><Icon name="create-outline" size={22} /></Pressable>
      ) }} />
      <Card style={{ gap: 6 }}>
        <Text style={{ fontSize: 20, fontWeight: '700', color: colors.ink }}>{d.property}</Text>
        <Muted>{x.listing ? `${x.listing.suburb} · ${x.listing.beds} bed · ${x.listing.baths} bath` : ''}</Muted>
        <Text style={{ fontSize: 24, fontWeight: '800', color: colors.maroon }}>{rand(d.value)}</Text>
        <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }}>
          <Badge label={d.status === 'open' ? d.stage : d.status === 'closed' ? 'Closed' : 'Lost'} tone={d.status === 'closed' ? 'success' : d.status === 'lost' ? 'neutral' : 'brand'} />
          <Badge label={x.commission_rate_percent + '% commission'} />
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
        <H2 right={<Pressable onPress={edit}><Text style={{ color: colors.maroon, fontWeight: '600' }}>Edit</Text></Pressable>}>People</H2>
        {party('Buyer', x.buyer_name, x.buyer_phone, x.buyer_email, idLabel(x.buyer_type, x.buyer_id_number))}
        {party('Seller', x.seller_name, x.seller_phone, x.seller_email, idLabel(x.seller_type, x.seller_id_number))}
        <Row title="Listing agent" subtitle={x.listing_agent || '—'} />
        <Row title="Selling agent" subtitle={x.selling_agent || '—'} />
        <Row title="Mandate · bond" subtitle={(x.mandate_type === 'open' ? 'Open mandate' : 'Sole mandate') + ' · ' + (x.bond_required ? 'bond required' : 'cash')} />
        <Row title="Registration date" subtitle={x.registration_date ? date(x.registration_date) : 'Not yet registered'} last />
      </Card>

      <Card>
        <H2 right={<Pressable onPress={edit}><Text style={{ color: colors.maroon, fontWeight: '600' }}>Edit</Text></Pressable>}>Conveyancing</H2>
        {(['transfer', 'bond'] as const).map((k, i) => {
          const a = x.attorneys?.[k] ?? { firm: null, contact: null, phone: null, email: null };
          return (
            <Row key={k} last={i === 1} title={(k === 'transfer' ? 'Transfer' : 'Bond') + ' attorneys'}
              subtitle={a.firm ? [a.firm, a.contact, a.phone].filter(Boolean).join(' · ') : 'Not captured yet — add once the deal is approved'}
              right={contacts(a.contact || a.firm, a.phone, a.email)} />
          );
        })}
      </Card>

      {x.commission?.mine_only ? (
        <Card>
          <H2>My commission</H2>
          <Row title={'Your share' + (x.commission.role ? ' · ' + x.commission.role : '')} right={<Text style={{ fontWeight: '700', color: colors.maroon }}>{rand(x.commission.my_share ?? 0)}</Text>} />
          <Row title="Paid to you so far" right={<Text style={{ fontWeight: '600', color: colors.success }}>{rand(x.commission.paid_total ?? 0)}</Text>} />
          <Row title="Still due to you" right={<Text style={{ fontWeight: '600' }}>{rand(x.commission.outstanding ?? 0)}</Text>} last />
        </Card>
      ) : x.commission ? (
        <Card>
          <H2>Commission</H2>
          <Row title={`Commission (${x.commission.rate_percent}%)`} right={<Text style={{ fontWeight: '600' }}>{rand(x.commission.commission_amount ?? 0)}</Text>} />
          <Row title="VAT" right={<Text style={{ fontWeight: '600' }}>{rand(x.commission.vat_amount ?? 0)}</Text>} />
          <Row title={'Agent share' + (x.commission.tier ? ' · ' + x.commission.tier : '')} right={<Text style={{ fontWeight: '700', color: colors.maroon }}>{rand(x.commission.agent_share)}</Text>} />
          <Row title="Agency share" right={<Text style={{ fontWeight: '600' }}>{rand(x.commission.agency_share ?? 0)}</Text>} last />
        </Card>
      ) : null}

      <Card>
        <H2>Client communication</H2>
        {(emails.data?.data ?? []).length === 0 ? <Muted>No emails yet. Emails sent from the app or web (tap the envelope next to a person) are kept here with the deal.</Muted>
          : (emails.data?.data ?? []).map((e, i, all) => (
            <Row key={i} last={i === all.length - 1} title={e.subject} subtitle={'To ' + e.to + ' · ' + (e.by || 'System') + ' · ' + ago(e.at)}
              right={<Badge label={e.status === 'failed' ? 'Failed' : 'Sent'} tone={e.status === 'failed' ? 'danger' : 'success'} />} />
          ))}
      </Card>

      <Card>
        <H2>Required documents</H2>
        {x.required_documents.length === 0 ? <Muted>No documents required at this stage yet.</Muted> : x.required_documents.map((r, i) => (
          <Row key={r.name} title={r.name} last={i === x.required_documents.length - 1} subtitle={r.download_url ? 'Tap to open' : undefined}
            onPress={r.download_url ? () => open(r.download_url!, r.name) : undefined}
            right={<Badge label={r.received ? 'Received' : 'Pending'} tone={r.received ? 'success' : 'warning'} />} />
        ))}
      </Card>

      <Card>
        <H2>All files on this deal</H2>
        {(x.documents ?? []).length === 0 ? <Muted>Nothing uploaded yet.</Muted> : (x.documents ?? []).map((f, i, all) => (
          <Row key={f.id} last={i === all.length - 1} title={f.name} subtitle={[f.category, f.type, date(f.uploaded_at)].filter(Boolean).join(' · ')}
            left={<Icon name="document-text-outline" />} right={<Icon name="download-outline" size={20} />} onPress={() => open(f.download_url, f.name + '.' + f.type.toLowerCase())} />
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
