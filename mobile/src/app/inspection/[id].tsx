// Property condition report as a step form: details → rooms → each room → keys & meters → comments → signatures → review.
// Autosaves 1.5 s after a change and on every step change. Completed reports open as a read-only report.
import * as ImagePicker from 'expo-image-picker';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { Image, KeyboardAvoidingView, Linking, Platform, Pressable, ScrollView, Switch, Text, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { CaptureButtons, MediaStrip } from '../../components/InspectionMedia';
import { condText, condTone, InspectionReport } from '../../components/InspectionReport';
import { SignaturePad, type SignaturePadHandle } from '../../components/SignaturePad';
import { Badge, Button, Card, ErrorBox, Field, H2, Icon, Label, Loading, Muted } from '../../components/ui';
import { api, BASE_URL } from '../../lib/api';
import { confirm, notice } from '../../lib/dialog';
import { hasRole, useAuth } from '../../lib/auth';
import { date, rand } from '../../lib/format';
import { uploadAsset, type Inspection, type Item, type Media, type Room, type Template } from '../../lib/inspections';
import { colors } from '../../lib/theme';

type Fields = {
  inspection_date: string; inspection_time: string; tenant_name: string; tenant2_name: string; telephone: string; cellphone: string; email: string;
  property_address: string; landlord_agent_name: string; lease_start: string; lease_end: string; meters: Record<string, string>;
  keys_count: string; remotes_count: string; keys_notes: string; comments: string; has_pets: boolean; ack_house_rules: boolean; ack_pet_vaccinations: boolean;
};
type Step = { key: string; label: string };
type Role = 'agent' | 'tenant1' | 'tenant2';

const fieldsFrom = (x: Inspection): Fields => ({
  inspection_date: x.inspection_date ?? '', inspection_time: x.inspection_time ?? '', tenant_name: x.tenant_name ?? '', tenant2_name: x.tenant2_name ?? '',
  telephone: x.telephone ?? '', cellphone: x.cellphone ?? '', email: x.email ?? '', property_address: x.property_address ?? '',
  landlord_agent_name: x.landlord_agent_name ?? '', lease_start: x.lease_start ?? '', lease_end: x.lease_end ?? '', meters: { ...(x.meters || {}) },
  keys_count: x.keys_count === null || x.keys_count === undefined ? '' : String(x.keys_count), remotes_count: x.remotes_count === null || x.remotes_count === undefined ? '' : String(x.remotes_count),
  keys_notes: x.keys_notes ?? '', comments: x.comments ?? '', has_pets: !!x.has_pets, ack_house_rules: !!x.ack_house_rules, ack_pet_vaccinations: !!x.ack_pet_vaccinations,
});
const isDate = (v: string) => /^\d{4}-\d{2}-\d{2}$/.test(v);
const rated = (i: Item) => !!(i.condition || i.rating);

export default function InspectionScreen() {
  const isAdmin = hasRole(useAuth().session, ['admin']);
  const { id } = useLocalSearchParams<{ id: string }>();
  const insets = useSafeAreaInsets();
  const [tpl, setTpl] = useState<Template | null>(null);
  const [x, setX] = useState<Inspection | null>(null);
  const [f, setF] = useState<Fields | null>(null);
  const [rooms, setRooms] = useState<Room[]>([]);
  const [step, setStep] = useState(0);
  const [mode, setMode] = useState<'form' | 'report'>('form');
  const [error, setError] = useState<string | null>(null);
  const [saveState, setSaveState] = useState<'' | 'saving' | 'saved' | 'error'>('');
  const [upload, setUpload] = useState<{ label: string; p: number } | null>(null);
  const [busy, setBusy] = useState(false);
  const [drawing, setDrawing] = useState(false);
  const [redo, setRedo] = useState<Partial<Record<Role, boolean>>>({});
  const [sigNames, setSigNames] = useState<Partial<Record<Role, string>>>({});
  const pads = useRef<Partial<Record<Role, SignaturePadHandle | null>>>({});
  const scroll = useRef<ScrollView>(null);
  const dirty = useRef(false);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const latest = useRef<{ f: Fields | null; rooms: Room[] }>({ f: null, rooms: [] });
  latest.current = { f, rooms };

  const load = useCallback(async () => {
    try {
      const [t, ins] = await Promise.all([api<Template>('/inspections/template'), api<Inspection>('/inspections/' + id)]);
      setTpl(t); setX(ins); setF(fieldsFrom(ins)); setRooms(ins.rooms); setMode(ins.can_edit ? 'form' : 'report'); setError(null);
    } catch (e: any) {
      setError(e.message);
    }
  }, [id]);
  useEffect(() => { load(); }, [load]);

  // ---- saving ----
  // Saves run one after another (never two PUTs at once, so an older one can't land last) and always send the latest values.
  const inflight = useRef<Promise<boolean>>(Promise.resolve(true));
  const save = useCallback(() => {
    if (timer.current) { clearTimeout(timer.current); timer.current = null; }
    inflight.current = inflight.current.then(() => saveNow(), () => saveNow());
    return inflight.current;
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const saveNow = async () => {
    const { f: cur, rooms: rs } = latest.current;
    if (!dirty.current || !cur) return true;
    dirty.current = false;
    setSaveState('saving');
    const num = (v: string) => (v.trim() === '' ? null : Math.max(0, parseInt(v, 10) || 0));
    try {
      const res = await api<Inspection>('/inspections/' + id, {
        method: 'PUT',
        body: {
          ...cur, inspection_date: isDate(cur.inspection_date) ? cur.inspection_date : null, inspection_time: /^\d{2}:\d{2}$/.test(cur.inspection_time) ? cur.inspection_time : null,
          lease_start: isDate(cur.lease_start) ? cur.lease_start : null, lease_end: isDate(cur.lease_end) ? cur.lease_end : null,
          email: cur.email.trim() || null, keys_count: num(cur.keys_count), remotes_count: num(cur.remotes_count), rooms: rs,
        },
      });
      setX((old) => ({ ...res, media: old?.media ?? res.media }));
      setSaveState('saved');
      return true;
    } catch (e: any) {
      dirty.current = true;
      setSaveState('error');
      if (e.status === 423) { notice('This report is locked', 'It was completed on another device.'); load(); }
      else if (e.status === 422) notice('Please check', e.message);
      return false;
    }
  };

  const touch = (patch: { f?: Fields; rooms?: Room[] }) => {
    if (patch.f) { setF(patch.f); latest.current.f = patch.f; }
    if (patch.rooms) { setRooms(patch.rooms); latest.current.rooms = patch.rooms; }
    dirty.current = true;
    setSaveState('');
    if (timer.current) clearTimeout(timer.current);
    timer.current = setTimeout(save, 1500);
  };
  const setField = <K extends keyof Fields>(k: K, v: Fields[K]) => f && touch({ f: { ...f, [k]: v } });
  useEffect(() => () => { if (dirty.current) save(); }, [save]); // save when leaving the screen

  if (error) return <View style={{ padding: 16 }}><ErrorBox message={error} onRetry={load} /></View>;
  if (!x || !tpl || !f) return <Loading />;

  // ---- steps ----
  const steps: Step[] = [
    { key: 'details', label: 'Details' }, { key: 'rooms', label: 'Rooms' },
    ...rooms.map((r) => ({ key: 'room:' + r.key, label: r.name + (r.items.every(rated) ? ' ✓' : '') })),
    { key: 'keys', label: 'Keys & meters' }, { key: 'comments', label: 'Comments' }, { key: 'sign', label: 'Signatures' }, { key: 'review', label: 'Review' },
  ];
  const at = Math.min(step, steps.length - 1);
  const cur = steps[at];
  const room = cur.key.startsWith('room:') ? rooms.find((r) => 'room:' + r.key === cur.key) : undefined;
  const go = (n: number) => {
    save();
    setStep(Math.max(0, Math.min(steps.length - 1, n)));
    scroll.current?.scrollTo({ y: 0, animated: false });
  };
  const totals = rooms.reduce((a, r) => ({ d: a.d + r.items.filter(rated).length, t: a.t + r.items.length }), { d: 0, t: 0 });
  const pct = totals.t ? Math.round((totals.d / totals.t) * 100) : 0;
  const media = x.media || [];
  const isRatingItem = (it: Item) => !!tpl.room_types.flatMap((t) => t.items).find((t) => t.key === it.key && t.rating);
  const cmp = x.comparison;

  // ---- rooms ----
  const setItem = (roomKey: string, itemKey: string, patch: Partial<Item>) =>
    touch({ rooms: rooms.map((r) => (r.key !== roomKey ? r : { ...r, items: r.items.map((i) => (i.key === itemKey ? { ...i, ...patch } : i)) })) });
  const allGood = (roomKey: string) =>
    touch({ rooms: rooms.map((r) => (r.key !== roomKey ? r : { ...r, items: r.items.map((i) => (rated(i) ? i : isRatingItem(i) ? { ...i, rating: 1 } : { ...i, condition: 'good' })) })) });
  const addRoom = (type: string) => {
    const t = tpl.room_types.find((y) => y.type === type)!;
    let n = 1;
    while (rooms.some((r) => r.key === (t.repeatable ? type + '-' + n : type))) n++;
    const key = t.repeatable ? type + '-' + n : type;
    touch({ rooms: [...rooms, { key, type, name: t.repeatable ? t.label + ' ' + n : t.label, items: t.items.map((i) => ({ key: i.key, label: i.label, condition: null, rating: null, notes: null, cost: null })) }] });
  };
  const removeRoom = async (r: Room) => {
    if (await confirm('Remove ' + r.name + '?', 'Its ratings and notes will be removed from this report.', 'Remove', true)) touch({ rooms: rooms.filter((y) => y.key !== r.key) });
  };

  // ---- photos & videos ----
  const capture = (meta: { room_key?: string; item_key?: string; caption?: string }) => async (source: 'photo' | 'video' | 'gallery') => {
    try {
      let res: ImagePicker.ImagePickerResult;
      if (source === 'gallery') {
        res = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images', 'videos'], allowsMultipleSelection: true, selectionLimit: 10, quality: 0.6, exif: false });
      } else {
        const perm = await ImagePicker.requestCameraPermissionsAsync();
        if (!perm.granted) { notice('Camera access needed', 'Allow camera access in your phone settings to take photos and videos for inspections.'); return; }
        res = await ImagePicker.launchCameraAsync(source === 'photo'
          ? { mediaTypes: ['images'], quality: 0.6, exif: false }
          : { mediaTypes: ['videos'], videoMaxDuration: 120, videoQuality: ImagePicker.UIImagePickerControllerQualityType.Medium });
      }
      if (res.canceled || !res.assets?.length) return;
      const added: Media[] = [];
      for (const [n, a] of res.assets.entries()) {
        const limit = (a.type === 'video' ? tpl.upload.max_video_mb : tpl.upload.max_photo_mb) * 1024 * 1024;
        if (a.fileSize && a.fileSize > limit) { notice('Too big', `${a.type === 'video' ? 'Videos' : 'Photos'} can be up to ${limit / 1048576} MB. Try a shorter video.`); continue; }
        const label = (a.type === 'video' ? 'Uploading video' : 'Uploading photo') + (res.assets.length > 1 ? ` ${n + 1} of ${res.assets.length}` : '');
        setUpload({ label, p: 0 });
        added.push(await uploadAsset(x.id, a, meta, tpl.upload.chunk_bytes, (p) => setUpload({ label, p })));
      }
      if (added.length) setX((old) => (old ? { ...old, media: [...(old.media || []), ...added] } : old));
    } catch (e: any) {
      notice('Upload failed', e.message);
    } finally {
      setUpload(null);
    }
  };
  const deleteMedia = async (m: Media) => {
    if (!(await confirm('Delete this ' + m.kind + '?', '', 'Delete', true))) return;
    try {
      await api('/inspections/' + x.id + '/media/' + m.id, { method: 'DELETE' });
      setX((old) => (old ? { ...old, media: old.media.filter((y) => y.id !== m.id) } : old));
    } catch (e: any) { notice('Could not delete', e.message); }
  };

  // ---- signatures ----
  const sig = x.signatures || {};
  const signers: [Role, string][] = [['agent', 'Landlord / agent'], ['tenant1', 'Tenant'], ...(f.tenant2_name || sig.tenant2 ? [['tenant2', 'Second tenant'] as [Role, string]] : [])];
  const sigName = (role: Role) => sigNames[role] ?? sig[role]?.name ?? (role === 'agent' ? f.landlord_agent_name : role === 'tenant1' ? f.tenant_name : f.tenant2_name) ?? '';
  const saveSignature = async (role: Role) => {
    const pad = pads.current[role];
    const name = sigName(role).trim();
    if (!name) { notice('Name needed', 'Type the name of the person signing.'); return; }
    if (!pad || pad.isEmpty()) { notice('Signature needed', 'Sign in the box with your finger first.'); return; }
    setBusy(true);
    try {
      await save();
      const image = await pad.toPng();
      const res = await api<Inspection>('/inspections/' + x.id + '/sign', { method: 'POST', body: { role, name, image } });
      setX((old) => ({ ...res, media: old?.media ?? res.media }));
      setRedo((r) => ({ ...r, [role]: false }));
    } catch (e: any) { notice('Could not save the signature', e.message); }
    finally { setBusy(false); }
  };

  // ---- complete / reopen ----
  const complete = async () => {
    if (!(await confirm('Complete this report?', 'It will be locked. Only an administrator can reopen it.', 'Complete'))) return;
    setBusy(true);
    try {
      if (!(await save())) return;
      const res = await api<Inspection>('/inspections/' + x.id + '/complete', { method: 'POST' });
      setX(res); setMode('report');
      notice('Report completed', x.type === 'incoming' ? 'When the tenant moves out, start the outgoing inspection from this report.' : 'The outgoing report is saved with the comparison.');
    } catch (e: any) { notice('Not ready yet', e.message); load(); }
    finally { setBusy(false); }
  };
  const reopen = async () => {
    if (!(await confirm('Reopen this report?', 'It can then be edited again and must be completed again.', 'Reopen'))) return;
    try { const res = await api<Inspection>('/inspections/' + x.id + '/reopen', { method: 'POST' }); setX(res); setF(fieldsFrom(res)); setRooms(res.rooms); setMode('form'); }
    catch (e: any) { notice('Could not reopen', e.message); }
  };
  const startOutgoing = async () => {
    setBusy(true);
    try { const res = await api<{ id: number }>('/inspections', { method: 'POST', body: { type: 'outgoing', incoming_id: x.id } }); router.replace(`/inspection/${res.id}`); }
    catch (e: any) { notice('Could not start', e.message); }
    finally { setBusy(false); }
  };
  const removeReport = async () => {
    if (!(await confirm('Delete ' + x.reference + '?', 'With its photos, videos and signatures. ' + 'It goes to the Archive — an administrator can restore it.', 'Delete', true))) return;
    try { await api('/inspections/' + x.id, { method: 'DELETE' }); router.back(); }
    catch (e: any) { notice('Not deleted', e.message); }
  };
  const openWeb = () => Linking.openURL(BASE_URL.replace(/\/$/, '') + '/inspections/Inspection.html?id=' + x.id);

  const title = x.reference;
  const savedLabel = upload ? '' : saveState === 'saving' ? 'Saving…' : saveState === 'saved' ? 'Saved' : saveState === 'error' ? 'Not saved' : '';

  // ---- read-only report ----
  if (mode === 'report') {
    return (
      <ScrollView style={{ flex: 1, backgroundColor: colors.cream }} contentContainerStyle={{ padding: 16, paddingBottom: 32 + insets.bottom, gap: 12 }}>
        <Stack.Screen options={{ title, headerRight: () => null }} />
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
          {x.can_edit ? <Button small title="Back to editing" icon="create-outline" onPress={() => setMode('form')} /> : null}
          {x.can_reopen ? <Button small variant="secondary" title="Reopen" icon="lock-open-outline" onPress={reopen} /> : null}
          {x.type === 'incoming' && x.status === 'completed' ? <Button small variant="secondary" title="Start outgoing" icon="exit-outline" loading={busy} onPress={startOutgoing} /> : null}
          <Button small variant="secondary" title="Print / PDF on web" icon="print-outline" onPress={openWeb} />
          {isAdmin ? <Button small variant="danger" title="Delete" icon="trash-outline" onPress={removeReport} /> : null}
        </View>
        <InspectionReport x={x} tpl={tpl} />
      </ScrollView>
    );
  }

  // ---- step form ----
  const chip = (label: string, on: boolean, onPress: () => void, tone?: string) => (
    <Pressable key={label} onPress={onPress} style={{ paddingHorizontal: 11, paddingVertical: 7, borderRadius: 999, borderWidth: 1,
      borderColor: on ? (tone ?? colors.maroon) : colors.line, backgroundColor: on ? (tone ?? colors.maroon) : '#fff' }}>
      <Text style={{ fontSize: 12.5, fontWeight: '700', color: on ? '#fff' : colors.ash }}>{label}</Text>
    </Pressable>
  );
  const toneColor: Record<string, string> = { good: colors.success, fair: colors.warning, poor: colors.danger, damaged: colors.danger, na: colors.ash };
  const toggle = (label: string, value: boolean, onChange: (v: boolean) => void) => (
    <Pressable onPress={() => onChange(!value)} style={{ flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 6 }}>
      <Switch value={value} onValueChange={onChange} trackColor={{ true: colors.maroon, false: '#d6d1cc' }} thumbColor="#fff" />
      <Text style={{ flex: 1, fontSize: 13.5, color: colors.ink, lineHeight: 19 }}>{label}</Text>
    </Pressable>
  );

  return (
    <KeyboardAvoidingView style={{ flex: 1, backgroundColor: colors.cream }} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={90}>
      <Stack.Screen options={{ title, headerRight: () => (
        <Pressable onPress={() => { save(); setMode('report'); }} hitSlop={8} style={{ flexDirection: 'row', alignItems: 'center', gap: 4 }}>
          <Icon name="document-text-outline" size={18} /><Text style={{ color: colors.maroon, fontWeight: '700' }}>Preview</Text>
        </Pressable>
      ) }} />

      {/* progress + step pills */}
      <View style={{ backgroundColor: colors.paper, borderBottomWidth: 1, borderBottomColor: colors.line, paddingTop: 8 }}>
        <View style={{ flexDirection: 'row', alignItems: 'center', paddingHorizontal: 16, gap: 8 }}>
          <Badge label={x.type === 'incoming' ? 'Incoming' : 'Outgoing'} tone={x.type === 'incoming' ? 'info' : 'brand'} />
          <Text style={{ flex: 1, fontSize: 12, color: colors.ash }} numberOfLines={1}>{totals.d} of {totals.t} items rated</Text>
          <Text style={{ fontSize: 12, fontWeight: '600', color: saveState === 'error' ? colors.danger : colors.ash }}>{savedLabel}</Text>
        </View>
        <View style={{ height: 4, marginHorizontal: 16, marginTop: 6, borderRadius: 2, backgroundColor: colors.lineSoft, overflow: 'hidden' }}>
          <View style={{ width: `${pct}%`, height: '100%', backgroundColor: pct === 100 ? colors.success : colors.maroon }} />
        </View>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ paddingHorizontal: 12, paddingVertical: 8, gap: 6 }}>
          {steps.map((s, i) => (
            <Pressable key={s.key} onPress={() => go(i)} style={{ paddingHorizontal: 10, paddingVertical: 6, borderRadius: 999, backgroundColor: i === at ? colors.maroon : colors.lineSoft }}>
              <Text style={{ fontSize: 12, fontWeight: '700', color: i === at ? '#fff' : colors.ash }}>{i + 1}. {s.label}</Text>
            </Pressable>
          ))}
        </ScrollView>
      </View>

      {upload ? (
        <View style={{ backgroundColor: colors.infoBg, paddingHorizontal: 16, paddingVertical: 8, gap: 4 }}>
          <Text style={{ fontSize: 12.5, fontWeight: '600', color: colors.info }}>{upload.label}… {Math.round(upload.p * 100)}%</Text>
          <View style={{ height: 3, backgroundColor: '#d9ddf5', borderRadius: 2 }}><View style={{ width: `${Math.max(4, upload.p * 100)}%`, height: '100%', backgroundColor: colors.info, borderRadius: 2 }} /></View>
        </View>
      ) : null}

      <ScrollView ref={scroll} scrollEnabled={!drawing} style={{ flex: 1 }} contentContainerStyle={{ padding: 16, paddingBottom: 24, gap: 12 }} keyboardShouldPersistTaps="handled">
        {cur.key === 'details' ? (
          <Card style={{ gap: 12 }}>
            <H2>Inspection details</H2>
            <Field label="Property address" value={f.property_address} onChangeText={(v) => setField('property_address', v)} placeholder="Unit, complex, street, suburb" />
            <View style={{ flexDirection: 'row', gap: 10 }}>
              <View style={{ flex: 1 }}><Field label="Date (YYYY-MM-DD)" value={f.inspection_date} onChangeText={(v) => setField('inspection_date', v)} placeholder="2026-10-09" /></View>
              <View style={{ width: 110 }}><Field label="Time" value={f.inspection_time} onChangeText={(v) => setField('inspection_time', v)} placeholder="09:00" /></View>
            </View>
            <Field label="Tenant name" value={f.tenant_name} onChangeText={(v) => setField('tenant_name', v)} autoCapitalize="words" />
            <Field label="Second tenant (optional)" value={f.tenant2_name} onChangeText={(v) => setField('tenant2_name', v)} autoCapitalize="words" />
            <View style={{ flexDirection: 'row', gap: 10 }}>
              <View style={{ flex: 1 }}><Field label="Cellphone" value={f.cellphone} onChangeText={(v) => setField('cellphone', v)} keyboardType="phone-pad" /></View>
              <View style={{ flex: 1 }}><Field label="Telephone" value={f.telephone} onChangeText={(v) => setField('telephone', v)} keyboardType="phone-pad" /></View>
            </View>
            <Field label="Email" value={f.email} onChangeText={(v) => setField('email', v)} keyboardType="email-address" autoCapitalize="none" />
            <Field label="Landlord / agent" value={f.landlord_agent_name} onChangeText={(v) => setField('landlord_agent_name', v)} autoCapitalize="words" />
            <View style={{ flexDirection: 'row', gap: 10 }}>
              <View style={{ flex: 1 }}><Field label="Lease start" value={f.lease_start} onChangeText={(v) => setField('lease_start', v)} placeholder="YYYY-MM-DD" /></View>
              <View style={{ flex: 1 }}><Field label="Lease end" value={f.lease_end} onChangeText={(v) => setField('lease_end', v)} placeholder="YYYY-MM-DD" /></View>
            </View>
            {toggle('The tenant has pets', f.has_pets, (v) => setField('has_pets', v))}
            {cmp ? <Muted>Started from incoming report {cmp.incoming_reference}. Each item shows what it was at move-in.</Muted> : null}
          </Card>
        ) : null}

        {cur.key === 'rooms' ? (
          <>
            <Card style={{ gap: 10 }}>
              <H2>Rooms in this property</H2>
              <Muted>Rename rooms to match the property (e.g. "Main bedroom") and remove the ones it doesn't have.</Muted>
              {rooms.map((r) => (
                <View key={r.key} style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                  <TextInput value={r.name} onChangeText={(v) => touch({ rooms: rooms.map((y) => (y.key === r.key ? { ...y, name: v } : y)) })}
                    style={{ flex: 1, borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12, paddingVertical: 10, fontSize: 14.5, color: colors.ink, backgroundColor: '#fff' }} />
                  <Text style={{ fontSize: 12, color: colors.ash, width: 52 }}>{r.items.length} items</Text>
                  {rooms.length > 1 ? (
                    <Pressable onPress={() => removeRoom(r)} hitSlop={8} accessibilityLabel={'Remove ' + r.name}><Icon name="trash-outline" size={19} color={colors.danger} /></Pressable>
                  ) : null}
                </View>
              ))}
            </Card>
            <Card style={{ gap: 10 }}>
              <H2>Add a room</H2>
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
                {tpl.room_types.filter((t) => t.repeatable || !rooms.some((r) => r.type === t.type)).map((t) => (
                  <Pressable key={t.type} onPress={() => addRoom(t.type)} style={{ flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 11, paddingVertical: 7, borderRadius: 999, borderWidth: 1, borderColor: colors.line, backgroundColor: '#fff' }}>
                    <Icon name="add" size={15} /><Text style={{ fontSize: 12.5, fontWeight: '600', color: colors.ink }}>{t.label}</Text>
                  </Pressable>
                ))}
              </View>
            </Card>
          </>
        ) : null}

        {room ? (
          <>
            <Card style={{ gap: 10 }}>
              <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                <Text style={{ flex: 1, fontSize: 17, fontWeight: '800', color: colors.ink }}>{room.name}</Text>
                <Button small variant="secondary" title="Rest all good" icon="checkmark-done" onPress={() => allGood(room.key)} />
              </View>
              <Muted>Rate every item. Add a note and photos for anything that isn't perfect.</Muted>
              <Label>Photos of the whole room</Label>
              <CaptureButtons busy={!!upload} onCapture={capture({ room_key: room.key })} />
              <MediaStrip media={media.filter((m) => m.room_key === room.key && !m.item_key)} onDelete={deleteMedia} />
            </Card>
            {room.items.map((it) => {
              const rating = isRatingItem(it);
              const was = cmp?.items[room.key + '|' + it.key];
              const itemMedia = media.filter((m) => m.room_key === room.key && m.item_key === it.key);
              const showDetail = !!(it.notes || it.cost || itemMedia.length || (it.condition && it.condition !== 'good' && it.condition !== 'na') || (it.rating && it.rating > 2) || was?.worse);
              return (
                <ItemCard key={it.key} label={it.label + (rating ? ' (1 = good, 5 = bad)' : '')} done={rated(it)} worse={!!was?.worse}
                  incoming={was ? <Badge label={'Move-in: ' + condText(tpl, was) + (was.notes ? ' · ' + was.notes : '')} tone={condTone(was)} /> : null}
                  open={showDetail}>
                  {{
                    choices: (
                      <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6 }}>
                        {rating
                          ? [1, 2, 3, 4, 5].map((n) => chip(String(n), it.rating === n, () => setItem(room.key, it.key, { rating: it.rating === n ? null : n }), n <= 2 ? colors.success : n === 3 ? colors.warning : colors.danger))
                          : tpl.conditions.map((c) => chip(c.label, it.condition === c.value, () => setItem(room.key, it.key, { condition: it.condition === c.value ? null : c.value }), toneColor[c.value]))}
                      </View>
                    ),
                    detail: (
                      <View style={{ gap: 8 }}>
                        <TextInput value={it.notes ?? ''} onChangeText={(v) => setItem(room.key, it.key, { notes: v })} placeholder="Notes (marks, chips, stains, not working…)" placeholderTextColor="#9a948e" multiline
                          style={{ borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 12, paddingVertical: 9, fontSize: 14, color: colors.ink, backgroundColor: '#fff', minHeight: 44, textAlignVertical: 'top' }} />
                        {cmp && (was?.worse || it.cost) ? (
                          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                            <Text style={{ fontSize: 12.5, color: colors.ash }}>Repair estimate R</Text>
                            <TextInput value={it.cost === null || it.cost === undefined ? '' : String(it.cost)} keyboardType="decimal-pad" placeholder="0"
                              onChangeText={(v) => setItem(room.key, it.key, { cost: v.trim() === '' ? null : Number(v.replace(',', '.')) || 0 })}
                              style={{ width: 110, borderWidth: 1, borderColor: colors.line, borderRadius: 8, paddingHorizontal: 10, paddingVertical: 7, fontSize: 14, color: colors.ink, backgroundColor: '#fff' }} />
                          </View>
                        ) : null}
                        <CaptureButtons busy={!!upload} onCapture={capture({ room_key: room.key, item_key: it.key, caption: room.name + ' · ' + it.label })} />
                        <MediaStrip media={itemMedia} onDelete={deleteMedia} size={64} />
                      </View>
                    ),
                  }}
                </ItemCard>
              );
            })}
          </>
        ) : null}

        {cur.key === 'keys' ? (
          <>
            <Card style={{ gap: 12 }}>
              <H2>Keys & remotes handed over</H2>
              <View style={{ flexDirection: 'row', gap: 10 }}>
                <View style={{ flex: 1 }}><Field label="Number of keys" value={f.keys_count} onChangeText={(v) => setField('keys_count', v.replace(/\D/g, ''))} keyboardType="number-pad" /></View>
                <View style={{ flex: 1 }}><Field label="Number of remotes" value={f.remotes_count} onChangeText={(v) => setField('remotes_count', v.replace(/\D/g, ''))} keyboardType="number-pad" /></View>
              </View>
              <Field label="Key notes" value={f.keys_notes} onChangeText={(v) => setField('keys_notes', v)} placeholder="e.g. 2 front door, 1 security gate, 1 postbox" multiline />
            </Card>
            <Card style={{ gap: 12 }}>
              <H2>Meter readings</H2>
              {Object.entries(tpl.meters).map(([k, label]) => (
                <Field key={k} label={label} value={f.meters[k] ?? ''} onChangeText={(v) => setField('meters', { ...f.meters, [k]: v })} keyboardType="decimal-pad" />
              ))}
              <Label>Photo of each meter (proof of the reading)</Label>
              <CaptureButtons busy={!!upload} onCapture={capture({ room_key: 'meters', caption: 'Meter reading' })} />
              <MediaStrip media={media.filter((m) => m.room_key === 'meters')} onDelete={deleteMedia} />
            </Card>
          </>
        ) : null}

        {cur.key === 'comments' ? (
          <Card style={{ gap: 12 }}>
            <H2>Comments & acknowledgements</H2>
            <Field label="General comments" value={f.comments} onChangeText={(v) => setField('comments', v)} placeholder="Anything else the landlord and tenant agreed on" multiline />
            {toggle(tpl.acknowledgements.ack_house_rules, f.ack_house_rules, (v) => setField('ack_house_rules', v))}
            {f.has_pets ? toggle(tpl.acknowledgements.ack_pet_vaccinations, f.ack_pet_vaccinations, (v) => setField('ack_pet_vaccinations', v)) : <Muted>No pets — turn on "The tenant has pets" under Details if there are.</Muted>}
          </Card>
        ) : null}

        {cur.key === 'sign' ? (
          <>
            <Card><Muted>{x.declaration}</Muted></Card>
            {signers.map(([role, label]) => {
              const signed = !!sig[role] && !redo[role];
              return (
                <Card key={role} style={{ gap: 8 }}>
                  <View style={{ flexDirection: 'row', alignItems: 'center' }}>
                    <Text style={{ flex: 1, fontSize: 15, fontWeight: '700', color: colors.ink }}>{label}</Text>
                    {signed ? <Badge label={'Signed ' + date(sig[role]!.at)} tone="success" /> : null}
                  </View>
                  {signed ? (
                    <>
                      <SignedImage url={sig[role]!.url} />
                      <Text style={{ fontSize: 13, color: colors.ink }}>{sig[role]!.name}</Text>
                      <Button small variant="secondary" title="Sign again" icon="refresh" onPress={() => setRedo((r) => ({ ...r, [role]: true }))} style={{ alignSelf: 'flex-start' }} />
                    </>
                  ) : (
                    <>
                      <Field label="Full name" value={sigName(role)} onChangeText={(v) => setSigNames((s) => ({ ...s, [role]: v }))} autoCapitalize="words" />
                      <Label>Sign with your finger</Label>
                      <SignaturePad ref={(h) => { pads.current[role] = h; }} onDrawStart={() => setDrawing(true)} onDrawEnd={() => setDrawing(false)} />
                      <View style={{ flexDirection: 'row', gap: 8 }}>
                        <Button small variant="secondary" title="Clear" onPress={() => pads.current[role]?.clear()} />
                        <Button small title="Save signature" icon="checkmark" loading={busy} onPress={() => saveSignature(role)} />
                      </View>
                    </>
                  )}
                </Card>
              );
            })}
          </>
        ) : null}

        {cur.key === 'review' ? (
          <>
            <Card style={{ gap: 8, borderColor: x.missing.length ? '#f0dfbf' : '#cfe5d8', backgroundColor: x.missing.length ? colors.warningBg : colors.successBg }}>
              <H2>{x.missing.length ? 'Still to do' : 'Ready to complete'}</H2>
              {x.missing.length
                ? x.missing.map((m) => <View key={m} style={{ flexDirection: 'row', gap: 8 }}><Icon name="alert-circle-outline" size={17} color={colors.warning} /><Text style={{ flex: 1, fontSize: 13.5, color: colors.ink }}>{m}</Text></View>)
                : <Muted>Everything required is filled in and signed.</Muted>}
            </Card>
            {cmp ? (
              <Card style={{ gap: 6 }}>
                <H2>Worse than at move-in</H2>
                {cmp.worse.length === 0 ? <Muted>Nothing has got worse.</Muted> : cmp.worse.map((w, i) => (
                  <View key={i} style={{ flexDirection: 'row', gap: 8, paddingVertical: 4 }}>
                    <Text style={{ flex: 1, fontSize: 13.5, color: colors.ink }}>{w.room} · {w.item} <Text style={{ color: colors.ash }}>({(w.was || '—') + ' → ' + (w.now || '—')})</Text></Text>
                    <Text style={{ fontWeight: '700', color: colors.danger }}>{w.cost ? rand(w.cost, 2) : '—'}</Text>
                  </View>
                ))}
                {cmp.worse.length ? <Text style={{ fontWeight: '800', color: colors.ink, marginTop: 4 }}>Estimated repairs: {rand(cmp.estimated_total, 2)}</Text> : null}
              </Card>
            ) : null}
            <Card style={{ gap: 4 }}>
              <H2>Summary</H2>
              <Muted>{totals.d} of {totals.t} items rated in {rooms.length} rooms · {media.filter((m) => m.kind === 'photo').length} photos · {media.filter((m) => m.kind === 'video').length} videos</Muted>
              <Muted>{signers.filter(([r]) => sig[r]).length} of {signers.length} signatures</Muted>
            </Card>
            <Button title="Complete & lock report" icon="lock-closed-outline" disabled={x.missing.length > 0} loading={busy} onPress={complete} />
            <Button title="Preview the report" variant="secondary" icon="document-text-outline" onPress={() => { save(); setMode('report'); }} />
          </>
        ) : null}
      </ScrollView>

      {/* prev / next */}
      <View style={{ flexDirection: 'row', gap: 10, paddingHorizontal: 16, paddingTop: 10, paddingBottom: 10 + insets.bottom, backgroundColor: colors.paper, borderTopWidth: 1, borderTopColor: colors.line }}>
        <Button title="Back" variant="secondary" icon="arrow-back" disabled={at === 0} onPress={() => go(at - 1)} style={{ flex: 1 }} />
        {at < steps.length - 1
          ? <Button title={at === steps.length - 2 ? 'Review' : 'Next'} icon="arrow-forward" onPress={() => go(at + 1)} style={{ flex: 1.4 }} />
          : <Button title="Complete" icon="lock-closed-outline" disabled={x.missing.length > 0} loading={busy} onPress={complete} style={{ flex: 1.4 }} />}
      </View>
    </KeyboardAvoidingView>
  );
}

/** One checklist item: condition chips always visible; notes/cost/photos fold out (open by default when something is wrong). */
function ItemCard({ label, done, worse, incoming, open, children }: { label: string; done: boolean; worse: boolean; incoming: ReactNode; open: boolean; children: { choices: ReactNode; detail: ReactNode } }) {
  const [expanded, setExpanded] = useState(open);
  const show = expanded || open;
  return (
    <View style={{ backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: worse ? '#efd5d3' : colors.line, padding: 12, gap: 8 }}>
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
        <Icon name={done ? 'checkmark-circle' : 'ellipse-outline'} size={18} color={done ? colors.success : '#c4bfba'} />
        <Text style={{ flex: 1, fontSize: 14.5, fontWeight: '600', color: colors.ink }}>{label}</Text>
        {worse ? <Badge label="Worse" tone="danger" /> : null}
      </View>
      {incoming}
      {children.choices}
      {show ? children.detail : (
        <Pressable onPress={() => setExpanded(true)} hitSlop={6} style={{ flexDirection: 'row', alignItems: 'center', gap: 4, alignSelf: 'flex-start' }}>
          <Icon name="add-circle-outline" size={16} /><Text style={{ fontSize: 12.5, fontWeight: '600', color: colors.maroon }}>Note, photo or video</Text>
        </Pressable>
      )}
    </View>
  );
}

function SignedImage({ url }: { url: string }) {
  return <Image source={{ uri: url }} style={{ height: 90, width: '100%', borderRadius: 8, borderWidth: 1, borderColor: colors.lineSoft, backgroundColor: '#fff' }} resizeMode="contain" />;
}
