// My payslips: salary (monthly payroll) and commission (every payment, after tax). Tap one for the full payslip.
import { Stack } from 'expo-router';
import { useState } from 'react';
import { Modal, Pressable, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Badge, Card, Chip, Empty, ErrorBox, H2, Icon, Kpi, Loading, Muted, Row, Screen } from '../components/ui';
import { api } from '../lib/api';
import { date, rand } from '../lib/format';
import { colors } from '../lib/theme';
import { useApi } from '../lib/useApi';

type Slip = { id: number; type: 'salary' | 'commission'; number: string; kind_label: string; property: string | null; paid_on: string; gross: number; tax: number; other_deductions: number; net: number };
type Mine = { data: Slip[]; totals: { gross: number; tax: number; net: number; commission_net: number; year: string } | null; staff?: { tax_method: string; tax_percent: number | null } };

const Line = ({ label, value, strong }: { label: string; value: string; strong?: boolean }) => (
  <View style={{ flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 6, borderBottomWidth: 1, borderBottomColor: colors.lineSoft }}>
    <Text style={{ fontSize: 13.5, color: strong ? colors.ink : colors.ash, fontWeight: strong ? '700' : '400', flex: 1, paddingRight: 10 }}>{label}</Text>
    <Text style={{ fontSize: 13.5, color: colors.ink, fontWeight: strong ? '800' : '600' }}>{value}</Text>
  </View>
);

export default function Payslips() {
  const insets = useSafeAreaInsets();
  const [filter, setFilter] = useState<'all' | 'commission' | 'salary'>('all');
  const [open, setOpen] = useState<any | null>(null);
  const { data, error, loading, refreshing, refresh, reload } = useApi<Mine>('/my-payslips');
  const rows = (data?.data ?? []).filter((r) => filter === 'all' || r.type === filter);
  const t = data?.totals;

  const show = async (s: Slip) => {
    try { setOpen(await api('/payslips/' + s.type + '/' + s.id)); } catch { /* shown by the list */ }
  };

  return (
    <Screen refreshing={refreshing} onRefresh={refresh}>
      <Stack.Screen options={{ title: 'My payslips' }} />
      {loading ? <Loading /> : error ? <ErrorBox message={error} onRetry={reload} /> : (
        <>
          {t ? (
            <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 10 }}>
              <Kpi label={'Net paid ' + t.year} value={rand(t.net)} />
              <Kpi label={'Tax ' + t.year} value={rand(t.tax)} />
            </View>
          ) : null}
          {data?.staff ? <Muted>{data.staff.tax_method === 'fixed' ? 'Tax on commission: fixed ' + data.staff.tax_percent + '% (tax directive)' : 'Tax on commission: SARS tax table, worked out over the tax year'}</Muted> : null}
          <View style={{ flexDirection: 'row', gap: 8 }}>
            {(['all', 'commission', 'salary'] as const).map((k) => <Chip key={k} label={k === 'all' ? 'All' : k === 'commission' ? 'Commission' : 'Salary'} active={filter === k} onPress={() => setFilter(k)} />)}
          </View>
          <Card style={{ paddingVertical: 4 }}>
            {rows.length === 0 ? <Empty icon="receipt-outline" title="No payslips yet" text="Commission payslips appear as soon as commission is paid on a deal; salary payslips when the month's payroll is finalised." /> : rows.map((r, i) => (
              <Row key={r.type + r.id} last={i === rows.length - 1} onPress={() => show(r)}
                left={<Icon name={r.type === 'salary' ? 'briefcase-outline' : 'cash-outline'} />}
                title={rand(r.net, 2) + ' · ' + (r.type === 'salary' ? r.kind_label : r.property || r.kind_label)}
                subtitle={date(r.paid_on) + ' · ' + (r.type === 'commission' ? r.kind_label + ' · ' : '') + 'tax ' + rand(r.tax, 2)} />
            ))}
          </Card>
        </>
      )}
      <Modal visible={!!open} animationType="slide" onRequestClose={() => setOpen(null)}>
        <View style={{ flex: 1, backgroundColor: colors.cream, paddingTop: insets.top }}>
          <View style={{ flexDirection: 'row', alignItems: 'center', padding: 16, borderBottomWidth: 1, borderBottomColor: colors.line, backgroundColor: colors.paper }}>
            <Text style={{ flex: 1, fontSize: 17, fontWeight: '800', color: colors.ink }}>{open?.type === 'salary' ? 'Payslip' : 'Commission payslip'}</Text>
            <Pressable onPress={() => setOpen(null)} hitSlop={10} accessibilityLabel="Close"><Icon name="close" size={24} color={colors.ink} /></Pressable>
          </View>
          {open ? (
            <ScrollView contentContainerStyle={{ padding: 16, gap: 12, paddingBottom: 32 + insets.bottom }}>
              <Card>
                <Text style={{ fontSize: 15, fontWeight: '800', color: colors.ink }}>{open.company?.company_name}</Text>
                <Muted>{open.type === 'salary' ? open.period : open.number} · paid {date(open.type === 'salary' ? open.pay_date : open.paid_on)}</Muted>
                <View style={{ marginTop: 8 }}><Badge label={open.employee?.name || ''} tone="brand" /></View>
              </Card>
              {open.type === 'commission' ? (
                <Card>
                  <H2>{open.deal?.property}</H2>
                  <Line label="Selling price" value={rand(open.deal?.sale_value)} />
                  <Line label={'Agency commission (' + open.deal?.rate_percent + '%)'} value={rand(open.deal?.commission_amount, 2)} />
                  <Line label={'Your share (' + open.role_label + ')'} value={rand(open.deal?.share, 2)} />
                  <Line label="Paid before this payslip" value={rand(open.deal?.paid_before, 2)} />
                </Card>
              ) : null}
              <Card>
                <Line label={open.type === 'salary' ? 'Gross earnings' : open.kind_label} value={rand(open.gross, 2)} />
                <Line label={open.type === 'salary' ? 'PAYE' : open.tax_method === 'fixed' ? 'Tax (' + open.tax_percent + '% directive)' : 'Tax (PAYE per tax table)'} value={'− ' + rand(open.type === 'salary' ? open.paye : open.tax, 2)} />
                {open.type === 'salary' ? <Line label="UIF" value={'− ' + rand(open.uif_employee, 2)} /> : null}
                {open.other_deductions ? <Line label="Other deductions" value={'− ' + rand(open.other_deductions, 2)} /> : null}
                <Line label="Net paid" value={rand(open.net, 2)} strong />
              </Card>
              <Muted>{open.employee?.bank ? 'Paid into ' + open.employee.bank + ' ' + (open.employee.account || '') : ''}</Muted>
              <Muted>Open the web app (More → Open the full web app → My Payslips) to print or save a PDF.</Muted>
            </ScrollView>
          ) : null}
        </View>
      </Modal>
    </Screen>
  );
}
