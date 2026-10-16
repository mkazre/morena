// Policies & templates: company policies (Records Hub policy folders) and the latest version of every form / template.
// Tap to open or share (save to Files, open in a PDF viewer, send on WhatsApp).
import { Stack } from 'expo-router';
import { useEffect, useState } from 'react';
import { ActivityIndicator, TextInput, View } from 'react-native';
import { Card, Empty, H2, Icon, Loading, Muted, Row, Screen } from '../components/ui';
import { api, openFile } from '../lib/api';
import { notice } from '../lib/dialog';
import { date } from '../lib/format';
import { colors } from '../lib/theme';

type Doc = { id: number; name: string; folder: string; version: number; updated_at: string; download_url: string; type: string; description: string | null };
type Template = { id: number; name: string; used_for: string; version: number; updated_at: string; download_url: string; type?: string; group?: string; group_label?: string };
type Folder = { id: number; name: string; children: Folder[] };

export default function Policies() {
  const [docs, setDocs] = useState<Doc[] | null>(null);
  const [templates, setTemplates] = useState<Template[]>([]);
  const [q, setQ] = useState('');
  const [opening, setOpening] = useState<string | null>(null);

  const load = async () => {
    const [folders, tpl] = await Promise.all([
      api<{ data: Folder[] }>('/records/folders').catch(() => ({ data: [] as Folder[] })),
      api<{ data: Template[] }>('/document-templates').catch(() => ({ data: [] as Template[] })),
    ]);
    const wanted = /polic|procedure|forms|template|guide|manual/i;
    const ids: number[] = [];
    const walk = (f: Folder) => { if (wanted.test(f.name)) ids.push(f.id); else (f.children || []).forEach(walk); };
    folders.data.forEach(walk);
    const lists = await Promise.all(ids.map((id) => api<{ data: Doc[] }>('/records/documents?per_page=200&folder_id=' + id).catch(() => ({ data: [] as Doc[] }))));
    const seen = new Set<number>();
    setDocs(lists.flatMap((l) => l.data).filter((d) => !seen.has(d.id) && !!seen.add(d.id)).sort((a, b) => a.name.localeCompare(b.name)));
    setTemplates(tpl.data);
  };
  useEffect(() => { load(); }, []);

  const open = async (key: string, url: string, name: string) => {
    setOpening(key);
    try { await openFile(url, name); } catch (e: any) { notice('Could not open', e.message); } finally { setOpening(null); }
  };
  const t = q.trim().toLowerCase();
  const hit = (...v: (string | null | undefined)[]) => !t || v.some((x) => (x || '').toLowerCase().includes(t));
  // Policies uploaded under Documents → Policies (template group "policies") list with the Records Hub policy documents.
  const policyTpl: Doc[] = templates.filter((x) => x.group === 'policies').map((x) => ({ id: -x.id, name: x.name, folder: 'Policies', version: x.version, updated_at: x.updated_at,
    download_url: x.download_url, type: x.type || 'PDF', description: x.used_for }));
  const d = [...policyTpl, ...(docs ?? [])].filter((x) => hit(x.name, x.folder, x.description));
  const tp = templates.filter((x) => x.group !== 'policies').filter((x) => hit(x.name, x.used_for, x.group_label));
  const spinner = (key: string) => (opening === key ? <ActivityIndicator color={colors.maroon} /> : <Icon name="download-outline" size={20} />);

  return (
    <Screen onRefresh={load}>
      <Stack.Screen options={{ title: 'Policies & templates' }} />
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#fff', borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12 }}>
        <Icon name="search" size={18} color={colors.ash} />
        <TextInput value={q} onChangeText={setQ} placeholder="Search policies and forms" placeholderTextColor="#9a948e" style={{ flex: 1, paddingVertical: 10, fontSize: 15, color: colors.ink }} />
      </View>
      {docs === null ? <Loading /> : (
        <>
          <Card style={{ paddingVertical: 4 }}>
            <H2>Policies & procedures</H2>
            {d.length === 0 ? <Empty icon="document-text-outline" title="No policies yet" text="Admins add them under Documents → Policies on the web." />
              : d.map((x, i) => <Row key={x.id} last={i === d.length - 1} title={x.name} subtitle={x.folder + ' · v' + x.version + ' · ' + date(x.updated_at)}
                left={<Icon name="document-text-outline" />} right={spinner('d' + x.id)} onPress={() => open('d' + x.id, x.download_url, x.name + '.' + x.type.toLowerCase())} />)}
          </Card>
          <Card style={{ paddingVertical: 4 }}>
            <H2>Forms & templates</H2>
            {tp.length === 0 ? <Muted>No templates uploaded yet.</Muted>
              : tp.map((x, i) => <Row key={x.id} last={i === tp.length - 1} title={x.name} subtitle={(x.group_label ? x.group_label + ' · ' : '') + x.used_for + ' · v' + x.version + ' · ' + date(x.updated_at)}
                left={<Icon name="copy-outline" />} right={spinner('t' + x.id)} onPress={() => open('t' + x.id, x.download_url, x.name + '.' + (x.type || 'pdf').toLowerCase())} />)}
          </Card>
        </>
      )}
    </Screen>
  );
}
