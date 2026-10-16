// Rentals pipeline (separate from sales deals): search, filter by status, open a rental.
import { router, Stack } from 'expo-router';
import { useEffect, useState } from 'react';
import { FlatList, Pressable, RefreshControl, ScrollView, Text, TextInput, View } from 'react-native';
import { Badge, Chip, Empty, ErrorBox, Icon, Loading } from '../components/ui';
import { rand } from '../lib/format';
import { colors } from '../lib/theme';
import { useApi } from '../lib/useApi';

export type RentalRow = { id: number; reference: string; title: string; status: 'open' | 'active' | 'ended' | 'lost'; stage: string | null;
  landlord: string | null; tenant: string | null; monthly_rent: number; agent: string | null; days_in_stage: number };

export const RENTAL_STATUS: Record<RentalRow['status'], [string, 'brand' | 'success' | 'neutral' | 'danger']> = {
  open: ['In pipeline', 'brand'], active: ['Lease active', 'success'], ended: ['Ended', 'neutral'], lost: ['Lost', 'danger'] };

export default function Rentals() {
  const [status, setStatus] = useState('open,active');
  const [q, setQ] = useState('');
  const [term, setTerm] = useState('');
  useEffect(() => { const t = setTimeout(() => setTerm(q.trim()), 350); return () => clearTimeout(t); }, [q]);
  const { data, error, loading, refreshing, refresh, reload } = useApi<{ data: RentalRow[] }>('/rentals?status=' + status + (term ? '&search=' + encodeURIComponent(term) : ''));
  const rows = data?.data ?? [];

  if (loading && !data) return <Loading />;
  if (error) return <View style={{ padding: 16 }}><ErrorBox message={error} onRetry={reload} /></View>;

  return (
    <View style={{ flex: 1, backgroundColor: colors.cream }}>
      <Stack.Screen options={{ title: 'Rentals' }} />
      <FlatList
        data={rows}
        keyExtractor={(r) => String(r.id)}
        contentContainerStyle={{ padding: 16, gap: 8, paddingBottom: 32 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
        ListHeaderComponent={
          <View style={{ gap: 12, marginBottom: 4 }}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#fff', borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12 }}>
              <Icon name="search" size={18} color={colors.ash} />
              <TextInput value={q} onChangeText={setQ} placeholder="Address, tenant, landlord, phone" placeholderTextColor="#9a948e" style={{ flex: 1, paddingVertical: 10, fontSize: 15, color: colors.ink }} />
            </View>
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
              {[['open,active', 'Open & active'], ['open', 'In pipeline'], ['active', 'Active leases'], ['ended', 'Ended'], ['lost', 'Lost']].map(([k, label]) => (
                <Chip key={k} label={label} active={status === k} onPress={() => setStatus(k)} />
              ))}
            </ScrollView>
          </View>
        }
        ListEmptyComponent={<Empty icon="key-outline" title={term ? 'No rentals match' : 'No rentals here'} text="Add rentals and import past ones from the web app (Rentals → All Rentals & Leases)." />}
        renderItem={({ item: r }) => (
          <Pressable onPress={() => router.push(`/rental/${r.id}`)} style={({ pressed }) => ({ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: colors.line, padding: 14, opacity: pressed ? 0.85 : 1, gap: 6 })}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
              <Text style={{ flex: 1, fontSize: 15, fontWeight: '700', color: colors.ink }} numberOfLines={1}>{r.title}</Text>
              <Text style={{ fontSize: 15, fontWeight: '700', color: colors.success }}>{r.monthly_rent ? rand(r.monthly_rent) : ''}</Text>
            </View>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
              <Badge label={r.status === 'open' || r.status === 'active' ? r.stage ?? '—' : RENTAL_STATUS[r.status][0]} tone={RENTAL_STATUS[r.status][1]} />
              <Text style={{ flex: 1, fontSize: 12, color: colors.ash }} numberOfLines={1}>{[r.tenant ? 'Tenant ' + r.tenant : null, r.landlord ? 'Landlord ' + r.landlord : null].filter(Boolean).join(' · ') || r.reference}</Text>
            </View>
          </Pressable>
        )}
      />
    </View>
  );
}
