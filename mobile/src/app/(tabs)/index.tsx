// "Today": appointments, tasks due and leads to follow up (GET /my-day), with one-tap call / WhatsApp.
import { router } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { Linking, Pressable, Text, View } from 'react-native';
import { Badge, Button, Card, Empty, ErrorBox, H2, Icon, Loading, Muted, Row, Screen } from '../../components/ui';
import { api } from '../../lib/api';
import { hasRole, OFFICE_ROLES, useAuth } from '../../lib/auth';
import { due, scoreTone, telUrl, waUrl } from '../../lib/format';
import { colors } from '../../lib/theme';
import { useApi } from '../../lib/useApi';

type MyDay = {
  greeting: string;
  tasks: { id: number; title: string; due_at: string | null; overdue: boolean; priority: string; related: { label: string } | null }[];
  appointments: { id: number; type: string; title: string; starts_at: string; location: string | null; attendee: string | null; phone: string | null }[];
  follow_ups: { id: number; name: string; phone: string | null; interest: string | null; score: number; last_contacted_at: string | null }[];
  uploads_to_file: number; approvals: number; tasks_to_review?: number;
};
type Celebration = { type: 'birthday' | 'anniversary'; days: number; label: string; client: { id: number; name: string; phone: string | null }; whatsapp_text: string };

export default function Today() {
  const { session } = useAuth();
  const { data, setData, error, loading, refreshing, refresh, reload } = useApi<MyDay>('/my-day');
  const first = session?.user.name.split(' ')[0] ?? '';
  const office = hasRole(session, OFFICE_ROLES);
  const celeb = useApi<{ data: Celebration[] }>(office ? '/clients/celebrations?days=1' : null);
  const todayCeleb = (celeb.data?.data ?? []).filter((c) => c.days === 0);

  const toggle = async (id: number) => {
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    setData((d) => (d ? { ...d, tasks: d.tasks.filter((t) => t.id !== id) } : d));
    await api('/tasks/' + id + '/toggle', { method: 'POST' }).catch(reload);
  };
  const whatsapp = (lead: MyDay['follow_ups'][number]) => {
    const url = waUrl(lead.phone, `Hi ${lead.name.split(' ')[0]}, ${first} from Morena Properties here — are you still looking?`);
    if (!url) return;
    api('/leads/' + lead.id, { method: 'PUT', body: { contacted: true } }).catch(() => {});
    Linking.openURL(url);
  };

  return (
    <>
      <Screen refreshing={refreshing} onRefresh={refresh}>
        <View style={{ gap: 2, marginBottom: 2 }}>
          <Text style={{ fontSize: 22, fontWeight: '700', color: colors.ink }}>{data?.greeting ?? 'Hello, ' + first}</Text>
          <Muted>Here’s your day</Muted>
        </View>
        <View style={{ flexDirection: 'row', gap: 10 }}>
          <Button title="Task" icon="add" small variant="secondary" onPress={() => router.push('/task/new')} style={{ flex: 1 }} />
          <Button title="Appointment" icon="calendar-outline" small variant="secondary" onPress={() => router.push('/appointment/new')} style={{ flex: 1 }} />
          <Button title="Inspection" icon="clipboard-outline" small variant="secondary" onPress={() => router.push('/inspections')} style={{ flex: 1 }} />
        </View>
        {loading ? <Loading /> : error ? <ErrorBox message={error} onRetry={reload} /> : data ? (
          <>
            {data.tasks_to_review ? (
              <Card onPress={() => router.push('/tasks')} style={{ backgroundColor: colors.warningBg, borderColor: '#f1e2c3', flexDirection: 'row', alignItems: 'center', gap: 10 }}>
                <Icon name="hourglass-outline" color={colors.warning} />
                <Text style={{ flex: 1, color: colors.warning, fontWeight: '700' }}>{data.tasks_to_review} task{data.tasks_to_review === 1 ? '' : 's'} you gave {data.tasks_to_review === 1 ? 'is' : 'are'} done — review and close</Text>
                <Icon name="chevron-forward" size={18} color={colors.warning} />
              </Card>
            ) : null}
            {todayCeleb.length ? (
              <Card>
                <H2 right={<Pressable onPress={() => router.push('/clients')}><Text style={{ color: colors.maroon, fontWeight: '600' }}>Clients</Text></Pressable>}>Client celebrations today</H2>
                {todayCeleb.map((c, i) => (
                  <Row key={i} last={i === todayCeleb.length - 1} title={c.client.name} subtitle={c.label} left={<Icon name={c.type === 'birthday' ? 'gift-outline' : 'home-outline'} />}
                    onPress={() => router.push(`/client/${c.client.id}`)}
                    right={c.client.phone ? <Pressable onPress={() => Linking.openURL(waUrl(c.client.phone, c.whatsapp_text))} hitSlop={10} accessibilityLabel={'WhatsApp ' + c.client.name}><Icon name="logo-whatsapp" color={colors.whatsapp} size={22} /></Pressable> : undefined} />
                ))}
              </Card>
            ) : null}
            {data.approvals > 0 || data.uploads_to_file > 0 ? (
              <Card style={{ backgroundColor: colors.warningBg, borderColor: '#f1e2c3', gap: 4 }}>
                {data.approvals > 0 ? <Text style={{ color: colors.warning, fontWeight: '700' }}>{data.approvals} leave request{data.approvals === 1 ? '' : 's'} waiting for approval (web)</Text> : null}
                {data.uploads_to_file > 0 ? <Text style={{ color: colors.warning, fontWeight: '700' }}>{data.uploads_to_file} client upload{data.uploads_to_file === 1 ? '' : 's'} to file</Text> : null}
              </Card>
            ) : null}

            <Card>
              <H2 right={<Pressable onPress={() => router.push('/calendar')}><Text style={{ color: colors.maroon, fontWeight: '600' }}>Calendar</Text></Pressable>}>Appointments</H2>
              {data.appointments.length === 0 ? <Muted>Nothing booked today or tomorrow.</Muted> : data.appointments.map((a, i) => (
                <Row key={a.id} last={i === data.appointments.length - 1} title={a.title} subtitle={[due(a.starts_at), a.location, a.attendee].filter(Boolean).join(' · ')}
                  left={<Icon name="calendar-outline" />}
                  right={a.phone ? <Pressable onPress={() => Linking.openURL(telUrl(a.phone))} hitSlop={10}><Icon name="call-outline" /></Pressable> : undefined} />
              ))}
            </Card>

            <Card>
              <H2 right={<Pressable onPress={() => router.push('/tasks')}><Text style={{ color: colors.maroon, fontWeight: '600' }}>All tasks</Text></Pressable>}>Tasks due</H2>
              {data.tasks.length === 0 ? <Muted>No tasks due — nice.</Muted> : data.tasks.map((t, i) => (
                <Row key={t.id} last={i === data.tasks.length - 1} title={t.title}
                  subtitle={[t.due_at ? (t.overdue ? 'Overdue · ' : '') + due(t.due_at) : 'No due date', t.related?.label].filter(Boolean).join(' · ')}
                  left={<Pressable onPress={() => toggle(t.id)} hitSlop={10} accessibilityLabel={'Complete ' + t.title}><Icon name="square-outline" color={t.overdue ? colors.danger : colors.maroon} /></Pressable>} />
              ))}
            </Card>

            <Card>
              <H2>Leads to follow up</H2>
              {data.follow_ups.length === 0 ? <Empty icon="checkmark-done-outline" title="All caught up" text="Every lead has been contacted this week." /> : data.follow_ups.map((l, i) => (
                <Row key={l.id} last={i === data.follow_ups.length - 1} title={l.name} onPress={() => router.push(`/lead/${l.id}`)}
                  subtitle={(l.interest || 'No brief yet') + ' · ' + (l.last_contacted_at ? 'last contact ' + due(l.last_contacted_at).toLowerCase() : 'never contacted')}
                  left={<Badge label={String(l.score ?? 0)} tone={scoreTone(l.score)} />}
                  right={l.phone ? <Pressable onPress={() => whatsapp(l)} hitSlop={10} accessibilityLabel={'WhatsApp ' + l.name}><Icon name="logo-whatsapp" color={colors.whatsapp} size={22} /></Pressable> : undefined} />
              ))}
            </Card>
          </>
        ) : null}
      </Screen>
    </>
  );
}
