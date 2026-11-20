// Session state for the whole app: who is signed in, sign-in (with two-factor) and sign-out.
import * as Device from 'expo-device';
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { Platform } from 'react-native';
import { api, clearToken, loadToken, saveToken, setUnauthorizedHandler } from './api';
import { registerPush } from './push';

export type User = {
  id: number; name: string; initials: string; email: string; phone: string | null;
  role: 'admin' | 'branch_manager' | 'hr' | 'finance' | 'agent' | 'landlord' | 'tenant'; branch: string | null; staff_id: number | null;
};
export type Session = { user: User; settings: { company_name: string; system_name?: string; version?: { number: string } };
  /** Platform workspaces: the agency's plan (null on Morena's own system → everything on). */
  plan?: { plan: string | null; status: string; modules: string[] } | null };

type SignInResult = { twoFactorRequired: true } | { twoFactorRequired: false };
type Ctx = {
  session: Session | null;
  loading: boolean;
  signIn: (email: string, password: string, code?: string) => Promise<SignInResult>;
  signOut: () => Promise<void>;
  refresh: () => Promise<void>;
};

const AuthContext = createContext<Ctx | null>(null);

export const STAFF_ROLES = ['admin', 'branch_manager', 'hr', 'finance', 'agent'];
export const SALES_ROLES = ['admin', 'branch_manager', 'agent'];
/** Office roles: client database, staff, giving tasks to others. */
export const OFFICE_ROLES = ['admin', 'branch_manager', 'hr'];
export const hasRole = (s: Session | null, roles: string[]) => !!s && roles.includes(s.user.role);
/** Is this module in the agency's plan? (Always true on Morena's own system.) */
export const hasModule = (s: Session | null, key: string) => !s?.plan || s.plan.modules.includes(key);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [session, setSession] = useState<Session | null>(null);
  const [loading, setLoading] = useState(true);

  const signOut = useCallback(async () => {
    await api('/me/push-token', { method: 'DELETE' }).catch(() => {}); // stop notifications to this phone
    await api('/auth/token/revoke', { method: 'POST' }).catch(() => {});
    await clearToken();
    setSession(null);
  }, []);

  const refresh = useCallback(async () => {
    setSession(await api<Session>('/auth/me'));
  }, []);

  useEffect(() => {
    setUnauthorizedHandler(() => { clearToken(); setSession(null); });
    (async () => {
      try {
        if (await loadToken()) {
          await refresh();
          registerPush().catch(() => {});
        }
      } catch {
        // offline or expired: the sign-in screen will show
      } finally {
        setLoading(false);
      }
    })();
  }, [refresh]);

  const signIn = useCallback(async (email: string, password: string, code?: string): Promise<SignInResult> => {
    const device = Platform.OS === 'web' ? 'Web preview' : [Device.manufacturer, Device.modelName].filter(Boolean).join(' ') || Platform.OS;
    const res = await api<any>('/auth/token', { method: 'POST', auth: false, body: { email: email.trim(), password, device_name: device, code: code || undefined } });
    if (res.two_factor_required) return { twoFactorRequired: true };
    await saveToken(res.token);
    setSession({ user: res.user, settings: res.settings });
    refresh().catch(() => {}); // plan & modules
    registerPush().catch(() => {});
    return { twoFactorRequired: false };
  }, []);

  const value = useMemo(() => ({ session, loading, signIn, signOut, refresh }), [session, loading, signIn, signOut, refresh]);
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used inside <AuthProvider>');
  return ctx;
}
