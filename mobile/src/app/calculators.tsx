// Transfer duty (SARS table from the server) and bond repayment — quick answers for clients.
import { useState } from 'react';
import { Text, View } from 'react-native';
import { Card, Chip, Field, H2, Kpi, Loading, Muted, Screen } from '../components/ui';
import { rand } from '../lib/format';
import { colors } from '../lib/theme';
import { useApi } from '../lib/useApi';

type Rules = { transfer_duty: { note: string; brackets: { from: number; rate: number; base: number }[] }; prime_rate: number };
const num = (s: string) => Number(String(s).replace(/[^\d.]/g, '')) || 0;

export default function Calculators() {
  const { data: rules, loading } = useApi<Rules>('/tools/rules');
  const [tab, setTab] = useState<'duty' | 'bond'>('duty');
  const [price, setPrice] = useState('2000000');
  const [deposit, setDeposit] = useState('200000');
  const [rate, setRate] = useState('');
  const [years, setYears] = useState('20');

  if (loading || !rules) return <Loading />;
  const p = num(price);
  const b = rules.transfer_duty.brackets.filter((x) => p > x.from).pop();
  const duty = b ? b.base + ((p - b.from) * b.rate) / 100 : 0;
  const loan = Math.max(0, p - num(deposit));
  const r = (num(rate) || rules.prime_rate) / 1200;
  const n = num(years) * 12;
  const monthly = n ? (r ? (loan * r) / (1 - Math.pow(1 + r, -n)) : loan / n) : 0;

  return (
    <Screen>
      <View style={{ flexDirection: 'row', gap: 8 }}>
        <Chip label="Transfer duty" active={tab === 'duty'} onPress={() => setTab('duty')} />
        <Chip label="Bond repayment" active={tab === 'bond'} onPress={() => setTab('bond')} />
      </View>
      <Field label="Purchase price (R)" value={price} onChangeText={setPrice} keyboardType="numeric" />
      {tab === 'duty' ? (
        <>
          <View style={{ flexDirection: 'row', gap: 10 }}>
            <Kpi label="Transfer duty" value={rand(duty)} sub={p ? ((duty / p) * 100).toFixed(2) + '% of the price' : ''} />
          </View>
          <Card style={{ gap: 6 }}>
            <H2>How it’s worked out</H2>
            {rules.transfer_duty.brackets.map((x, i, all) => (
              <View key={i} style={{ flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 4 }}>
                <Text style={{ fontSize: 12.5, color: colors.ash, flex: 1 }}>{rand(x.from + (i ? 1 : 0))}{all[i + 1] ? ' – ' + rand(all[i + 1].from) : ' +'}</Text>
                <Text style={{ fontSize: 12.5, color: colors.ink, fontWeight: '600' }}>{x.rate ? (x.base ? rand(x.base) + ' + ' : '') + x.rate + '%' : 'Nil'}</Text>
              </View>
            ))}
            <Muted>{rules.transfer_duty.note} Attorney, bond registration and Deeds Office fees are extra.</Muted>
          </Card>
        </>
      ) : (
        <>
          <Field label="Deposit (R)" value={deposit} onChangeText={setDeposit} keyboardType="numeric" />
          <View style={{ flexDirection: 'row', gap: 10 }}>
            <View style={{ flex: 1 }}><Field label={`Rate % (prime ${rules.prime_rate})`} value={rate} onChangeText={setRate} keyboardType="decimal-pad" placeholder={String(rules.prime_rate)} /></View>
            <View style={{ flex: 1 }}><Field label="Years" value={years} onChangeText={setYears} keyboardType="numeric" /></View>
          </View>
          <View style={{ flexDirection: 'row', gap: 10, flexWrap: 'wrap' }}>
            <Kpi label="Monthly repayment" value={rand(monthly)} sub={'Loan ' + rand(loan)} />
            <Kpi label="Income needed" value={rand(monthly / 0.3)} sub="banks cap at ~30%" />
          </View>
          <Card><Muted>Total repaid {rand(monthly * n)} · interest {rand(monthly * n - loan)}. An estimate — the bank’s offer decides.</Muted></Card>
        </>
      )}
    </Screen>
  );
}
