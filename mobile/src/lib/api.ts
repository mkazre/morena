// API client for the Morena CRM backend (https://app.morenagroup.co.za/api/v1).
// Signs in with a Sanctum bearer token kept in the device's secure storage (Keychain / Android Keystore).
import Constants from 'expo-constants';
import * as SecureStore from 'expo-secure-store';
import { Platform } from 'react-native';
import { workspace } from './workspace';

// Platform app: the chosen agency's own address; otherwise the address the app was built for.
export const BASE_URL: string = (workspace?.url.replace(/\/$/, '') || (Constants.expoConfig?.extra as { apiUrl?: string } | undefined)?.apiUrl) ?? 'https://app.morenagroup.co.za';
const API = BASE_URL.replace(/\/$/, '') + '/api/v1';
const TOKEN_KEY = 'morena_token';

export class ApiError extends Error {
  status: number;
  errors: Record<string, string[]>;
  data: any;
  constructor(status: number, message: string, errors?: Record<string, string[]>, data?: any) {
    super(message);
    this.status = status;
    this.errors = errors ?? {};
    this.data = data;
  }
}

// SecureStore has no web implementation; the web preview keeps the token in localStorage.
const store = {
  get: async () => (Platform.OS === 'web' ? globalThis.localStorage?.getItem(TOKEN_KEY) ?? null : SecureStore.getItemAsync(TOKEN_KEY)),
  set: async (v: string) => (Platform.OS === 'web' ? globalThis.localStorage?.setItem(TOKEN_KEY, v) : SecureStore.setItemAsync(TOKEN_KEY, v)),
  clear: async () => (Platform.OS === 'web' ? globalThis.localStorage?.removeItem(TOKEN_KEY) : SecureStore.deleteItemAsync(TOKEN_KEY)),
};

let token: string | null = null;
let onUnauthorized: (() => void) | null = null;

export async function loadToken() {
  token = await store.get();
  return token;
}
export async function saveToken(t: string) {
  token = t;
  await store.set(t);
}
export async function clearToken() {
  token = null;
  await store.clear();
}
export function setUnauthorizedHandler(fn: () => void) {
  onUnauthorized = fn;
}

/** Multipart POST (file uploads). React Native's FormData accepts { uri, name, type } file parts. */
export async function apiForm<T = any>(path: string, form: FormData): Promise<T> {
  const res = await fetch(API + path, { method: 'POST', headers: { Accept: 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: form })
    .catch(() => { throw new ApiError(0, 'No connection. Check your mobile data or Wi-Fi and try again.'); });
  if (res.status === 401) { onUnauthorized?.(); throw new ApiError(401, 'Your session has ended. Please sign in again.'); }
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    const first = data?.errors ? (Object.values(data.errors)[0] as string[])?.[0] : null;
    throw new ApiError(res.status, first || data?.message || 'Upload failed (' + res.status + ')', data?.errors, data);
  }
  return data as T;
}

/**
 * Download a signed-in file (document, template, PDF) and open it: on phones it goes to the share / open-with
 * sheet (save to Files, open in a PDF viewer, send on WhatsApp); in the web preview it opens in a new tab.
 * `path` is the server path, e.g. "/api/v1/documents/12/download".
 */
export async function openFile(path: string, filename: string): Promise<void> {
  const url = BASE_URL.replace(/\/$/, '') + path;
  const headers: Record<string, string> = token ? { Authorization: 'Bearer ' + token } : {};
  if (Platform.OS === 'web') {
    const res = await fetch(url, { headers });
    if (!res.ok) throw new ApiError(res.status, res.status === 404 ? 'File not found.' : 'Download failed (' + res.status + ')');
    globalThis.open?.(URL.createObjectURL(await res.blob()), '_blank');
    return;
  }
  const { File, Paths } = await import('expo-file-system');
  const Sharing = await import('expo-sharing');
  const safe = filename.replace(/[^\w.\- ]+/g, '_').slice(0, 80) || 'file';
  const file = await File.downloadFileAsync(url, new File(Paths.cache, safe), { headers, idempotent: true })
    .catch(() => { throw new ApiError(0, 'Could not download the file. Check your connection and try again.'); });
  if (await Sharing.isAvailableAsync()) await Sharing.shareAsync(file.uri, { dialogTitle: filename });
}

type Options = { method?: 'GET' | 'POST' | 'PUT' | 'DELETE'; body?: unknown; auth?: boolean };

export async function api<T = any>(path: string, { method = 'GET', body, auth = true }: Options = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (auth && token) headers.Authorization = 'Bearer ' + token;
  let res: Response;
  try {
    res = await fetch(API + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
  } catch {
    throw new ApiError(0, 'No connection. Check your mobile data or Wi-Fi and try again.');
  }
  if (res.status === 401 && auth) {
    onUnauthorized?.();
    throw new ApiError(401, 'Your session has ended. Please sign in again.');
  }
  if (res.status === 204) return null as T;
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    const first = data?.errors ? (Object.values(data.errors)[0] as string[])?.[0] : null;
    throw new ApiError(res.status, first || data?.message || 'Something went wrong (' + res.status + ')', data?.errors, data);
  }
  return data as T;
}
