import * as Linking from 'expo-linking';
import { useState } from 'react';
import { Image, KeyboardAvoidingView, Platform, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Button, Field } from '../components/ui';
import { BASE_URL } from '../lib/api';
import { useAuth } from '../lib/auth';
import { colors } from '../lib/theme';
import { CAN_SWITCH, NEEDS_WORKSPACE, restart, save as saveWorkspace, workspace } from '../lib/workspace';
import WorkspacePicker from '../components/WorkspacePicker';

export default function Login() {
  if (NEEDS_WORKSPACE) return <WorkspacePicker />;
  return <SignIn />;
}

function SignIn() {
  const { signIn } = useAuth();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [needsCode, setNeedsCode] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async () => {
    if (!email.trim() || !password) { setError('Enter your email address and password.'); return; }
    if (needsCode && !code.trim()) { setError('Enter the 6-digit code from your authenticator app.'); return; }
    setBusy(true);
    setError(null);
    try {
      const res = await signIn(email, password, needsCode ? code.trim() : undefined);
      if (res.twoFactorRequired) { setNeedsCode(true); setBusy(false); }
    } catch (e: any) {
      setError(e.message);
      setBusy(false);
    }
  };

  return (
    <SafeAreaView style={{ flex: 1, backgroundColor: colors.cream }}>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={s.wrap} keyboardShouldPersistTaps="handled">
          {workspace
            ? <Image source={{ uri: workspace.logo_url }} style={s.logo} resizeMode="contain" accessibilityLabel={workspace.name} />
            : <Image source={require('../../assets/logo.png')} style={s.logo} resizeMode="contain" accessibilityLabel="Morena Properties" />}
          <Text style={s.eyebrow}>{needsCode ? 'Two-step verification' : 'Welcome back'}</Text>
          <Text style={s.title}>{needsCode ? 'Enter your code' : 'Sign in to your workspace'}</Text>

          {error ? <View style={s.error}><Text style={s.errorText}>{error}</Text></View> : null}

          {needsCode ? (
            <View style={{ gap: 14 }}>
              <Text style={s.help}>Open your authenticator app and enter the 6-digit code for this workspace. Lost your phone? Enter one of your recovery codes.</Text>
              <Field label="Authentication code" value={code} onChangeText={setCode} keyboardType="number-pad" autoComplete="one-time-code" textContentType="oneTimeCode" maxLength={11} autoFocus style={{ fontSize: 22, letterSpacing: 4 }} />
              <Button title="Verify" onPress={submit} loading={busy} />
              <Pressable onPress={() => { setNeedsCode(false); setCode(''); setError(null); }}><Text style={s.link}>← Use a different account</Text></Pressable>
            </View>
          ) : (
            <View style={{ gap: 14 }}>
              <Field label="Email address" value={email} onChangeText={setEmail} autoCapitalize="none" autoComplete="email" keyboardType="email-address" textContentType="username" placeholder={workspace ? 'you@' + workspace.slug + '.co.za' : 'you@morenaproperties.co.za'} />
              <Field label="Password" value={password} onChangeText={setPassword} secureTextEntry autoComplete="password" textContentType="password" placeholder="••••••••" onSubmitEditing={submit} returnKeyType="go" />
              <Button title="Sign in" onPress={submit} loading={busy} />
              <Pressable onPress={() => Linking.openURL(BASE_URL + '/auth/Login.html')}><Text style={s.link}>Forgot password? Reset it on the web</Text></Pressable>
            </View>
          )}
          <Text style={s.note}>Accounts are created by your administrator. Contact HR if you need access.</Text>
          {CAN_SWITCH && workspace ? <Pressable onPress={() => { saveWorkspace(null); restart(); }}><Text style={s.link}>Not {workspace.name}? Change workspace</Text></Pressable> : null}
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const s = StyleSheet.create({
  wrap: { padding: 24, paddingTop: 48, gap: 6, maxWidth: 460, width: '100%', alignSelf: 'center' },
  logo: { width: 200, height: 74, marginBottom: 28 },
  eyebrow: { fontSize: 12, fontWeight: '700', letterSpacing: 0.6, textTransform: 'uppercase', color: colors.ash },
  title: { fontSize: 25, fontWeight: '700', color: colors.ink, marginBottom: 18 },
  help: { fontSize: 13.5, color: colors.ash, lineHeight: 19 },
  error: { backgroundColor: colors.dangerBg, borderRadius: 10, padding: 12, marginBottom: 6 },
  errorText: { color: colors.danger, fontWeight: '600', fontSize: 13.5 },
  link: { color: colors.maroon, fontWeight: '600', textAlign: 'center', paddingVertical: 8 },
  note: { fontSize: 12, color: colors.ash, textAlign: 'center', marginTop: 24 },
});
