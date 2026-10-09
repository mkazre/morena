// Agenda: the next 30 days of appointments, grouped by day.
import { router, Stack } from 'expo-router';
import { Linking, Pressable, Text, View } from 'react-native';
import { Badge, Card, Empty, ErrorBox, Icon, Loading, Screen } from '../components/ui';
import { telUrl } from '../lib/format';
import { colors } from '../lib/theme';
import type { Appointment } from '../lib/types';
import { useApi } from '../lib/useApi';

const ymd = (d: Date) => d.toISOString().slice(0, 10);
const TONE: Record<string, 'brand' | 'info' | 'success' | 'warning' | 'neutral'> = { viewing: 'brand', valuation: 'info', signing: 'success', inspection: 'warning' };

export default function Calendar() {
  const from = new Date();
  const to = new Date(); to.setDate(to.getDate() + 30);
  const { data, error, loading, refreshing, refresh, reload } = useApi<{ data: Appointment[] }>(`/appointments?from=${ymd(from)}&to=${ymd(to)}`);
  const items = (data?.data ?? []).filter((a) => a.status !== 'cancelled' && new Date(a.ends_at) >= new Date(new Date().setHours(0, 0, 0, 0)));
  const groups = items.reduce<Record<string, Appointment[]>>((g, a) => { const k = new Date(a.starts_at).toDateString(); (g[k] ??= []).push(a); return g; }, {});

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ headerRight: () => <Pressable onPress={() => router.push('/appointment/new')} hitSlop={10} style={{ marginRight: 8 }}><Icon name="add-circle-outline" size={26} /></Pressable> }} />
      {loading ? <Loading /> : error ? <ErrorBox message={error} onRetry={reload} /> : items.length === 0 ? (
        <Empty icon="calendar-outline" title="Nothing booked in the next 30 days" text="Tap + to book a viewing, valuation or meeting." />
      ) : Object.entries(groups).map(([day, list]) => {
        const d = new Date(day);
        const today = d.toDateString() === new Date().toDateString();
        return (
          <View key={day} style={{ gap: 8 }}>
            <Text style={{ fontSize: 12, fontWeight: '700', color: today ? colors.maroon : colors.ash, textTransform: 'uppercase', letterSpacing: 0.5, marginTop: 4 }}>
              {today ? 'Today' : d.toLocaleDateString('en-ZA', { weekday: 'long', day: 'numeric', month: 'long' })}
            </Text>
            {list.map((a) => (
              <Card key={a.id} style={{ flexDirection: 'row', gap: 12, alignItems: 'center' }}>
                <View style={{ alignItems: 'center', width: 52 }}>
                  <Text style={{ fontSize: 15, fontWeight: '800', color: colors.ink }}>{new Date(a.starts_at).toTimeString().slice(0, 5)}</Text>
                  <Text style={{ fontSize: 11, color: colors.ash }}>{Math.round((new Date(a.ends_at).getTime() - new Date(a.starts_at).getTime()) / 60000)} min</Text>
                </View>
                <View style={{ flex: 1, gap: 4 }}>
                  <Text style={{ fontSize: 14.5, fontWeight: '700', color: colors.ink }}>{a.title}</Text>
                  <Text style={{ fontSize: 12.5, color: colors.ash }}>{[a.location, a.attendee_name, a.agent].filter(Boolean).join(' · ')}</Text>
                  <Badge label={a.type} tone={TONE[a.type] ?? 'neutral'} />
                </View>
                {a.attendee_phone ? <Pressable hitSlop={10} onPress={() => Linking.openURL(telUrl(a.attendee_phone))}><Icon name="call-outline" /></Pressable> : null}
              </Card>
            ))}
          </View>
        );
      })}
    </Screen>
  );
}
