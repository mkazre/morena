// Leads list: search, hottest-first, open-only filter; tap for the lead, swipe-free quick actions.
import { router } from 'expo-router';
import { useEffect, useState } from 'react';
import { FlatList, Linking, Pressable, RefreshControl, Text, TextInput, View } from 'react-native';
import { Badge, Button, Chip, Empty, ErrorBox, Icon, Loading } from '../../components/ui';
import { api } from '../../lib/api';
import { ago, LEAD_STATUS, scoreTone, telUrl, waUrl } from '../../lib/format';
import { colors } from '../../lib/theme';
import type { Lead } from '../../lib/types';
import { useApi } from '../../lib/useApi';


const FILTERS = [['open', 'Open'], ['new', 'New'], ['hot', 'Hot (70+)'], ['all', 'All']] as const;

export default function Leads() {
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [filter, setFilter] = useState<(typeof FILTERS)[number][0]>('open');
  useEffect(() => { const t = setTimeout(() => setQ(search.trim()), 300); return () => clearTimeout(t); }, [search]);
  const { data, error, loading, refreshing, refresh, reload } = useApi<{ data: Lead[] }>('/leads?per_page=200&sort=score' + (q ? '&search=' + encodeURIComponent(q) : ''));

  const leads = (data?.data ?? []).filter((l) =>
    filter === 'all' ? true : filter === 'open' ? !['converted', 'lost'].includes(l.status) : filter === 'new' ? l.status === 'new' : l.score >= 70 && !['converted', 'lost'].includes(l.status));

  const contact = (l: Lead, url: string) => {
    api('/leads/' + l.id, { method: 'PUT', body: { contacted: true } }).catch(() => {});
    Linking.openURL(url);
  };

  return (
    <View style={{ flex: 1, backgroundColor: colors.cream }}>
      <View style={{ padding: 16, paddingBottom: 8, gap: 10 }}>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#fff', borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12 }}>
          <Icon name="search" size={18} color={colors.ash} />
          <TextInput value={search} onChangeText={setSearch} placeholder="Search name, phone or email" placeholderTextColor="#9a948e" style={{ flex: 1, paddingVertical: 11, fontSize: 15, color: colors.ink }} autoCorrect={false} />
        </View>
        <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }}>
          {FILTERS.map(([k, label]) => <Chip key={k} label={label} active={filter === k} onPress={() => setFilter(k)} />)}
        </View>
      </View>
      {loading ? <Loading /> : error ? <View style={{ padding: 16 }}><ErrorBox message={error} onRetry={reload} /></View> : (
        <FlatList
          data={leads}
          keyExtractor={(l) => String(l.id)}
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 96, gap: 8 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
          ListEmptyComponent={<Empty icon="people-outline" title={q ? 'No leads match “' + q + '”' : 'No leads here'} text="Add a lead with the button below." />}
          renderItem={({ item: l }) => {
            const st = LEAD_STATUS[l.status] ?? { label: l.status, tone: 'neutral' as const };
            const wa = waUrl(l.phone, `Hi ${l.name.split(' ')[0]}, `);
            return (
              <Pressable onPress={() => router.push(`/lead/${l.id}`)} style={({ pressed }) => ({ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: colors.line, padding: 14, opacity: pressed ? 0.85 : 1 })}>
                <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10 }}>
                  <Badge label={String(l.score ?? 0)} tone={scoreTone(l.score)} />
                  <Text style={{ flex: 1, fontSize: 15, fontWeight: '700', color: colors.ink }} numberOfLines={1}>{l.name}</Text>
                  <Badge label={st.label} tone={st.tone} />
                </View>
                <Text style={{ fontSize: 13, color: colors.ash, marginTop: 6 }} numberOfLines={1}>{[l.interest, l.source_label].filter(Boolean).join(' · ')}</Text>
                <View style={{ flexDirection: 'row', alignItems: 'center', marginTop: 10, gap: 14 }}>
                  <Text style={{ flex: 1, fontSize: 12, color: colors.ash }}>Added {ago(l.created_at).toLowerCase()}{l.agent ? ' · ' + l.agent : ''}</Text>
                  {l.phone ? <Pressable hitSlop={10} onPress={() => contact(l, telUrl(l.phone))} accessibilityLabel={'Call ' + l.name}><Icon name="call-outline" /></Pressable> : null}
                  {wa ? <Pressable hitSlop={10} onPress={() => contact(l, wa)} accessibilityLabel={'WhatsApp ' + l.name}><Icon name="logo-whatsapp" color={colors.whatsapp} /></Pressable> : null}
                </View>
              </Pressable>
            );
          }}
        />
      )}
      <View style={{ position: 'absolute', right: 16, bottom: 16 }}>
        <Button title="New lead" icon="add" onPress={() => router.push('/lead/new')} style={{ borderRadius: 26, paddingHorizontal: 20, elevation: 3, shadowColor: '#000', shadowOpacity: 0.15, shadowRadius: 8, shadowOffset: { width: 0, height: 3 } }} />
      </View>
    </View>
  );
}
