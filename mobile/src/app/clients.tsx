// Company client database (office): search by name / ID / phone, filter by group, and the birthdays &
// property anniversaries coming up — with one-tap WhatsApp or call. Mailings and templates are on the web.
import { router, Stack } from 'expo-router';
import { useEffect, useState } from 'react';
import { FlatList, Linking, Pressable, RefreshControl, ScrollView, Text, TextInput, View } from 'react-native';
import { Badge, Button, Chip, Empty, ErrorBox, Icon, Loading, Muted } from '../components/ui';
import { BASE_URL } from '../lib/api';
import { date, telUrl, waUrl } from '../lib/format';
import { colors } from '../lib/theme';
import { CLIENT_GROUPS, type Client } from '../lib/types';
import { useApi } from '../lib/useApi';

type Celebration = { type: 'birthday' | 'anniversary'; date: string; days: number; client: Client; label: string; greeted: boolean; whatsapp_text: string };

export default function Clients() {
  const [tab, setTab] = useState<'clients' | 'celebrations'>('clients');
  const [group, setGroup] = useState('');
  const [q, setQ] = useState('');
  const [term, setTerm] = useState('');
  useEffect(() => { const t = setTimeout(() => setTerm(q.trim()), 350); return () => clearTimeout(t); }, [q]);
  const params = new URLSearchParams({ per_page: '200', status: 'active' });
  if (term) params.set('search', term);
  if (group) params.set('group', group);
  const list = useApi<{ data: Client[]; meta: { total: number }; marketable: number }>('/clients?' + params.toString());
  const celeb = useApi<{ data: Celebration[] }>('/clients/celebrations?days=30');
  const today = (celeb.data?.data ?? []).filter((c) => c.days === 0).length;

  const header = (
    <View style={{ gap: 10, marginBottom: 8 }}>
      <View style={{ flexDirection: 'row', gap: 8 }}>
        <Chip label="Clients" active={tab === 'clients'} onPress={() => setTab('clients')} />
        <Chip label={'Birthdays & anniversaries' + (today ? ` (${today} today)` : '')} active={tab === 'celebrations'} onPress={() => setTab('celebrations')} />
      </View>
      {tab === 'clients' ? (
        <>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#fff', borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12 }}>
            <Icon name="search" size={18} color={colors.ash} />
            <TextInput value={q} onChangeText={setQ} placeholder="Name, ID / reg. no., phone, email, area" placeholderTextColor="#9a948e" style={{ flex: 1, paddingVertical: 10, fontSize: 15, color: colors.ink }} />
          </View>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
            <Chip label="All" active={group === ''} onPress={() => setGroup('')} />
            {Object.entries(CLIENT_GROUPS).map(([k, l]) => <Chip key={k} label={l} active={group === k} onPress={() => setGroup(k)} />)}
          </ScrollView>
          <Muted>{(list.data?.meta.total ?? 0) + ' clients · ' + (list.data?.marketable ?? 0) + ' can receive marketing'}</Muted>
        </>
      ) : <Muted>Birthday and anniversary emails go out automatically at 06:00 to clients who may receive marketing. Add a personal WhatsApp or call.</Muted>}
    </View>
  );

  const clientRow = ({ item: c }: { item: Client }) => (
    <Pressable onPress={() => router.push(`/client/${c.id}`)} style={({ pressed }) => ({ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: colors.line, padding: 14, gap: 6, opacity: pressed ? 0.85 : 1 })}>
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
        <Text style={{ flex: 1, fontSize: 15, fontWeight: '700', color: colors.ink }} numberOfLines={1}>{c.name}</Text>
        {c.opted_out_at ? <Badge label="Opted out" tone="danger" /> : c.can_market ? <Badge label="Marketing OK" tone="success" /> : null}
      </View>
      <Text style={{ fontSize: 12.5, color: colors.ash }} numberOfLines={1}>{[c.phone, c.email, c.area].filter(Boolean).join(' · ') || c.source_label}</Text>
      {c.groups.length ? <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6 }}>{c.groups.map((g) => <Badge key={g} label={(CLIENT_GROUPS[g] ?? g).replace(/s$/, '')} />)}</View> : null}
    </Pressable>
  );

  const celebRow = ({ item: e }: { item: Celebration }) => (
    <View style={{ backgroundColor: e.days === 0 ? '#fbf6f7' : '#fff', borderRadius: 14, borderWidth: 1, borderColor: colors.line, padding: 14, flexDirection: 'row', alignItems: 'center', gap: 12 }}>
      <Icon name={e.type === 'birthday' ? 'gift-outline' : 'home-outline'} />
      <Pressable style={{ flex: 1, gap: 3 }} onPress={() => router.push(`/client/${e.client.id}`)}>
        <Text style={{ fontSize: 14.5, fontWeight: '700', color: colors.ink }}>{e.client.name}</Text>
        <Text style={{ fontSize: 12.5, color: colors.ash }}>{(e.days === 0 ? 'Today' : e.days === 1 ? 'Tomorrow' : date(e.date)) + ' · ' + e.label}</Text>
        <Text style={{ fontSize: 12, color: e.greeted ? colors.success : colors.ash }}>{e.greeted ? 'Emailed' : e.client.can_market ? 'Will be emailed on the day' : 'No email consent — WhatsApp or call'}</Text>
      </Pressable>
      {e.client.phone ? (
        <View style={{ flexDirection: 'row', gap: 16 }}>
          <Pressable hitSlop={10} onPress={() => Linking.openURL(telUrl(e.client.phone))} accessibilityLabel="Call"><Icon name="call-outline" /></Pressable>
          <Pressable hitSlop={10} onPress={() => Linking.openURL(waUrl(e.client.phone, e.whatsapp_text))} accessibilityLabel="WhatsApp"><Icon name="logo-whatsapp" color={colors.whatsapp} size={22} /></Pressable>
        </View>
      ) : null}
    </View>
  );

  const src = tab === 'clients' ? list : celeb;
  return (
    <View style={{ flex: 1, backgroundColor: colors.cream }}>
      <Stack.Screen options={{ title: 'Client database', headerRight: () => (
        <Pressable onPress={() => router.push('/client/edit')} hitSlop={10} accessibilityLabel="Add client"><Icon name="person-add-outline" size={22} /></Pressable>
      ) }} />
      {src.error ? <View style={{ padding: 16 }}>{header}<ErrorBox message={src.error} onRetry={src.reload} /></View> : (
        <FlatList<any>
          data={tab === 'clients' ? list.data?.data ?? [] : celeb.data?.data ?? []}
          keyExtractor={(r: any, i) => (tab === 'clients' ? 'c' + r.id : 'e' + i)}
          renderItem={tab === 'clients' ? clientRow : celebRow}
          ListHeaderComponent={header}
          contentContainerStyle={{ padding: 16, gap: 8, paddingBottom: 40 }}
          refreshControl={<RefreshControl refreshing={src.refreshing} onRefresh={src.refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
          ListEmptyComponent={src.loading ? <Loading /> : tab === 'clients'
            ? <Empty icon="people-outline" title="No clients match" text="Fill the database from deals and Property24 leads on the web (Client Database → Pull from deals & leads)." />
            : <Empty icon="gift-outline" title="Nothing in the next 30 days" text="Add birthdays to clients; registration dates come from deals." />}
          ListFooterComponent={<Button title="Mailings & message templates (web)" variant="secondary" icon="open-outline" small style={{ marginTop: 12, alignSelf: 'center' }}
            onPress={() => Linking.openURL(BASE_URL + '/sales/Clients.html?tab=mailings')} />}
        />
      )}
    </View>
  );
}
