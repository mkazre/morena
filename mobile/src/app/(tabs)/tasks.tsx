// Tasks: open / done, tick to complete, long-press to delete.
import { router } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useState } from 'react';
import { FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { Badge, Button, Chip, Empty, ErrorBox, Icon, Loading } from '../../components/ui';
import { api } from '../../lib/api';
import { confirm } from '../../lib/dialog';
import { due } from '../../lib/format';
import { colors } from '../../lib/theme';
import type { Task } from '../../lib/types';
import { useApi } from '../../lib/useApi';

export default function Tasks() {
  const [filter, setFilter] = useState<'open' | 'done' | 'all'>('open');
  const { data, setData, error, loading, refreshing, refresh, reload } = useApi<{ data: Task[] }>('/tasks?scope=mine');
  const all = data?.data ?? [];
  const tasks = all.filter((t) => (filter === 'all' ? true : filter === 'open' ? !t.done : t.done));
  const overdue = all.filter((t) => t.overdue).length;

  const toggle = async (t: Task) => {
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    setData((d) => (d ? { data: d.data.map((x) => (x.id === t.id ? { ...x, done: !x.done, overdue: false } : x)) } : d));
    try {
      const out = await api<Task>('/tasks/' + t.id + '/toggle', { method: 'POST' });
      setData((d) => (d ? { data: d.data.map((x) => (x.id === t.id ? out : x)) } : d));
    } catch { reload(); }
  };
  const remove = async (t: Task) => {
    if (!(await confirm('Delete task?', t.title, 'Delete', true))) return;
    await api('/tasks/' + t.id, { method: 'DELETE' }).catch(() => {});
    reload();
  };

  return (
    <View style={{ flex: 1, backgroundColor: colors.cream }}>
      <View style={{ flexDirection: 'row', gap: 8, padding: 16, paddingBottom: 8, alignItems: 'center' }}>
        <Chip label="Open" active={filter === 'open'} onPress={() => setFilter('open')} />
        <Chip label="Done" active={filter === 'done'} onPress={() => setFilter('done')} />
        <Chip label="All" active={filter === 'all'} onPress={() => setFilter('all')} />
        {overdue > 0 ? <View style={{ marginLeft: 'auto' }}><Badge label={overdue + ' overdue'} tone="danger" /></View> : null}
      </View>
      {loading ? <Loading /> : error ? <View style={{ padding: 16 }}><ErrorBox message={error} onRetry={reload} /></View> : (
        <FlatList
          data={tasks}
          keyExtractor={(t) => String(t.id)}
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 96, gap: 8 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.maroon} colors={[colors.maroon]} />}
          ListEmptyComponent={<Empty icon="checkbox-outline" title={filter === 'done' ? 'Nothing completed yet' : 'Nothing to do'} text="Tasks with a due date also appear in your phone calendar if you subscribed on the web." />}
          renderItem={({ item: t }) => (
            <Pressable onPress={() => toggle(t)} onLongPress={() => remove(t)} style={{ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: t.overdue ? '#efd5d3' : colors.line, padding: 14, flexDirection: 'row', gap: 12, alignItems: 'flex-start' }}>
              <Icon name={t.done ? 'checkbox' : 'square-outline'} color={t.done ? colors.success : t.overdue ? colors.danger : colors.maroon} size={22} />
              <View style={{ flex: 1, gap: 3 }}>
                <Text style={{ fontSize: 14.5, fontWeight: '600', color: t.done ? colors.ash : colors.ink, textDecorationLine: t.done ? 'line-through' : 'none' }}>{t.title}</Text>
                <Text style={{ fontSize: 12.5, color: t.overdue ? colors.danger : colors.ash }}>
                  {[t.due_at ? (t.overdue ? 'Overdue · ' : '') + due(t.due_at) : 'No due date', t.related?.label].filter(Boolean).join(' · ')}
                </Text>
                {t.notes ? <Text style={{ fontSize: 12.5, color: colors.ash }} numberOfLines={2}>{t.notes}</Text> : null}
              </View>
              {t.priority === 'high' ? <Badge label="High" tone="danger" /> : null}
            </Pressable>
          )}
        />
      )}
      <View style={{ position: 'absolute', right: 16, bottom: 16 }}>
        <Button title="New task" icon="add" onPress={() => router.push('/task/new')} style={{ borderRadius: 26, paddingHorizontal: 20, elevation: 3, shadowColor: '#000', shadowOpacity: 0.15, shadowRadius: 8, shadowOffset: { width: 0, height: 3 } }} />
      </View>
    </View>
  );
}
