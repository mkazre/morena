// Simple date + time picker without a native module: day chips for the next two weeks and time chips.
import { useMemo } from 'react';
import { ScrollView, View } from 'react-native';
import { Chip, Label } from './ui';

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];
const TIMES = ['07:00', '08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00'];

export function WhenPicker({ value, onChange, label = 'When' }: { value: Date | null; onChange: (d: Date | null) => void; label?: string }) {
  const days = useMemo(() => [...Array(14).keys()].map((i) => { const d = new Date(); d.setHours(0, 0, 0, 0); d.setDate(d.getDate() + i); return d; }), []);
  const sameDay = (a: Date, b: Date) => a.toDateString() === b.toDateString();
  const time = value ? String(value.getHours()).padStart(2, '0') + ':' + String(value.getMinutes()).padStart(2, '0') : null;
  const pickDay = (d: Date) => { const n = new Date(d); const [h, m] = (time ?? '09:00').split(':').map(Number); n.setHours(h, m, 0, 0); onChange(n); };
  const pickTime = (t: string) => { const n = new Date(value ?? days[1]); const [h, m] = t.split(':').map(Number); n.setHours(h, m, 0, 0); onChange(n); };

  return (
    <View style={{ gap: 8 }}>
      <Label>{label}</Label>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
        {days.map((d, i) => (
          <Chip key={i} label={i === 0 ? 'Today' : i === 1 ? 'Tomorrow' : `${DAYS[d.getDay()]} ${d.getDate()} ${MONTHS[d.getMonth()]}`}
            active={!!value && sameDay(value, d)} onPress={() => pickDay(d)} />
        ))}
      </ScrollView>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
        {TIMES.map((t) => <Chip key={t} label={t} active={time === t} onPress={() => pickTime(t)} />)}
      </ScrollView>
    </View>
  );
}
