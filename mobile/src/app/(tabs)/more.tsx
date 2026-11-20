// Profile, shortcuts (calendar, notifications, calculators, web app) and sign-out.
import Constants from 'expo-constants';
import * as Linking from 'expo-linking';
import { router } from 'expo-router';
import { Text, View } from 'react-native';
import { Card, Icon, Muted, Row, Screen } from '../../components/ui';
import { BASE_URL } from '../../lib/api';
import { hasModule, hasRole, OFFICE_ROLES, useAuth } from '../../lib/auth';
import { CAN_SWITCH, restart, save as saveWorkspace, workspace } from '../../lib/workspace';
import { confirm } from '../../lib/dialog';
import { colors } from '../../lib/theme';

const ROLE: Record<string, string> = { admin: 'Administrator', branch_manager: 'Branch Manager', hr: 'HR', finance: 'Finance', agent: 'Sales Agent' };

export default function More() {
  const { session, signOut } = useAuth();
  const u = session?.user;
  const web = (path: string) => () => Linking.openURL(BASE_URL + path);
  const office = hasRole(session, OFFICE_ROLES) && hasModule(session, 'clients');
  const mod = (k: string) => hasModule(session, k);
  const manager = hasRole(session, ['admin', 'branch_manager']);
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

      {office || manager ? (
        <Card style={{ paddingVertical: 4 }}>
          {office ? <Row title="Client database" subtitle="Clients, birthdays & anniversaries" left={<Icon name="people-outline" />} onPress={() => router.push('/clients')} /> : null}
          {manager ? <Row title="Top agents" subtitle="This month's top 3 selling & listing agents" left={<Icon name="trophy-outline" />} onPress={() => router.push('/top-agents')} /> : null}
          {hasRole(session, OFFICE_ROLES) ? <Row title="Staff" subtitle="Active / inactive, contract renewals" left={<Icon name="id-card-outline" />} onPress={() => router.push('/staff')} last /> : null}
        </Card>
      ) : null}

      <Card style={{ paddingVertical: 4 }}>
        <Row title="My payslips" subtitle="Commission and salary, after tax" left={<Icon name="receipt-outline" />} onPress={() => router.push('/payslips')} />
        <Row title="Policies & templates" subtitle="Company policies and the latest forms" left={<Icon name="library-outline" />} onPress={() => router.push('/policies')} />
        {hasRole(session, ['admin', 'branch_manager', 'agent', 'finance']) && mod('rentals') ? <Row title="Rentals" subtitle="Rentals pipeline, leases and trust balances" left={<Icon name="key-outline" />} onPress={() => router.push('/rentals')} /> : null}
        {mod('inspections') ? <Row title="Inspections" subtitle="Move-in and move-out condition reports" left={<Icon name="clipboard-outline" />} onPress={() => router.push('/inspections')} /> : null}
        <Row title="Calendar" subtitle="Viewings, valuations and meetings" left={<Icon name="calendar-outline" />} onPress={() => router.push('/calendar')} />
        <Row title="Notifications" left={<Icon name="notifications-outline" />} onPress={() => router.push('/notifications')} />
        <Row title="Calculators" subtitle="Transfer duty and bond repayments" left={<Icon name="calculator-outline" />} onPress={() => router.push('/calculators')} last />
      </Card>

      <Card style={{ paddingVertical: 4 }}>
        <Row title="Open the full web app" subtitle="Records, finance, HR, training, reports" left={<Icon name="globe-outline" />} right={<Icon name="open-outline" size={18} color={colors.ash} />} onPress={web('/auth/Login.html')} />
        <Row title="Account security (2FA)" left={<Icon name="shield-checkmark-outline" />} right={<Icon name="open-outline" size={18} color={colors.ash} />} onPress={web('/work/Security.html')} last />
      </Card>

      <Card style={{ paddingVertical: 4 }}>
        {CAN_SWITCH ? <Row title="Switch workspace" subtitle={workspace ? workspace.name + ' · ' + workspace.slug : undefined} left={<Icon name="swap-horizontal-outline" />}
          onPress={async () => { if (await confirm('Switch workspace?', 'You’ll be signed out of ' + (workspace?.name ?? 'this workspace') + '.', 'Switch')) { await signOut(); saveWorkspace(null); restart(); } }} /> : null}
        <Row title="Sign out" left={<Icon name="log-out-outline" color={colors.danger} />}
          onPress={async () => { if (await confirm('Sign out?', 'You’ll need your password (and 2FA code) to sign in again.', 'Sign out', true)) signOut(); }} last />
      </Card>

      <Muted style={{ textAlign: 'center', marginTop: 8 }}>
        {(session?.settings.system_name ?? workspace?.system_name ?? 'Morena CRM') + ' · app ' + (Constants.expoConfig?.version ?? '') + ' · © ' + new Date().getFullYear() + ' ' + (session?.settings.company_name ?? 'Morena Properties')}
      </Muted>
    </Screen>
  );
}
