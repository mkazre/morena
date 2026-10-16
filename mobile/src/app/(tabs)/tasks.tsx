// Tasks: my to-do list, and (office) tasks I've given others. Own tasks tick off; given tasks go through
// "done — reply" → the giver closes it or sends it back. Tap a task for its thread and actions.
import { router } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useState } from 'react';
import { FlatList, Pressable, RefreshControl, ScrollView, Text, View } from 'react-native';
import { Badge, Button, Chip, Empty, ErrorBox, Icon, Loading } from '../../components/ui';
import { api } from '../../lib/api';
import { hasRole, OFFICE_ROLES, useAuth } from '../../lib/auth';
import { confirm, notice } from '../../lib/dialog';
import { date, due } from '../../lib/format';
import { colors } from '../../lib/theme';
import type { Task } from '../../lib/types';
import { useApi } from '../../lib/useApi';

type Filter = 'open' | 'review' | 'closed' | 'all';

export default function Tasks() {
  const { session } = useAuth();
  const canGive = hasRole(session, OFFICE_ROLES);
  const isAdmin = hasRole(session, ['admin']);
  const [scope, setScope] = useState<'mine' | 'given'>('mine');
  const [filter, setFilter] = useState<Filter>('open');
  const { data, setData, error, loading, refreshing, refresh, reload } = useApi<{ data: Task[]; counts?: { awaiting_my_review: number } }>('/tasks?scope=' + scope);
  const all = data?.data ?? [];
  const match = (t: Task) => (filter === 'all' ? true : filter === 'open' ? t.status === 'open' : filter === 'review' ? t.status === 'submitted' : t.status === 'closed');
  const tasks = all.filter(match);
  const overdue = all.filter((t) => t.overdue).length;
  const toReview = data?.counts?.awaiting_my_review ?? 0;

  const tap = async (t: Task) => {
    // Own task: tick. Given task: open it to reply / review.
    if (t.delegated) { router.push(`/task/${t.id}`); return; }
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    setData((d) => (d ? { ...d, data: d.data.map((x) => (x.id === t.id ? { ...x, done: !x.done, status: x.done ? 'open' : 'closed', overdue: false } : x)) } : d));
    try {
      const out = await api<Task>('/tasks/' + t.id + '/toggle', { method: 'POST' });
      setData((d) => (d ? { ...d, data: d.data.map((x) => (x.id === t.id ? out : x)) } : d));
    } catch { reload(); }
  };
  const remove = async (t: Task) => {
    if (!isAdmin) return;
    if (!(await confirm('Delete task?', t.title + '\n\n' + 'It goes to the Archive — an administrator can restore it.', 'Delete', true))) return;
    try { await api('/tasks/' + t.id, { method: 'DELETE' }); } catch (e: any) { notice('Not deleted', e.message); }
    reload();
  };
  const switchScope = (s: 'mine' | 'given') => { setScope(s); setFilter(s === 'given' ? 'review' : 'open'); };

  const statusBadge = (t: Task) => t.status === 'submitted' ? <Badge label="Awaiting review" tone="warning" />
    : t.status === 'closed' && t.delegated ? <Badge label="Closed" tone="success" /> : t.priority === 'high' ? <Badge label="High" tone="danger" /> : null;

  return (
    <View style={{ flex: 1, backgroundColor: colors.cream }}>
      {canGive ? (
        <View style={{ flexDirection: 'row', gap: 8, paddingHorizontal: 16, paddingTop: 12 }}>
          <Chip label="My tasks" active={scope === 'mine'} onPress={() => switchScope('mine')} />
          <Chip label={'Tasks I’ve given' + (toReview ? ` (${toReview} to review)` : '')} active={scope === 'given'} onPress={() => switchScope('given')} />
        </View>
      ) : null}
      <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ flexGrow: 0 }} contentContainerStyle={{ gap: 8, padding: 16, paddingBottom: 8, alignItems: 'center' }}>
        {(scope === 'given' ? [['review', 'Awaiting my review'], ['open', 'Open'], ['closed', 'Closed'], ['all', 'All']] : [['open', 'Open'], ['review', 'Submitted'], ['closed', 'Done'], ['all', 'All']] as const)
          .map(([k, label]) => <Chip key={k} label={label} active={filter === k} onPress={() => setFilter(k as Filter)} />)}
        {overdue > 0 ? <Badge label={overdue + ' overdue'} tone="danger" /> : null}
      </ScrollView>
      {loading ? <Loading /> : error ? <View style={{ padding: 16 }}><ErrorBox message={error} onRetry={reload} /></View> : (
        <FlatList
          data={tasks}
          keyExtractor={(t) => String(t.id)}
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 96, gap: 8 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
          ListEmptyComponent={<Empty icon="checkbox-outline" title={scope === 'given' && filter === 'review' ? 'Nothing waiting for your review' : filter === 'closed' ? 'Nothing completed yet' : 'Nothing to do'}
            text={scope === 'given' ? 'Give someone a task with “New task” → Assign to.' : 'Tasks with a due date also appear in your phone calendar if you subscribed on the web.'} />}
          renderItem={({ item: t }) => {
            const last = t.updates[t.updates.length - 1];
            return (
              <Pressable onPress={() => router.push(`/task/${t.id}`)} onLongPress={() => remove(t)}
                style={{ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: t.overdue ? '#efd5d3' : t.status === 'submitted' ? '#f1e2c3' : colors.line, padding: 14, flexDirection: 'row', gap: 12, alignItems: 'flex-start' }}>
                <Pressable onPress={() => tap(t)} hitSlop={10} accessibilityLabel={t.delegated ? 'Open ' + t.title : 'Complete ' + t.title}>
                  <Icon name={t.status === 'closed' ? 'checkbox' : t.status === 'submitted' ? 'hourglass-outline' : 'square-outline'} color={t.status === 'closed' ? colors.success : t.overdue ? colors.danger : colors.maroon} size={22} />
                </Pressable>
                <View style={{ flex: 1, gap: 3 }}>
                  <Text style={{ fontSize: 14.5, fontWeight: '600', color: t.status === 'closed' ? colors.ash : colors.ink, textDecorationLine: t.status === 'closed' ? 'line-through' : 'none' }}>{t.title}</Text>
                  <Text style={{ fontSize: 12.5, color: t.overdue ? colors.danger : colors.ash }}>
                    {[scope === 'given' ? 'To ' + (t.assignee || '—') : t.given_by ? 'From ' + t.given_by : null,
                      t.status === 'closed' && t.completed_at ? 'Closed ' + date(t.completed_at) : t.due_at ? (t.overdue ? 'Overdue · ' : '') + due(t.due_at) : 'No due date',
                      t.related?.label].filter(Boolean).join(' · ')}
                  </Text>
                  {last?.body ? <Text style={{ fontSize: 12.5, color: colors.ink }} numberOfLines={2}>“{last.body}” — {last.by}</Text> : t.notes ? <Text style={{ fontSize: 12.5, color: colors.ash }} numberOfLines={2}>{t.notes}</Text> : null}
                </View>
                {statusBadge(t)}
              </Pressable>
            );
          }}
        />
      )}
      <View style={{ position: 'absolute', right: 16, bottom: 16 }}>
        <Button title="New task" icon="add" onPress={() => router.push('/task/new')} style={{ borderRadius: 26, paddingHorizontal: 20, elevation: 3, shadowColor: '#000', shadowOpacity: 0.15, shadowRadius: 8, shadowOffset: { width: 0, height: 3 } }} />
      </View>
    </View>
  );
}
