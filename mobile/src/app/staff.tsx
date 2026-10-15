// Staff (office): active / inactive people with years of service, and contract renewal dates (12-month terms)
// with one-tap Renew for HR / admin. Full HR records stay on the web.
import { Stack } from 'expo-router';
import { useState } from 'react';
import { FlatList, Linking, Pressable, RefreshControl, Text, View } from 'react-native';
import { Badge, Button, Chip, Empty, ErrorBox, Icon, Loading, Muted } from '../components/ui';
import { api, BASE_URL } from '../lib/api';
import { hasRole, useAuth } from '../lib/auth';
import { confirm, notice } from '../lib/dialog';
import { date, telUrl } from '../lib/format';
import { colors } from '../lib/theme';
import { useApi } from '../lib/useApi';

type Person = { id: number; name: string; role_title: string; branch: string | null; phone: string | null; status: string; active: boolean;
  start_date: string | null; end_date: string | null; contract_renewal_date: string | null; years_of_service: number | null };
type Contract = { id: number; name: string; type: string; start_date: string; expiry_date: string | null; days_left: number | null; is_current: boolean; staff_active: boolean };

export default function Staff() {
  const { session } = useAuth();
  const isHr = hasRole(session, ['admin', 'hr']);
  const [tab, setTab] = useState<'active' | 'inactive' | 'renewals'>('active');
  const people = useApi<{ data: Person[] }>(tab === 'renewals' ? null : '/staff?per_page=200&status=' + tab);
  const contracts = useApi<{ data: Contract[] }>(tab === 'renewals' && isHr ? '/contracts' : null);

  const renew = async (c: Contract) => {
    if (!(await confirm('Renew for 12 months?', `${c.name} — ${c.type}, from the day after ${c.expiry_date ? date(c.expiry_date) : 'today'}.`, 'Renew'))) return;
    try { await api('/contracts/' + c.id + '/renew', { method: 'POST', body: {} }); notice('Renewed', 'Upload the signed copy on the web when you have it.'); contracts.reload(); }
    catch (e: any) { notice('Not renewed', e.message); }
  };

  const renewals = (contracts.data?.data ?? []).filter((c) => c.is_current && c.staff_active && c.expiry_date).sort((a, b) => (a.days_left ?? 0) - (b.days_left ?? 0));
  const src = tab === 'renewals' ? contracts : people;

  return (
    <View style={{ flex: 1, backgroundColor: colors.cream }}>
      <Stack.Screen options={{ title: 'Staff' }} />
      <View style={{ flexDirection: 'row', gap: 8, padding: 16, paddingBottom: 8 }}>
        <Chip label="Active" active={tab === 'active'} onPress={() => setTab('active')} />
        <Chip label="Inactive (left)" active={tab === 'inactive'} onPress={() => setTab('inactive')} />
        {isHr ? <Chip label="Contract renewals" active={tab === 'renewals'} onPress={() => setTab('renewals')} /> : null}
      </View>
      {src.loading ? <Loading /> : src.error ? <View style={{ padding: 16 }}><ErrorBox message={src.error} onRetry={src.reload} /></View> : tab === 'renewals' ? (
        <FlatList data={renewals} keyExtractor={(c) => String(c.id)} contentContainerStyle={{ padding: 16, paddingTop: 4, gap: 8, paddingBottom: 40 }}
          refreshControl={<RefreshControl refreshing={contracts.refreshing} onRefresh={contracts.refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
          ListHeaderComponent={<Muted style={{ marginBottom: 6 }}>Agents are on 12-month contracts, renewed yearly. Soonest first.</Muted>}
          ListEmptyComponent={<Empty icon="document-text-outline" title="No contracts with an end date" />}
          renderItem={({ item: c }) => {
            const d = c.days_left ?? 0;
            return (
              <View style={{ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: d <= 30 ? '#efd5d3' : colors.line, padding: 14, gap: 6 }}>
                <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                  <Text style={{ flex: 1, fontSize: 15, fontWeight: '700', color: colors.ink }}>{c.name}</Text>
                  <Badge label={d < 0 ? 'Expired ' + -d + ' days ago' : d === 0 ? 'Ends today' : d + ' days left'} tone={d <= 30 ? 'danger' : d <= 90 ? 'warning' : 'neutral'} />
                </View>
                <Text style={{ fontSize: 12.5, color: colors.ash }}>{c.type + ' · renews ' + (c.expiry_date ? date(c.expiry_date) : '—')}</Text>
                {d <= 90 ? <Button title="Renew 12 months" small icon="refresh" onPress={() => renew(c)} style={{ alignSelf: 'flex-start' }} /> : null}
              </View>
            );
          }} />
      ) : (
        <FlatList data={people.data?.data ?? []} keyExtractor={(p) => String(p.id)} contentContainerStyle={{ padding: 16, paddingTop: 4, gap: 8, paddingBottom: 40 }}
          refreshControl={<RefreshControl refreshing={people.refreshing} onRefresh={people.refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
          ListHeaderComponent={tab === 'inactive' ? <Muted style={{ marginBottom: 6 }}>People who have left. Their contracts and records are kept for 5 years (web → Staff Directory).</Muted> : null}
          ListEmptyComponent={<Empty icon="people-outline" title={tab === 'inactive' ? 'Nobody has left' : 'No staff'} />}
          ListFooterComponent={<Button title="Full staff records (web)" variant="secondary" small icon="open-outline" style={{ marginTop: 12, alignSelf: 'center' }} onPress={() => Linking.openURL(BASE_URL + '/hr/StaffDirectory.html')} />}
          renderItem={({ item: p }) => (
            <View style={{ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: colors.line, padding: 14, flexDirection: 'row', alignItems: 'center', gap: 12 }}>
              <View style={{ flex: 1, gap: 3 }}>
                <Text style={{ fontSize: 15, fontWeight: '700', color: colors.ink }}>{p.name}</Text>
                <Text style={{ fontSize: 12.5, color: colors.ash }}>{[p.role_title, p.branch].filter(Boolean).join(' · ')}</Text>
                <Text style={{ fontSize: 12, color: colors.ash }}>
                  {!p.active ? 'Left ' + (p.end_date ? date(p.end_date) : '') : [p.years_of_service ? p.years_of_service + ' yr' + (p.years_of_service === 1 ? '' : 's') + ' service' : p.start_date ? 'Started ' + date(p.start_date) : null,
                    p.contract_renewal_date ? 'contract renews ' + date(p.contract_renewal_date) : null].filter(Boolean).join(' · ')}
                </Text>
              </View>
              {p.phone && p.active ? <Pressable hitSlop={10} onPress={() => Linking.openURL(telUrl(p.phone))} accessibilityLabel={'Call ' + p.name}><Icon name="call-outline" /></Pressable> : null}
            </View>
          )} />
      )}
    </View>
  );
}
