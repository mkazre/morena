import Ionicons from '@expo/vector-icons/Ionicons';
import { Tabs } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import BellButton from '../../components/BellButton';
import { hasModule, SALES_ROLES, useAuth } from '../../lib/auth';
import { colors } from '../../lib/theme';

export default function TabLayout() {
  const { session } = useAuth();
  const insets = useSafeAreaInsets();
  const sales = !!session && SALES_ROLES.includes(session.user.role) && hasModule(session, 'sales');
  return (
    <Tabs
      screenOptions={{
        tabBarActiveTintColor: colors.maroon,
        tabBarInactiveTintColor: '#9a948e',
        // Room for icon + label, plus the phone's bottom safe area (home indicator / gesture bar).
        tabBarStyle: { borderTopColor: colors.line, height: 60 + insets.bottom, paddingTop: 6, paddingBottom: 6 + insets.bottom },
        tabBarLabelStyle: { fontSize: 11, fontWeight: '600' },
        headerStyle: { backgroundColor: colors.paper },
        headerTitleStyle: { color: colors.ink, fontWeight: '700' },
        headerShadowVisible: false,
        headerRight: () => <BellButton />,
      }}
    >
      <Tabs.Screen name="index" options={{ title: 'Today', tabBarIcon: ({ color, size }) => <Ionicons name="today-outline" size={size} color={color} /> }} />
      {/* Leads & deals only for sales roles (HR and finance staff see Today, Tasks and More). */}
      <Tabs.Screen name="leads" options={{ title: 'Leads', href: sales ? undefined : null, tabBarIcon: ({ color, size }) => <Ionicons name="people-outline" size={size} color={color} /> }} />
      <Tabs.Screen name="deals" options={{ title: 'Deals', href: sales ? undefined : null, tabBarIcon: ({ color, size }) => <Ionicons name="briefcase-outline" size={size} color={color} /> }} />
      <Tabs.Screen name="tasks" options={{ title: 'Tasks', tabBarIcon: ({ color, size }) => <Ionicons name="checkbox-outline" size={size} color={color} /> }} />
      <Tabs.Screen name="more" options={{ title: 'More', tabBarIcon: ({ color, size }) => <Ionicons name="menu-outline" size={size} color={color} /> }} />
    </Tabs>
  );
}
