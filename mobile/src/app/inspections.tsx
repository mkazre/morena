// Inspections list: agents see their own, managers their branch, admins all. Start incoming, or outgoing from an incoming.
import { router, Stack } from 'expo-router';
import { useState } from 'react';
import { FlatList, Pressable, RefreshControl, Text, TextInput, View } from 'react-native';
import { Badge, Button, Chip, Empty, ErrorBox, Icon, Loading } from '../components/ui';
import { api } from '../lib/api';
import { confirm, notice } from '../lib/dialog';
import { hasRole, useAuth } from '../lib/auth';
import { date } from '../lib/format';
import type { InspectionSummary } from '../lib/inspections';
import { colors } from '../lib/theme';
import { useApi } from '../lib/useApi';

export default function Inspections() {
  const isAdmin = hasRole(useAuth().session, ['admin']);
  const [filter, setFilter] = useState<'all' | 'draft' | 'completed' | 'incoming' | 'outgoing'>('all');
  const [search, setSearch] = useState('');
  const [busy, setBusy] = useState(false);
  const { data, error, loading, refreshing, refresh, reload } = useApi<{ data: InspectionSummary[] }>('/inspections');
  const q = search.trim().toLowerCase();
  const rows = (data?.data ?? []).filter((r) => (filter === 'all' ? true : filter === 'draft' || filter === 'completed' ? r.status === filter : r.type === filter))
    .filter((r) => !q || [r.reference, r.property_address, r.tenant_name].some((v) => (v || '').toLowerCase().includes(q)));

  const create = async (body: Record<string, unknown>) => {
    setBusy(true);
    try {
      const res = await api<{ id: number }>('/inspections', { method: 'POST', body });
      router.push(`/inspection/${res.id}`);
    } catch (e: any) {
      notice('Could not start the inspection', e.message);
    } finally {
      setBusy(false);
    }
  };

  const remove = async (r: InspectionSummary) => {
    if (!isAdmin) return;
    if (!(await confirm('Delete ' + r.reference + '?', 'With its photos, videos and signatures. ' + 'It goes to the Archive — an administrator can restore it.', 'Delete', true))) return;
    try { await api('/inspections/' + r.id, { method: 'DELETE' }); reload(); }
    catch (e: any) { notice('Not deleted', e.message); }
  };

  return (
    <View style={{ flex: 1, backgroundColor: colors.cream }}>
      <Stack.Screen options={{ title: 'Inspections' }} />
      <View style={{ padding: 16, paddingBottom: 8, gap: 10 }}>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#fff', borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12 }}>
          <Icon name="search" size={18} color={colors.ash} />
          <TextInput value={search} onChangeText={setSearch} placeholder="Address, tenant or INS-number" placeholderTextColor="#9a948e" style={{ flex: 1, paddingVertical: 11, fontSize: 15, color: colors.ink }} />
        </View>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
          {([['all', 'All'], ['draft', 'In progress'], ['completed', 'Completed'], ['incoming', 'Incoming'], ['outgoing', 'Outgoing']] as const).map(([k, l]) =>
            <Chip key={k} label={l} active={filter === k} onPress={() => setFilter(k)} />)}
        </View>
      </View>
      {loading ? <Loading /> : error ? <View style={{ padding: 16 }}><ErrorBox message={error} onRetry={reload} /></View> : (
        <FlatList
          data={rows}
          keyExtractor={(r) => String(r.id)}
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 100, gap: 8 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
          ListEmptyComponent={<Empty icon="clipboard-outline" title="No inspections yet" text="Start an incoming inspection when a tenant moves in. Take photos and videos room by room. Long-press one to delete it." />}
          renderItem={({ item: r }) => (
            <Pressable onPress={() => router.push(`/inspection/${r.id}`)} onLongPress={() => remove(r)} style={({ pressed }) => ({ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: colors.line, padding: 14, gap: 8, opacity: pressed ? 0.85 : 1 })}>
              <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                <Text style={{ fontWeight: '800', color: colors.ink }}>{r.reference}</Text>
                <Badge label={r.type === 'incoming' ? 'Incoming' : 'Outgoing'} tone={r.type === 'incoming' ? 'info' : 'brand'} />
                <View style={{ marginLeft: 'auto' }}><Badge label={r.status === 'completed' ? 'Completed' : 'In progress'} tone={r.status === 'completed' ? 'success' : 'warning'} /></View>
              </View>
              <Text style={{ fontSize: 14.5, fontWeight: '600', color: colors.ink }} numberOfLines={2}>{r.property_address || 'No address yet'}</Text>
              <Text style={{ fontSize: 12.5, color: colors.ash }}>{[r.tenant_name, r.inspection_date ? date(r.inspection_date) : null, r.media_count ? r.media_count + ' photo/video' : null].filter(Boolean).join(' · ')}</Text>
              <View style={{ height: 6, borderRadius: 3, backgroundColor: colors.lineSoft, overflow: 'hidden' }}>
                <View style={{ width: `${r.progress.percent}%`, height: '100%', backgroundColor: r.progress.percent === 100 ? colors.success : colors.maroon }} />
              </View>
              {r.type === 'incoming' && r.status === 'completed' ? (
                <Pressable onPress={() => create({ type: 'outgoing', incoming_id: r.id })} hitSlop={8} style={{ alignSelf: 'flex-start' }}>
                  <Text style={{ color: colors.maroon, fontWeight: '700', fontSize: 13 }}>Start outgoing inspection →</Text>
                </Pressable>
              ) : null}
            </Pressable>
          )}
        />
      )}
      <View style={{ position: 'absolute', right: 16, bottom: 16 }}>
        <Button title="New incoming" icon="add" loading={busy} onPress={() => create({ type: 'incoming' })}
          style={{ borderRadius: 26, paddingHorizontal: 20, elevation: 3, shadowColor: '#000', shadowOpacity: 0.15, shadowRadius: 8, shadowOffset: { width: 0, height: 3 } }} />
      </View>
    </View>
  );
}
