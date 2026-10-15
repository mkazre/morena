// Top 3 selling and listing agents for a month, by gross commission on deals that reached the qualifying stage.
import { Stack } from 'expo-router';
import { useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { Card, Empty, ErrorBox, H2, Icon, Kpi, Loading, Muted, Row, Screen } from '../components/ui';
import { rand, randShort } from '../lib/format';
import { colors } from '../lib/theme';
import { useApi } from '../lib/useApi';

type Ranked = { rank: number; staff_id: number; name: string; branch: string | null; gross_commission: number; deals: number; volume: number;
  deal_list: { id: number; property: string; commission: number; stage: string }[] };
type Top = { month: string; month_label: string; stage: { name: string } | null; totals: { deals: number; gross_commission: number; volume: number };
  selling: Ranked[]; listing: Ranked[] };

const MEDAL = ['#b8860b', '#7d7a77', '#a0522d'];
const monthKey = (d: Date) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');

export default function TopAgents() {
  const [month, setMonth] = useState(monthKey(new Date()));
  const { data, error, loading, refreshing, refresh, reload } = useApi<Top>('/top-agents?month=' + month);
  const shift = (n: number) => { const [y, m] = month.split('-').map(Number); setMonth(monthKey(new Date(y, m - 1 + n, 1))); };

  const board = (title: string, hint: string, rows: Ranked[]) => (
    <Card>
      <H2>{title}</H2>
      <Muted style={{ marginBottom: 6 }}>{hint}</Muted>
      {rows.length === 0 ? <Empty icon="trophy-outline" title="No qualifying deals" /> : rows.map((r, i) => (
        <Row key={r.staff_id} last={i === rows.length - 1} title={r.name}
          subtitle={r.deals + ' deal' + (r.deals === 1 ? '' : 's') + ' · ' + randShort(r.volume) + ' volume' + (r.branch ? ' · ' + r.branch : '')}
          left={<View style={{ width: 30, height: 30, borderRadius: 15, alignItems: 'center', justifyContent: 'center', backgroundColor: i < 3 ? MEDAL[i] : colors.lineSoft }}>
            <Text style={{ color: i < 3 ? '#fff' : colors.ash, fontWeight: '800', fontSize: 13 }}>{r.rank}</Text></View>}
          right={<Text style={{ fontWeight: '800', color: colors.maroon }}>{rand(r.gross_commission)}</Text>} />
      ))}
    </Card>
  );

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ title: 'Top agents' }} />
      <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
        <Pressable onPress={() => shift(-1)} hitSlop={12} accessibilityLabel="Previous month"><Icon name="chevron-back" size={24} /></Pressable>
        <Text style={{ fontSize: 17, fontWeight: '800', color: colors.ink }}>{data?.month_label ?? month}</Text>
        <Pressable onPress={() => shift(1)} hitSlop={12} accessibilityLabel="Next month"><Icon name="chevron-forward" size={24} /></Pressable>
      </View>
      {loading ? <Loading /> : error || !data ? <ErrorBox message={error ?? 'Not available'} onRetry={reload} /> : (
        <>
          <Muted>Gross commission (excl. VAT) on deals that reached {data.stage?.name ?? 'the qualifying stage'} or later this month. Change the rule on the web (Top Agents → Counting rule).</Muted>
          <View style={{ flexDirection: 'row', gap: 10 }}>
            <Kpi label="Deals" value={String(data.totals.deals)} />
            <Kpi label="Gross commission" value={randShort(data.totals.gross_commission)} />
          </View>
          {board('Top selling agents', 'Credited to the selling agent', data.selling)}
          {board('Top listing agents', 'Credited to the agent who listed the property', data.listing)}
        </>
      )}
    </Screen>
  );
}
