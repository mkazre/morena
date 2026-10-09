// Landlords and tenants: the app is for staff; point them to their web portal.
import * as Linking from 'expo-linking';
import { Image, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Button, Card, H1, Muted } from '../components/ui';
import { BASE_URL } from '../lib/api';
import { useAuth } from '../lib/auth';
import { colors } from '../lib/theme';

export default function Client() {
  const { session, signOut } = useAuth();
  return (
    <SafeAreaView style={{ flex: 1, backgroundColor: colors.cream, padding: 24, justifyContent: 'center' }}>
      <Image source={require('../../assets/logo.png')} style={{ width: 180, height: 66, alignSelf: 'center', marginBottom: 24 }} resizeMode="contain" />
      <Card style={{ gap: 12 }}>
        <H1>Hi {session?.user.name.split(' ')[0]}</H1>
        <Muted>This app is for Morena staff. Your sale progress, documents and updates are in your client portal on the web.</Muted>
        <Button title="Open my portal" icon="open-outline" onPress={() => Linking.openURL(BASE_URL + '/auth/Login.html')} />
        <View style={{ height: 4 }} />
        <Button title="Sign out" variant="secondary" onPress={signOut} />
      </Card>
    </SafeAreaView>
  );
}
