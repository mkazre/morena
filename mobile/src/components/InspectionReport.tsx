// Read-only property condition report: details, every room with its ratings and photos, keys & meters,
// comments, the incoming-vs-outgoing comparison, acknowledgements and signatures.
import { Image, Text, View } from 'react-native';
import { date, rand } from '../lib/format';
import { CONDITION_TONE, type Inspection, type Item, type Template } from '../lib/inspections';
import { colors } from '../lib/theme';
import { MediaStrip } from './InspectionMedia';
import { Badge, Card, H2, Muted } from './ui';

export const condText = (tpl: Template, i: { condition: string | null; rating: number | null }) =>
  i.rating ? i.rating + ' / 5' : i.condition ? tpl.conditions.find((c) => c.value === i.condition)?.label ?? i.condition : 'Not rated';
export const condTone = (i: { condition: string | null; rating: number | null }) =>
  i.rating ? (i.rating <= 2 ? 'success' : i.rating === 3 ? 'warning' : 'danger') : i.condition ? CONDITION_TONE[i.condition] ?? 'neutral' : 'neutral';

const Line = ({ label, value }: { label: string; value?: string | number | null }) => (
  <View style={{ flexDirection: 'row', paddingVertical: 6, borderBottomWidth: 1, borderBottomColor: colors.lineSoft, gap: 12 }}>
    <Text style={{ width: 120, fontSize: 13, color: colors.ash }}>{label}</Text>
    <Text style={{ flex: 1, fontSize: 13.5, color: colors.ink, fontWeight: '500' }}>{value === null || value === undefined || value === '' ? '—' : String(value)}</Text>
  </View>
);

export function InspectionReport({ x, tpl }: { x: Inspection; tpl: Template }) {
  const cmp = x.comparison;
  const media = x.media || [];
  const sig = x.signatures || {};
  const signers = ([['agent', 'Landlord / agent'], ['tenant1', 'Tenant'], ['tenant2', 'Second tenant']] as const).filter(([r]) => sig[r] || r !== 'tenant2');
  return (
    <View style={{ gap: 12 }}>
      <Card>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 8 }}>
          <Text style={{ fontSize: 17, fontWeight: '800', color: colors.ink }}>{x.reference}</Text>
          <Badge label={x.type === 'incoming' ? 'Incoming' : 'Outgoing'} tone={x.type === 'incoming' ? 'info' : 'brand'} />
          <View style={{ marginLeft: 'auto' }}>
            <Badge label={x.status === 'completed' ? 'Completed ' + date(x.completed_at) : 'Draft'} tone={x.status === 'completed' ? 'success' : 'warning'} />
          </View>
        </View>
        <Line label="Property" value={x.property_address} />
        <Line label="Date & time" value={(x.inspection_date ? date(x.inspection_date) : '—') + (x.inspection_time ? ' · ' + x.inspection_time : '')} />
        <Line label="Tenant(s)" value={[x.tenant_name, x.tenant2_name].filter(Boolean).join(' & ')} />
        <Line label="Cellphone" value={x.cellphone} />
        <Line label="Telephone" value={x.telephone} />
        <Line label="Email" value={x.email} />
        <Line label="Landlord / agent" value={x.landlord_agent_name} />
        <Line label="Lease" value={x.lease_start ? date(x.lease_start) + ' – ' + (x.lease_end ? date(x.lease_end) : 'open') : null} />
        {cmp ? <Line label="Compared with" value={cmp.incoming_reference + ' (incoming)'} /> : null}
      </Card>

      {cmp ? (
        <Card style={{ borderColor: cmp.worse.length ? '#efd5d3' : colors.line }}>
          <H2>Changes since move-in</H2>
          {cmp.worse.length === 0 ? <Muted>Nothing is in a worse condition than at the incoming inspection.</Muted> : (
            <>
              {cmp.worse.map((w, i) => (
                <View key={i} style={{ paddingVertical: 7, borderBottomWidth: 1, borderBottomColor: colors.lineSoft }}>
                  <View style={{ flexDirection: 'row', gap: 8 }}>
                    <Text style={{ flex: 1, fontWeight: '600', color: colors.ink, fontSize: 13.5 }}>{w.room} · {w.item}</Text>
                    <Text style={{ fontWeight: '700', color: colors.danger, fontSize: 13.5 }}>{w.cost ? rand(w.cost, 2) : '—'}</Text>
                  </View>
                  <Muted>{(w.was || '—') + ' → ' + (w.now || '—') + (w.notes ? ' · ' + w.notes : '')}</Muted>
                </View>
              ))}
              <View style={{ flexDirection: 'row', paddingTop: 8 }}>
                <Text style={{ flex: 1, fontWeight: '700', color: colors.ink }}>Estimated repairs</Text>
                <Text style={{ fontWeight: '800', color: colors.danger }}>{rand(cmp.estimated_total, 2)}</Text>
              </View>
            </>
          )}
        </Card>
      ) : null}

      {(x.rooms || []).map((rm) => {
        const rmMedia = media.filter((m) => m.room_key === rm.key);
        return (
          <Card key={rm.key}>
            <H2>{rm.name}</H2>
            {rm.items.map((it: Item) => {
              const was = cmp?.items[rm.key + '|' + it.key];
              return (
                <View key={it.key} style={{ paddingVertical: 7, borderBottomWidth: 1, borderBottomColor: colors.lineSoft, gap: 3 }}>
                  <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                    <Text style={{ flex: 1, fontSize: 13.5, color: colors.ink }}>{it.label}</Text>
                    {was ? <Badge label={'In: ' + condText(tpl, was)} tone={condTone(was)} /> : null}
                    <Badge label={condText(tpl, it)} tone={condTone(it)} />
                  </View>
                  {it.notes ? <Muted>{it.notes}</Muted> : null}
                  {it.cost ? <Text style={{ fontSize: 12.5, color: colors.danger, fontWeight: '600' }}>Repair estimate {rand(it.cost, 2)}</Text> : null}
                </View>
              );
            })}
            {rmMedia.length ? <View style={{ marginTop: 10 }}><MediaStrip media={rmMedia} /></View> : null}
          </Card>
        );
      })}

      <Card>
        <H2>Keys & meters</H2>
        <Line label="Keys" value={x.keys_count} />
        <Line label="Remotes" value={x.remotes_count} />
        <Line label="Key notes" value={x.keys_notes} />
        {Object.entries(tpl.meters).map(([k, label]) => <Line key={k} label={label} value={x.meters?.[k]} />)}
        {media.some((m) => m.room_key === 'meters') ? <View style={{ marginTop: 10 }}><MediaStrip media={media.filter((m) => m.room_key === 'meters')} /></View> : null}
      </Card>

      <Card>
        <H2>Comments</H2>
        <Text style={{ fontSize: 13.5, color: colors.ink, lineHeight: 19 }}>{x.comments || '—'}</Text>
        <View style={{ marginTop: 10, gap: 6 }}>
          <Muted>{(x.ack_house_rules ? '☑ ' : '☐ ') + tpl.acknowledgements.ack_house_rules}</Muted>
          <Muted>{x.has_pets ? (x.ack_pet_vaccinations ? '☑ ' : '☐ ') + tpl.acknowledgements.ack_pet_vaccinations : 'No pets.'}</Muted>
        </View>
      </Card>

      <Card>
        <H2>Signatures</H2>
        <Muted style={{ marginBottom: 10 }}>{x.declaration}</Muted>
        <View style={{ gap: 12 }}>
          {signers.map(([role, title]) => (
            <View key={role} style={{ gap: 4 }}>
              <Text style={{ fontSize: 12.5, fontWeight: '700', color: colors.ash }}>{title}</Text>
              {sig[role] ? <Image source={{ uri: sig[role]!.url }} style={{ height: 80, width: '100%', backgroundColor: '#fff', borderRadius: 8, borderWidth: 1, borderColor: colors.lineSoft }} resizeMode="contain" /> : null}
              <Text style={{ fontSize: 13, color: colors.ink }}>{sig[role] ? sig[role]!.name + ' · ' + date(sig[role]!.at) + ' ' + new Date(sig[role]!.at).toTimeString().slice(0, 5) : 'Not signed'}</Text>
            </View>
          ))}
        </View>
      </Card>
    </View>
  );
}
