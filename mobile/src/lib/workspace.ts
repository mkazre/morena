// Which agency workspace the app talks to, and its brand.
//
// Three kinds of build (app.config.js):
//  - Morena's own app: extra.apiUrl only → always app.morenagroup.co.za (unchanged).
//  - The shared platform app: extra.platformUrl → the user types their workspace address once (e.g. "acme"); the
//    app then uses acme.<domain>, in that agency's colours and logo. They can switch workspace in More.
//  - A premium branded app: extra.workspace (a fixed slug) → locked to that agency, no picker.
//
// The chosen workspace is kept in a small file that is read synchronously when the app starts, so every screen's
// styles are created in the right colours. Switching workspace restarts the app.
import Constants from 'expo-constants';
import { File, Paths } from 'expo-file-system';
import { DevSettings, Platform } from 'react-native';

export type Workspace = {
  slug: string; name: string; url: string; api: string; logo_url: string; icon_url: string; system_name?: string;
  brand: { primary: string; dark: string; light: string };
};

type Extra = { apiUrl?: string; platformUrl?: string; workspace?: string };
const extra = (Constants.expoConfig?.extra ?? {}) as Extra;

export const PLATFORM_URL = extra.platformUrl?.replace(/\/$/, '') || null;
/** Branded app for one agency: the workspace can't be changed. */
export const LOCKED_SLUG = extra.workspace || null;
/** Shared app where people choose their workspace. */
export const CAN_SWITCH = !!PLATFORM_URL && !LOCKED_SLUG;

const KEY = 'workspace.json';

function file(): File {
  return new File(Paths.document, KEY);
}

function read(): Workspace | null {
  try {
    if (Platform.OS === 'web') {
      const raw = globalThis.localStorage?.getItem(KEY);
      return raw ? JSON.parse(raw) : null;
    }
    const f = file();
    return f.exists ? (JSON.parse(f.textSync()) as Workspace) : null;
  } catch {
    return null;
  }
}

/** The workspace this run of the app uses (fixed until the app restarts). */
export const workspace: Workspace | null = PLATFORM_URL ? read() : null;

/** Platform app with no workspace chosen yet → show the workspace picker instead of sign-in. */
export const NEEDS_WORKSPACE = !!PLATFORM_URL && !workspace;

/** Look an agency up by its address ("acme", "acme.morenacrm.co.za" or a full link). */
export async function lookup(input: string): Promise<Workspace> {
  if (!PLATFORM_URL) throw new Error('This app is not set up for workspaces.');
  const slug = input.trim().toLowerCase().replace(/^https?:\/\//, '').split(/[./]/)[0].replace(/[^a-z0-9-]/g, '');
  if (slug.length < 3) throw new Error('Enter your workspace address, e.g. youragency');
  const res = await fetch(PLATFORM_URL + '/api/public/workspace/' + encodeURIComponent(slug), { headers: { Accept: 'application/json' } })
    .catch(() => { throw new Error('No connection. Check your mobile data or Wi-Fi and try again.'); });
  if (res.status === 404) throw new Error('There is no workspace at ' + slug + '. Check the address with your office.');
  if (!res.ok) throw new Error('Could not reach the workspace (' + res.status + ').');
  return (await res.json()) as Workspace;
}

export function save(ws: Workspace | null) {
  if (Platform.OS === 'web') {
    ws ? globalThis.localStorage?.setItem(KEY, JSON.stringify(ws)) : globalThis.localStorage?.removeItem(KEY);
    return;
  }
  const f = file();
  if (!ws) {
    if (f.exists) f.delete();
    return;
  }
  if (!f.exists) f.create();
  f.write(JSON.stringify(ws));
}

/** Start the app again so every screen picks up the new workspace's address and colours. */
export async function restart() {
  if (Platform.OS === 'web') {
    globalThis.location?.reload();
    return;
  }
  try {
    const Updates = await import('expo-updates');
    await Updates.reloadAsync();
  } catch {
    DevSettings.reload(); // development builds
  }
}

/** Branded app: fetch its fixed workspace once (first start), then restart into it. */
export async function ensureLockedWorkspace(): Promise<boolean> {
  if (!LOCKED_SLUG || workspace) return false;
  save(await lookup(LOCKED_SLUG));
  await restart();
  return true;
}
