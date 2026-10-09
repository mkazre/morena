// Display helpers (South African formats).
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];
const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

const toDate = (v?: string | null) => (v ? (/^\d{4}-\d{2}-\d{2}$/.test(v) ? new Date(v + 'T00:00:00') : new Date(v)) : null);
const startOfDay = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
const dayDiff = (d: Date) => Math.round((startOfDay(new Date()).getTime() - startOfDay(d).getTime()) / 86400000);
const hm = (d: Date) => String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');

/** "R 2,450,000" */
export const rand = (n?: number | null, decimals = 0) =>
  'R ' + Number(n ?? 0).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });

/** "R 2.45m" / "R 894k" */
export function randShort(n?: number | null) {
  const v = Number(n ?? 0);
  if (Math.abs(v) >= 1e6) return 'R ' + (v / 1e6).toFixed(Math.abs(v) >= 1e7 ? 1 : 2).replace(/\.?0+$/, '') + 'm';
  if (Math.abs(v) >= 1e3) return 'R ' + Math.round(v / 1e3) + 'k';
  return 'R ' + Math.round(v);
}

/** "9 Oct 2026" */
export function date(v?: string | null) {
  const d = toDate(v);
  return d ? `${d.getDate()} ${MONTHS[d.getMonth()]} ${d.getFullYear()}` : '—';
}

/** "Today", "Yesterday", "3 days ago", or a date. */
export function ago(v?: string | null) {
  const d = toDate(v);
  if (!d) return '—';
  const n = dayDiff(d);
  if (n <= 0) return 'Today';
  if (n === 1) return 'Yesterday';
  if (n < 7) return n + ' days ago';
  if (n < 30) return Math.floor(n / 7) + (n < 14 ? ' week ago' : ' weeks ago');
  return date(v);
}

/** Future-aware: "Today 09:00", "Tomorrow 10:30", "Fri 12 Oct 14:00". */
export function due(v?: string | null) {
  const d = toDate(v);
  if (!d) return '—';
  const n = dayDiff(d);
  if (n === 0) return 'Today ' + hm(d);
  if (n === -1) return 'Tomorrow ' + hm(d);
  if (n === 1) return 'Yesterday ' + hm(d);
  if (n < 0 && n > -7) return `${DAYS[d.getDay()]} ${d.getDate()} ${MONTHS[d.getMonth()]} ${hm(d)}`;
  return `${d.getDate()} ${MONTHS[d.getMonth()]} ${hm(d)}`;
}

export const greeting = () => { const h = new Date().getHours(); return h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening'; };

/** SA numbers → WhatsApp/tel formats. 082 123 4567 → 27821234567 */
export function waNumber(phone?: string | null) {
  let d = String(phone ?? '').replace(/\D/g, '');
  if (d.startsWith('00')) d = d.slice(2);
  if (d.startsWith('0') && d.length === 10) d = '27' + d.slice(1);
  return d.length >= 10 ? d : '';
}
export const waUrl = (phone?: string | null, text = '') => { const n = waNumber(phone); return n ? `https://wa.me/${n}${text ? '?text=' + encodeURIComponent(text) : ''}` : ''; };
export const telUrl = (phone?: string | null) => (phone ? 'tel:' + String(phone).replace(/[^\d+]/g, '') : '');

export const LEAD_STATUS: Record<string, { label: string; tone: Tone }> = {
  new: { label: 'New', tone: 'info' }, contacted: { label: 'Contacted', tone: 'warning' }, qualified: { label: 'Qualified', tone: 'brand' },
  converted: { label: 'Converted', tone: 'success' }, lost: { label: 'Lost', tone: 'neutral' },
};
export type Tone = 'neutral' | 'brand' | 'success' | 'warning' | 'danger' | 'info';
export const scoreTone = (s?: number | null): Tone => ((s ?? 0) >= 70 ? 'danger' : (s ?? 0) >= 40 ? 'warning' : 'info');
