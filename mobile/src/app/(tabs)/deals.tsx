// Open deals by stage, with pipeline value and the agent's own commission.
import { router } from 'expo-router';
import { useEffect, useState } from 'react';
import { FlatList, Pressable, RefreshControl, ScrollView, Text, TextInput, View } from 'react-native';
import { Badge, Chip, Empty, ErrorBox, Icon, Kpi, Loading } from '../../components/ui';
import { date, rand, randShort } from '../../lib/format';
import { colors } from '../../lib/theme';
import type { Deal } from '../../lib/types';
import { useApi } from '../../lib/useApi';

export default function Deals() {
  const [stage, setStage] = useState<string>('all');
  const [q, setQ] = useState('');
  const [term, setTerm] = useState('');
  useEffect(() => { const t = setTimeout(() => setTerm(q.trim()), 350); return () => clearTimeout(t); }, [q]);
  // Search covers every deal (open, closed, lost) by property, buyer / seller name, ID or registration number, or agent.
  const { data, error, loading, refreshing, refresh, reload } = useApi<{ data: Deal[] }>(term ? '/deals?per_page=100&search=' + encodeURIComponent(term) : '/deals?status=open&per_page=200');
  const deals = data?.data ?? [];
  const stages = [...new Set(deals.map((d) => d.stage).filter(Boolean))] as string[];
  const shown = stage === 'all' ? deals : deals.filter((d) => d.stage === stage);
  const total = shown.reduce((n, d) => n + d.value, 0);
  const mine = shown.reduce((n, d) => n + (d.my_commission ?? 0), 0);

  const search = (
    <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#fff', borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12 }}>
      <Icon name="search" size={18} color={colors.ash} />
      <TextInput value={q} onChangeText={setQ} placeholder="Property, buyer, seller, ID / reg. no." placeholderTextColor="#9a948e" style={{ flex: 1, paddingVertical: 10, fontSize: 15, color: colors.ink }} />
    </View>
  );
  if (loading && !data) return <Loading />;
  if (error) return <View style={{ padding: 16 }}><ErrorBox message={error} onRetry={reload} /></View>;

  return (
    <FlatList
      style={{ backgroundColor: colors.cream }}
      data={shown}
      keyExtractor={(d) => String(d.id)}
      contentContainerStyle={{ padding: 16, gap: 8, paddingBottom: 32 }}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
      ListHeaderComponent={
        <View style={{ gap: 12, marginBottom: 4 }}>
          {search}
          <View style={{ flexDirection: 'row', gap: 10 }}>
            <Kpi label={term ? 'Found' : 'Pipeline'} value={randShort(total)} sub={shown.length + (term ? ' deal' : ' open deal') + (shown.length === 1 ? '' : 's')} />
            <Kpi label="My commission" value={randShort(mine)} sub="when these close" />
          </View>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
            <Chip label="All stages" active={stage === 'all'} onPress={() => setStage('all')} />
            {stages.map((s) => <Chip key={s} label={s} active={stage === s} onPress={() => setStage(s)} />)}
          </ScrollView>
        </View>
      }
      ListEmptyComponent={<Empty icon="briefcase-outline" title={term ? 'No deals match' : 'No open deals'} text={term ? 'Try a surname, ID number or company / trust registration number.' : 'Convert a lead into a deal from the web app.'} />}
      renderItem={({ item: d }) => (
        <Pressable onPress={() => router.push(`/deal/${d.id}`)} style={({ pressed }) => ({ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: colors.line, padding: 14, opacity: pressed ? 0.85 : 1, gap: 6 })}>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
            <Text style={{ flex: 1, fontSize: 15, fontWeight: '700', color: colors.ink }} numberOfLines={1}>{d.property}</Text>
            <Text style={{ fontSize: 15, fontWeight: '700', color: colors.maroon }}>{rand(d.value)}</Text>
          </View>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
            <Badge label={d.status === 'closed' ? 'Closed' : d.status === 'lost' ? 'Lost' : d.stage ?? '—'} tone={d.status === 'closed' ? 'success' : d.status === 'lost' ? 'neutral' : 'brand'} />
            <Text style={{ flex: 1, fontSize: 12, color: colors.ash }} numberOfLines={1}>
              {[d.agent, d.expected_close_date ? 'close ' + date(d.expected_close_date) : null].filter(Boolean).join(' · ')}
            </Text>
          </View>
        </Pressable>
      )}
    />
  );
}
