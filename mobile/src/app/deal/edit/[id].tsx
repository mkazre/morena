// Edit a deal's details on the phone: commission %, buyer & seller (incl. ID / company or trust registration
// number), transfer and bond attorneys, expected close and registration date.
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { View } from 'react-native';
import { Button, Card, Chip, ErrorBox, Field, H2, Label, Loading, Muted, Screen } from '../../../components/ui';
import { api } from '../../../lib/api';
import { notice } from '../../../lib/dialog';
import { useApi } from '../../../lib/useApi';
import type { DealDetail } from '../[id]';

type Form = Record<string, string>;
const PARTY_TYPES = [['individual', 'Individual'], ['company', 'Company'], ['trust', 'Trust']] as const;
const isDate = (v: string) => v === '' || /^\d{4}-\d{2}-\d{2}$/.test(v);

export default function EditDeal() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { data: x, error, loading, reload } = useApi<DealDetail>('/deals/' + id);
  const [f, setF] = useState<Form | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!x || f) return;
    const a = x.attorneys ?? ({} as DealDetail['attorneys']);
    const v = (s: unknown) => (s === null || s === undefined ? '' : String(s));
    setF({
      commission_rate_percent: v(x.commission_rate_percent), expected_close_date: v(x.deal.expected_close_date), registration_date: v(x.registration_date),
      seller_name: v(x.seller_name), seller_type: x.seller_type || 'individual', seller_id_number: v(x.seller_id_number), seller_phone: v(x.seller_phone), seller_email: v(x.seller_email),
      buyer_name: v(x.buyer_name), buyer_type: x.buyer_type || 'individual', buyer_id_number: v(x.buyer_id_number), buyer_phone: v(x.buyer_phone), buyer_email: v(x.buyer_email),
      ...Object.fromEntries((['transfer', 'bond'] as const).flatMap((k) => (['firm', 'contact', 'phone', 'email'] as const).map((p) => [`${k}_attorney_${p}`, v(a[k]?.[p])]))),
    });
  }, [x, f]);

  if (loading || (!f && !error)) return <Loading />;
  if (error || !x || !f) return <Screen><ErrorBox message={error ?? 'Deal not found'} onRetry={reload} /></Screen>;
  const set = (k: string) => (val: string) => setF({ ...f, [k]: val });

  const save = async () => {
    const rate = Number(f.commission_rate_percent.replace(',', '.'));
    if (!f.commission_rate_percent || Number.isNaN(rate) || rate <= 0 || rate > 20) { notice('Commission %', 'Enter the commission agreed on this deal, e.g. 6 or 7.5'); return; }
    if (!isDate(f.expected_close_date) || !isDate(f.registration_date)) { notice('Dates', 'Use the format YYYY-MM-DD, e.g. 2026-11-30'); return; }
    const body: Record<string, unknown> = { ...f, commission_rate_percent: rate };
    for (const k of Object.keys(body)) if (body[k] === '') body[k] = null;
    body.seller_type = f.seller_type; body.buyer_type = f.buyer_type;
    setBusy(true);
    try {
      await api('/deals/' + id, { method: 'PUT', body });
      router.back();
    } catch (e: any) {
      setBusy(false);
      notice('Not saved', e.message);
    }
  };

  const party = (p: 'seller' | 'buyer', title: string) => (
    <Card style={{ gap: 12 }}>
      <H2>{title}</H2>
      <Field label="Full name / registered name" value={f[p + '_name']} onChangeText={set(p + '_name')} autoCapitalize="words" />
      <View style={{ gap: 8 }}>
        <Label>Type</Label>
        <View style={{ flexDirection: 'row', gap: 8 }}>
          {PARTY_TYPES.map(([k, l]) => <Chip key={k} label={l} active={f[p + '_type'] === k} onPress={() => set(p + '_type')(k)} />)}
        </View>
      </View>
      <Field label={f[p + '_type'] === 'individual' ? 'ID / passport number' : f[p + '_type'] === 'trust' ? 'Trust registration (IT) number' : 'Company registration (CIPC) number'}
        value={f[p + '_id_number']} onChangeText={set(p + '_id_number')} autoCapitalize="characters" />
      <Field label="Phone" value={f[p + '_phone']} onChangeText={set(p + '_phone')} keyboardType="phone-pad" />
      <Field label="Email" value={f[p + '_email']} onChangeText={set(p + '_email')} keyboardType="email-address" autoCapitalize="none" />
    </Card>
  );
  const attorney = (k: 'transfer' | 'bond', title: string) => (
    <Card style={{ gap: 12 }}>
      <H2>{title}</H2>
      <Field label="Firm" value={f[k + '_attorney_firm']} onChangeText={set(k + '_attorney_firm')} />
      <Field label="Contact person" value={f[k + '_attorney_contact']} onChangeText={set(k + '_attorney_contact')} autoCapitalize="words" />
      <Field label="Telephone" value={f[k + '_attorney_phone']} onChangeText={set(k + '_attorney_phone')} keyboardType="phone-pad" />
      <Field label="Email" value={f[k + '_attorney_email']} onChangeText={set(k + '_attorney_email')} keyboardType="email-address" autoCapitalize="none" />
    </Card>
  );

  return (
    <Screen>
      <Stack.Screen options={{ title: 'Edit ' + x.deal.property }} />
      <Card style={{ gap: 12 }}>
        <H2>Deal</H2>
        <Field label="Commission % of selling price" value={f.commission_rate_percent} onChangeText={set('commission_rate_percent')} keyboardType="decimal-pad" />
        <Muted>Agreed on this deal — usually 5 to 7.5%.</Muted>
        <Field label="Expected close (YYYY-MM-DD)" value={f.expected_close_date} onChangeText={set('expected_close_date')} placeholder="2026-11-30" />
        <Field label="Registration date (YYYY-MM-DD)" value={f.registration_date} onChangeText={set('registration_date')} placeholder="Filled in when the deal closes" />
      </Card>
      {party('seller', 'Seller')}
      {party('buyer', 'Buyer')}
      {attorney('transfer', 'Transfer attorneys')}
      {attorney('bond', 'Bond attorneys')}
      <Button title="Save deal" icon="checkmark" loading={busy} onPress={save} />
    </Screen>
  );
}
