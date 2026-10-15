import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { View } from 'react-native';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { Loading } from '../components/ui';
import { AuthProvider, STAFF_ROLES, useAuth } from '../lib/auth';
import { colors } from '../lib/theme';

function RootStack() {
  const { session, loading } = useAuth();
  if (loading) return <View style={{ flex: 1, justifyContent: 'center', backgroundColor: colors.cream }}><Loading /></View>;
  const signedIn = !!session;
  const staff = signedIn && STAFF_ROLES.includes(session.user.role);

  return (
    <Stack
      screenOptions={{
        headerStyle: { backgroundColor: colors.paper },
        headerTintColor: colors.maroon,
        headerTitleStyle: { color: colors.ink, fontWeight: '700' },
        headerShadowVisible: false,
        contentStyle: { backgroundColor: colors.cream },
        headerBackButtonDisplayMode: 'minimal',
      }}
    >
      <Stack.Protected guard={!signedIn}>
        <Stack.Screen name="login" options={{ headerShown: false }} />
      </Stack.Protected>
      <Stack.Protected guard={signedIn && !staff}>
        <Stack.Screen name="client" options={{ headerShown: false }} />
      </Stack.Protected>
      <Stack.Protected guard={!!staff}>
        <Stack.Screen name="(tabs)" options={{ headerShown: false }} />
        <Stack.Screen name="lead/[id]" options={{ title: 'Lead' }} />
        <Stack.Screen name="lead/new" options={{ title: 'New lead', presentation: 'modal' }} />
        <Stack.Screen name="deal/[id]" options={{ title: 'Deal' }} />
        <Stack.Screen name="task/new" options={{ title: 'New task', presentation: 'modal' }} />
        <Stack.Screen name="appointment/new" options={{ title: 'Book appointment', presentation: 'modal' }} />
        <Stack.Screen name="calendar" options={{ title: 'Calendar' }} />
        <Stack.Screen name="notifications" options={{ title: 'Notifications' }} />
        <Stack.Screen name="calculators" options={{ title: 'Calculators' }} />
        <Stack.Screen name="inspections" options={{ title: 'Inspections' }} />
        <Stack.Screen name="payslips" options={{ title: 'My payslips' }} />
        <Stack.Screen name="task/[id]" options={{ title: 'Task' }} />
        <Stack.Screen name="deal/edit/[id]" options={{ title: 'Edit deal', presentation: 'modal' }} />
        <Stack.Screen name="compose" options={{ title: 'Email', presentation: 'modal' }} />
        <Stack.Screen name="policies" options={{ title: 'Policies & templates' }} />
        <Stack.Screen name="clients" options={{ title: 'Client database' }} />
        <Stack.Screen name="client/[id]" options={{ title: 'Client' }} />
        <Stack.Screen name="client/edit" options={{ title: 'Client', presentation: 'modal' }} />
        <Stack.Screen name="top-agents" options={{ title: 'Top agents' }} />
        <Stack.Screen name="staff" options={{ title: 'Staff' }} />
        <Stack.Screen name="inspection/[id]" options={{ title: 'Inspection' }} />
      </Stack.Protected>
    </Stack>
  );
}

export default function RootLayout() {
  return (
    <SafeAreaProvider>
      <AuthProvider>
        <StatusBar style="dark" />
        <RootStack />
      </AuthProvider>
    </SafeAreaProvider>
  );
}
