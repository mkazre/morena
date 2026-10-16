// One task: details, its thread (updates, "done" replies, sent back, closed) and the next action for the viewer.
import { router, Stack, useLocalSearchParams } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useState } from 'react';
import { Text, View } from 'react-native';
import { Badge, Button, Card, ErrorBox, Field, H2, Loading, Muted, Row, Screen } from '../../components/ui';
import { api } from '../../lib/api';
import { confirm, notice } from '../../lib/dialog';
import { hasRole, useAuth } from '../../lib/auth';
import { ago, date, due } from '../../lib/format';
import { colors } from '../../lib/theme';
import type { Task } from '../../lib/types';
import { useApi } from '../../lib/useApi';

const KIND: Record<string, [string, 'neutral' | 'warning' | 'danger' | 'success' | 'info']> = {
  comment: ['Update', 'neutral'], submitted: ['Done', 'warning'], sent_back: ['Sent back', 'danger'], closed: ['Closed', 'success'], reopened: ['Reopened', 'info'],
};

export default function TaskScreen() {
  const isAdmin = hasRole(useAuth().session, ['admin']);
  const { id } = useLocalSearchParams<{ id: string }>();
  const { data: t, setData, error, loading, refreshing, refresh, reload } = useApi<Task>('/tasks/' + id);
  const [text, setText] = useState('');
  const [busy, setBusy] = useState<string | null>(null);

  if (loading) return <Loading />;
  if (error || !t) return <Screen><ErrorBox message={error ?? 'Task not found'} onRetry={reload} /></Screen>;

  const act = async (action: string, path: string, opts: { needsText?: string; confirmText?: string } = {}) => {
    const body = text.trim();
    if (opts.needsText && !body) { notice(opts.needsText); return; }
    if (opts.confirmText && !(await confirm(opts.confirmText, t.title, 'Yes'))) return;
    setBusy(action);
    try {
      const out = await api<Task>('/tasks/' + t.id + path, { method: 'POST', body: body ? { body } : {} });
      setData(out);
      setText('');
      Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    } catch (e: any) { notice('Not done', e.message); }
    finally { setBusy(null); }
  };
  const remove = async () => {
    if (!(await confirm('Delete task?', t.title + '\n\n' + 'It goes to the Archive — an administrator can restore it.', 'Delete', true))) return;
    try { await api('/tasks/' + t.id, { method: 'DELETE' }); router.back(); } catch (e: any) { notice('Not deleted', e.message); }
  };

  const status = t.status === 'submitted' ? ['Awaiting review', 'warning'] : t.status === 'closed' ? ['Closed', 'success'] : t.overdue ? ['Overdue', 'danger'] : ['Open', 'info'];
  const canComment = t.delegated && t.status !== 'closed';

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ title: 'Task' }} />
      <Card style={{ gap: 6 }}>
        <Text style={{ fontSize: 18, fontWeight: '700', color: colors.ink }}>{t.title}</Text>
        <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }}>
          <Badge label={status[0]} tone={status[1] as any} />
          {t.priority !== 'normal' ? <Badge label={t.priority === 'high' ? 'High priority' : 'Low priority'} tone={t.priority === 'high' ? 'danger' : 'neutral'} /> : null}
        </View>
        {t.notes ? <Text style={{ fontSize: 14, color: colors.ink, lineHeight: 20, marginTop: 4 }}>{t.notes}</Text> : null}
      </Card>

      <Card style={{ paddingVertical: 4 }}>
        {t.delegated ? <Row title="Given by" subtitle={t.given_by || '—'} /> : null}
        <Row title="Assigned to" subtitle={t.assignee || '—'} />
        <Row title="Due" subtitle={t.due_at ? due(t.due_at) : 'No due date'} />
        <Row title="Created" subtitle={date(t.created_at)} />
        {t.submitted_at && t.status !== 'open' ? <Row title="Done" subtitle={date(t.submitted_at)} /> : null}
        {t.status === 'closed' && t.completed_at ? <Row title="Closed" subtitle={date(t.completed_at)} /> : null}
        {t.related ? <Row title="Linked to" subtitle={t.related.label} last
          onPress={t.related.type === 'deal' ? () => router.push(`/deal/${t.related!.url.split('id=')[1]}`) : undefined} /> : null}
      </Card>

      {t.delegated ? (
        <Card style={{ gap: 10 }}>
          <H2>Thread</H2>
          {t.updates.length === 0 ? <Muted>No updates yet.</Muted> : t.updates.map((u, i) => (
            <View key={i} style={{ borderTopWidth: i ? 1 : 0, borderTopColor: colors.lineSoft, paddingTop: i ? 10 : 0, gap: 4 }}>
              <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                <Badge label={KIND[u.kind]?.[0] ?? u.kind} tone={KIND[u.kind]?.[1] ?? 'neutral'} />
                <Text style={{ fontSize: 12.5, color: colors.ash }}><Text style={{ fontWeight: '700', color: colors.ink }}>{u.by}</Text> · {ago(u.at)}</Text>
              </View>
              {u.body ? <Text style={{ fontSize: 14, color: colors.ink, lineHeight: 20 }}>{u.body}</Text> : null}
            </View>
          ))}
        </Card>
      ) : null}

      {canComment || t.can_review || t.can_submit ? (
        <Card style={{ gap: 10 }}>
          <Field label={t.can_submit ? 'What did you do?' : t.can_review ? 'Note (required to send back)' : 'Progress note'} value={text} onChangeText={setText} multiline
            placeholder={t.can_submit ? 'e.g. Sent the FICA pack to the buyer and filed it on the deal' : ''} />
          {t.can_submit ? <Button title="Done — send for review" icon="checkmark" loading={busy === 'submit'} onPress={() => act('submit', '/respond')} /> : null}
          {t.can_review && t.status === 'submitted' ? (
            <View style={{ flexDirection: 'row', gap: 10 }}>
              <Button title="Happy — close" icon="checkmark-done" loading={busy === 'close'} onPress={() => act('close', '/close')} style={{ flex: 1.3 }} />
              <Button title="Send back" variant="secondary" loading={busy === 'back'} onPress={() => act('back', '/send-back', { needsText: 'Say what still needs to be done.' })} style={{ flex: 1 }} />
            </View>
          ) : null}
          {t.can_review && t.status === 'open' ? <Button title="Close now" variant="secondary" icon="checkmark-done" loading={busy === 'close'} onPress={() => act('close', '/close', { confirmText: 'Close this task before they reply?' })} /> : null}
          {canComment ? <Button title="Post update only" small variant="secondary" loading={busy === 'comment'} onPress={() => act('comment', '/updates', { needsText: 'Type an update first.' })} style={{ alignSelf: 'flex-start' }} /> : null}
        </Card>
      ) : null}

      {!t.delegated ? (
        <Button title={t.status === 'closed' ? 'Mark as not done' : 'Mark as done'} icon={t.status === 'closed' ? 'refresh' : 'checkmark'}
          loading={busy === 'toggle'} onPress={() => act('toggle', '/toggle')} />
      ) : null}
      {t.delegated && t.can_reopen ? <Button title="Reopen" variant="secondary" icon="refresh" loading={busy === 'reopen'} onPress={() => act('reopen', '/reopen')} /> : null}
      {isAdmin ? <Button title="Delete task" variant="danger" icon="trash-outline" small onPress={remove} style={{ alignSelf: 'flex-start' }} /> : null}
    </Screen>
  );
}
