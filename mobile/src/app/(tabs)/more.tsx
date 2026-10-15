// Profile, shortcuts (calendar, notifications, calculators, web app) and sign-out.
import Constants from 'expo-constants';
import * as Linking from 'expo-linking';
import { router } from 'expo-router';
import { Text, View } from 'react-native';
import { Card, Icon, Muted, Row, Screen } from '../../components/ui';
import { BASE_URL } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { confirm } from '../../lib/dialog';
import { colors } from '../../lib/theme';

const ROLE: Record<string, string> = { admin: 'Administrator', branch_manager: 'Branch Manager', hr: 'HR', finance: 'Finance', agent: 'Sales Agent' };

export default function More() {
  const { session, signOut } = useAuth();
  const u = session?.user;
  const web = (path: string) => () => Linking.openURL(BASE_URL + path);
  return (
    <Screen>
      <Card style={{ flexDirection: 'row', alignItems: 'center', gap: 14 }}>
        <View style={{ width: 52, height: 52, borderRadius: 26, backgroundColor: colors.maroon, alignItems: 'center', justifyContent: 'center' }}>
          <Text style={{ color: '#fff', fontWeight: '800', fontSize: 17 }}>{u?.initials}</Text>
        </View>
        <View style={{ flex: 1 }}>
          <Text style={{ fontSize: 17, fontWeight: '700', color: colors.ink }}>{u?.name}</Text>
          <Muted>{[ROLE[u?.role ?? ''] ?? u?.role, u?.branch].filter(Boolean).join(' · ')}</Muted>
          <Muted>{u?.email}</Muted>
        </View>
      </Card>

      <Card style={{ paddingVertical: 4 }}>
        <Row title="My payslips" subtitle="Commission and salary, after tax" left={<Icon name="receipt-outline" />} onPress={() => router.push('/payslips')} />
        <Row title="Inspections" subtitle="Move-in and move-out condition reports" left={<Icon name="clipboard-outline" />} onPress={() => router.push('/inspections')} />
        <Row title="Calendar" subtitle="Viewings, valuations and meetings" left={<Icon name="calendar-outline" />} onPress={() => router.push('/calendar')} />
        <Row title="Notifications" left={<Icon name="notifications-outline" />} onPress={() => router.push('/notifications')} />
        <Row title="Calculators" subtitle="Transfer duty and bond repayments" left={<Icon name="calculator-outline" />} onPress={() => router.push('/calculators')} last />
      </Card>

      <Card style={{ paddingVertical: 4 }}>
        <Row title="Open the full web app" subtitle="Records, finance, HR, training, reports" left={<Icon name="globe-outline" />} right={<Icon name="open-outline" size={18} color={colors.ash} />} onPress={web('/auth/Login.html')} />
        <Row title="Account security (2FA)" left={<Icon name="shield-checkmark-outline" />} right={<Icon name="open-outline" size={18} color={colors.ash} />} onPress={web('/work/Security.html')} last />
      </Card>

      <Card style={{ paddingVertical: 4 }}>
        <Row title="Sign out" left={<Icon name="log-out-outline" color={colors.danger} />}
          onPress={async () => { if (await confirm('Sign out?', 'You’ll need your password (and 2FA code) to sign in again.', 'Sign out', true)) signOut(); }} last />
      </Card>

      <Muted style={{ textAlign: 'center', marginTop: 8 }}>
        {(session?.settings.system_name ?? 'Morena CRM') + ' · app ' + (Constants.expoConfig?.version ?? '') + ' · © ' + new Date().getFullYear() + ' ' + (session?.settings.company_name ?? 'Morena Properties')}
      </Muted>
    </Screen>
  );
}
