// Small UI kit in the Morena brand: cards, buttons, inputs, badges, list rows, empty/error states.
import Ionicons from '@expo/vector-icons/Ionicons';
import type { ComponentProps, ReactNode } from 'react';
import { ActivityIndicator, Pressable, RefreshControl, ScrollView, StyleSheet, Text, TextInput, View, type StyleProp, type TextInputProps, type ViewStyle } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import type { Tone } from '../lib/format';
import { colors, radius } from '../lib/theme';

export type IconName = ComponentProps<typeof Ionicons>['name'];
export const Icon = ({ name, size = 20, color = colors.maroon }: { name: IconName; size?: number; color?: string }) => <Ionicons name={name} size={size} color={color} />;

/** Scrollable page with pull-to-refresh and safe-area padding at the bottom. */
export function Screen({ children, refreshing, onRefresh, padded = true }: { children: ReactNode; refreshing?: boolean; onRefresh?: () => void; padded?: boolean }) {
  const insets = useSafeAreaInsets();
  return (
    <ScrollView
      style={{ flex: 1, backgroundColor: colors.cream }}
      contentContainerStyle={{ padding: padded ? 16 : 0, paddingBottom: 32 + insets.bottom, gap: 12 }}
      keyboardShouldPersistTaps="handled"
      refreshControl={onRefresh ? <RefreshControl refreshing={!!refreshing} onRefresh={onRefresh} tintColor={colors.maroon} colors={[colors.maroon]} /> : undefined}
    >
      {children}
    </ScrollView>
  );
}

export function Card({ children, style, onPress }: { children: ReactNode; style?: StyleProp<ViewStyle>; onPress?: () => void }) {
  if (onPress) {
    return <Pressable onPress={onPress} style={({ pressed }) => [s.card, style, pressed && { opacity: 0.85 }]}>{children}</Pressable>;
  }
  return <View style={[s.card, style]}>{children}</View>;
}

export const H1 = ({ children }: { children: ReactNode }) => <Text style={s.h1}>{children}</Text>;
export const H2 = ({ children, right }: { children: ReactNode; right?: ReactNode }) => (
  <View style={s.h2Row}><Text style={s.h2}>{children}</Text>{right}</View>
);
export const Muted = ({ children, style }: { children: ReactNode; style?: any }) => <Text style={[s.muted, style]}>{children}</Text>;
export const Label = ({ children }: { children: ReactNode }) => <Text style={s.label}>{children}</Text>;

type ButtonProps = { title: string; onPress?: () => void; variant?: 'primary' | 'secondary' | 'danger' | 'whatsapp'; icon?: IconName; disabled?: boolean; loading?: boolean; small?: boolean; style?: StyleProp<ViewStyle> };
export function Button({ title, onPress, variant = 'primary', icon, disabled, loading, small, style }: ButtonProps) {
  const v = {
    primary: { bg: colors.maroon, fg: '#fff', border: colors.maroon },
    secondary: { bg: '#fff', fg: colors.ink, border: colors.line },
    danger: { bg: '#fff', fg: colors.danger, border: colors.line },
    whatsapp: { bg: colors.whatsappBg, fg: colors.whatsapp, border: '#c9ead6' },
  }[variant];
  return (
    <Pressable
      accessibilityRole="button"
      disabled={disabled || loading}
      onPress={onPress}
      style={({ pressed }) => [s.btn, small && s.btnSmall, { backgroundColor: v.bg, borderColor: v.border, opacity: disabled ? 0.5 : pressed ? 0.85 : 1 }, style]}
    >
      {loading ? <ActivityIndicator color={v.fg} /> : (
        <>
          {icon ? <Ionicons name={icon} size={small ? 15 : 18} color={v.fg} /> : null}
          <Text style={[s.btnText, small && { fontSize: 13 }, { color: v.fg }]}>{title}</Text>
        </>
      )}
    </Pressable>
  );
}

export function Field({ label, error, ...props }: TextInputProps & { label: string; error?: string }) {
  return (
    <View style={{ gap: 6 }}>
      <Label>{label}</Label>
      <TextInput placeholderTextColor="#9a948e" {...props} style={[s.input, props.multiline && { minHeight: 90, textAlignVertical: 'top' }, error && { borderColor: colors.danger }, props.style]} />
      {error ? <Text style={{ color: colors.danger, fontSize: 12.5 }}>{error}</Text> : null}
    </View>
  );
}

const TONES: Record<Tone, [string, string]> = {
  neutral: [colors.lineSoft, colors.ash], brand: ['#fbf6f7', colors.maroon], success: [colors.successBg, colors.success],
  warning: [colors.warningBg, colors.warning], danger: [colors.dangerBg, colors.danger], info: [colors.infoBg, colors.info],
};
export const Badge = ({ label, tone = 'neutral' }: { label: string; tone?: Tone }) => (
  <View style={[s.badge, { backgroundColor: TONES[tone][0] }]}><Text style={[s.badgeText, { color: TONES[tone][1] }]}>{label}</Text></View>
);

/** Tappable list row: icon or leading element, title + subtitle, trailing element. */
export function Row({ title, subtitle, left, right, onPress, last }: { title: string; subtitle?: string; left?: ReactNode; right?: ReactNode; onPress?: () => void; last?: boolean }) {
  const body = (
    <View style={[s.row, !last && s.rowBorder]}>
      {left}
      <View style={{ flex: 1, minWidth: 0 }}>
        <Text style={s.rowTitle} numberOfLines={1}>{title}</Text>
        {subtitle ? <Text style={s.rowSub} numberOfLines={2}>{subtitle}</Text> : null}
      </View>
      {right ?? (onPress ? <Ionicons name="chevron-forward" size={18} color="#c4bfba" /> : null)}
    </View>
  );
  return onPress ? <Pressable onPress={onPress} style={({ pressed }) => pressed && { backgroundColor: colors.lineSoft }}>{body}</Pressable> : body;
}

export function Empty({ icon = 'sparkles-outline', title, text }: { icon?: IconName; title: string; text?: string }) {
  return (
    <View style={s.empty}>
      <Ionicons name={icon} size={30} color={colors.maroonLight} />
      <Text style={s.emptyTitle}>{title}</Text>
      {text ? <Text style={s.emptyText}>{text}</Text> : null}
    </View>
  );
}

export function Loading() {
  return <View style={{ padding: 40, alignItems: 'center' }}><ActivityIndicator size="large" color={colors.maroon} /></View>;
}

export function ErrorBox({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <Card style={{ backgroundColor: colors.dangerBg, borderColor: '#efd5d3' }}>
      <Text style={{ color: colors.danger, fontWeight: '600' }}>{message}</Text>
      {onRetry ? <Button title="Try again" variant="secondary" small onPress={onRetry} style={{ marginTop: 10, alignSelf: 'flex-start' }} /> : null}
    </Card>
  );
}

export function Chip({ label, active, onPress }: { label: string; active?: boolean; onPress?: () => void }) {
  return (
    <Pressable onPress={onPress} style={[s.chip, active && { backgroundColor: colors.maroon, borderColor: colors.maroon }]}>
      <Text style={[s.chipText, active && { color: '#fff' }]}>{label}</Text>
    </Pressable>
  );
}

export function Kpi({ label, value, sub, tone }: { label: string; value: string; sub?: string; tone?: 'success' | 'danger' }) {
  return (
    <View style={s.kpi}>
      <Text style={s.kpiLabel}>{label}</Text>
      <Text style={s.kpiValue} numberOfLines={1} adjustsFontSizeToFit>{value}</Text>
      {sub ? <Text style={[s.kpiSub, tone && { color: tone === 'success' ? colors.success : colors.danger }]}>{sub}</Text> : null}
    </View>
  );
}

const s = StyleSheet.create({
  card: { backgroundColor: colors.paper, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.line, padding: 16 },
  h1: { fontSize: 22, fontWeight: '700', color: colors.ink },
  h2Row: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 6 },
  h2: { fontSize: 15, fontWeight: '700', color: colors.ink },
  muted: { fontSize: 13, color: colors.ash, lineHeight: 18 },
  label: { fontSize: 12.5, fontWeight: '600', color: colors.ash },
  btn: { minHeight: 46, borderRadius: 10, borderWidth: 1, paddingHorizontal: 16, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8 },
  btnSmall: { minHeight: 36, paddingHorizontal: 12, borderRadius: 8 },
  btnText: { fontSize: 15, fontWeight: '700' },
  input: { borderWidth: 1, borderColor: colors.line, borderRadius: 10, paddingHorizontal: 14, paddingVertical: 12, fontSize: 15, color: colors.ink, backgroundColor: '#fff' },
  badge: { paddingHorizontal: 9, paddingVertical: 3, borderRadius: radius.pill, alignSelf: 'flex-start' },
  badgeText: { fontSize: 11.5, fontWeight: '700' },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 12 },
  rowBorder: { borderBottomWidth: 1, borderBottomColor: colors.lineSoft },
  rowTitle: { fontSize: 14.5, fontWeight: '600', color: colors.ink },
  rowSub: { fontSize: 12.5, color: colors.ash, marginTop: 2 },
  empty: { alignItems: 'center', padding: 28, gap: 6 },
  emptyTitle: { fontSize: 15, fontWeight: '700', color: colors.ink, textAlign: 'center' },
  emptyText: { fontSize: 13, color: colors.ash, textAlign: 'center', lineHeight: 18 },
  chip: { paddingHorizontal: 12, paddingVertical: 7, borderRadius: radius.pill, borderWidth: 1, borderColor: colors.line, backgroundColor: '#fff' },
  chipText: { fontSize: 12.5, fontWeight: '600', color: colors.ash },
  kpi: { flex: 1, backgroundColor: colors.paper, borderRadius: radius.md, borderWidth: 1, borderColor: colors.line, padding: 12, minWidth: 140 },
  kpiLabel: { fontSize: 10.5, fontWeight: '700', color: colors.ash, textTransform: 'uppercase', letterSpacing: 0.4 },
  kpiValue: { fontSize: 19, fontWeight: '700', color: colors.ink, marginTop: 4 },
  kpiSub: { fontSize: 11.5, fontWeight: '600', color: colors.ash, marginTop: 2 },
});
