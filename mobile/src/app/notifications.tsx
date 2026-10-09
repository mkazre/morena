// In-app notifications (mentions, deal moves, expiries, leave decisions…). Tapping marks it read.
import { router, Stack } from 'expo-router';
import { Pressable, Text, View } from 'react-native';
import { Empty, ErrorBox, Icon, Loading, Screen } from '../components/ui';
import { api } from '../lib/api';
import { ago } from '../lib/format';
import { colors } from '../lib/theme';
import { useApi } from '../lib/useApi';

type Note = { id: number; type: string; title: string; body: string | null; url: string | null; read: boolean; at: string };

// Web links that have an equivalent screen in the app.
function appRoute(url: string | null) {
  if (!url) return null;
  const deal = url.match(/DealDetail\.html\?id=(\d+)/);
  if (deal) return `/deal/${deal[1]}`;
  if (url.includes('Tasks.html')) return '/tasks';
  if (url.includes('Calendar.html')) return '/calendar';
  if (url.includes('Leads.html')) return '/leads';
  return null;
}

export default function Notifications() {
  const { data, setData, error, loading, refreshing, refresh, reload } = useApi<{ unread: number; data: Note[] }>('/notifications');
  const markAll = async () => {
    const out = await api<{ unread: number }>('/notifications/read', { method: 'POST', body: {} }).catch(() => null);
    if (out) setData((d) => (d ? { unread: 0, data: d.data.map((n) => ({ ...n, read: true })) } : d));
  };
  const open = (n: Note) => {
    if (!n.read) {
      api('/notifications/read', { method: 'POST', body: { ids: [n.id] } }).catch(() => {});
      setData((d) => (d ? { unread: Math.max(0, d.unread - 1), data: d.data.map((x) => (x.id === n.id ? { ...x, read: true } : x)) } : d));
    }
    const r = appRoute(n.url);
    if (r) router.push(r as any);
  };

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ headerRight: () => (data?.unread ? <Pressable onPress={markAll} hitSlop={10} style={{ marginRight: 8 }}><Text style={{ color: colors.maroon, fontWeight: '600' }}>Mark all read</Text></Pressable> : null) }} />
      {loading ? <Loading /> : error ? <ErrorBox message={error} onRetry={reload} /> : !data?.data.length ? (
        <Empty icon="notifications-outline" title="You’re all caught up" />
      ) : data.data.map((n) => (
        <Pressable key={n.id} onPress={() => open(n)} style={{ backgroundColor: n.read ? '#fff' : '#fbf6f7', borderRadius: 14, borderWidth: 1, borderColor: n.read ? colors.line : '#ecd3d9', padding: 14, flexDirection: 'row', gap: 12 }}>
          <View style={{ width: 8, height: 8, borderRadius: 4, marginTop: 6, backgroundColor: n.read ? 'transparent' : colors.maroon }} />
          <View style={{ flex: 1, gap: 3 }}>
            <Text style={{ fontSize: 14, fontWeight: '700', color: colors.ink }}>{n.title}</Text>
            {n.body ? <Text style={{ fontSize: 13, color: colors.ash, lineHeight: 18 }}>{n.body}</Text> : null}
            <Text style={{ fontSize: 11.5, color: colors.ash }}>{ago(n.at)}</Text>
          </View>
          {appRoute(n.url) ? <Icon name="chevron-forward" size={18} color="#c4bfba" /> : null}
        </Pressable>
      ))}
    </Screen>
  );
}
