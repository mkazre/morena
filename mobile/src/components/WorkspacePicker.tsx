// Platform app, first start: which agency do you work for? The address is the part before .morenacrm.co.za.
import { useEffect, useState } from 'react';
import { Image, KeyboardAvoidingView, Platform, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors } from '../lib/theme';
import { ensureLockedWorkspace, LOCKED_SLUG, lookup, PLATFORM_URL, restart, save, type Workspace } from '../lib/workspace';
import { Button, Field } from './ui';

export default function WorkspacePicker() {
  const [slug, setSlug] = useState('');
  const [found, setFound] = useState<Workspace | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const domain = (PLATFORM_URL ?? '').replace(/^https?:\/\//, '');

  // Branded app: its workspace is fixed — fetch it on first start (retry when offline).
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    if (LOCKED_SLUG) ensureLockedWorkspace().catch((e) => setError(e.message));
  }, [attempt]);
  if (LOCKED_SLUG) {
    return (
      <SafeAreaView style={{ flex: 1, backgroundColor: colors.cream, justifyContent: 'center', padding: 24 }}>
        {error ? <View style={{ gap: 12 }}><Text style={s.errorText}>{error}</Text><Button title="Try again" onPress={() => { setError(null); setAttempt(attempt + 1); }} /></View>
          : <Text style={[s.help, { textAlign: 'center' }]}>Getting ready…</Text>}
      </SafeAreaView>
    );
  }

  const find = async () => {
    setBusy(true);
    setError(null);
    try {
      setFound(await lookup(slug));
    } catch (e: any) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  const go = async () => {
    if (!found) return;
    save(found);
    await restart(); // opens the sign-in page in the agency's colours
  };

  return (
    <SafeAreaView style={{ flex: 1, backgroundColor: colors.cream }}>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={s.wrap} keyboardShouldPersistTaps="handled">
          <Text style={s.eyebrow}>Welcome</Text>
          <Text style={s.title}>Find your workspace</Text>
          <Text style={s.help}>Enter your agency’s workspace address — your office sent it to you, e.g. youragency.{domain}</Text>
          {error ? <View style={s.error}><Text style={s.errorText}>{error}</Text></View> : null}
          {found ? (
            <View style={[s.found, { borderColor: found.brand.primary }]}>
              <Image source={{ uri: found.logo_url }} style={s.logo} resizeMode="contain" accessibilityLabel={found.name} />
              <Text style={s.name}>{found.name}</Text>
              <Text style={s.help}>{found.slug}.{domain}</Text>
              <View style={{ gap: 10, marginTop: 14, width: '100%' }}>
                <Button title={'Continue to ' + found.name} onPress={go} style={{ backgroundColor: found.brand.primary }} />
                <Button title="Not this one" variant="secondary" onPress={() => setFound(null)} />
              </View>
            </View>
          ) : (
            <View style={{ gap: 14, marginTop: 10 }}>
              <Field label="Workspace address" value={slug} onChangeText={setSlug} autoCapitalize="none" autoCorrect={false} placeholder="youragency"
                onSubmitEditing={find} returnKeyType="go" autoFocus />
              <Button title="Find workspace" onPress={find} loading={busy} />
            </View>
          )}
          <Text style={s.note}>Forgot the address? Go to {domain} on the web and choose “Forgot your address?” — we’ll email it to you.</Text>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const s = StyleSheet.create({
  wrap: { padding: 24, paddingTop: 64, gap: 6, maxWidth: 460, width: '100%', alignSelf: 'center' },
  eyebrow: { fontSize: 12, fontWeight: '700', letterSpacing: 0.6, textTransform: 'uppercase', color: colors.ash },
  title: { fontSize: 25, fontWeight: '700', color: colors.ink, marginBottom: 6 },
  help: { fontSize: 13.5, color: colors.ash, lineHeight: 19 },
  error: { backgroundColor: colors.dangerBg, borderRadius: 10, padding: 12, marginVertical: 6 },
  errorText: { color: colors.danger, fontWeight: '600', fontSize: 13.5 },
  found: { marginTop: 14, borderWidth: 2, borderRadius: 16, padding: 20, alignItems: 'center', backgroundColor: colors.paper },
  logo: { width: 180, height: 60, marginBottom: 10 },
  name: { fontSize: 19, fontWeight: '800', color: colors.ink },
  note: { fontSize: 12, color: colors.ash, textAlign: 'center', marginTop: 28 },
});
