// Shared runtime for every page: API client (Sanctum session + CSRF), page shell (auth, nav, user),
// display formatters, status badge tones, and a small modal form used by the "+ New …" buttons.
// Pages load it with:  const app = await import('../assets/app.js');

const API = '/api/v1';

// ---- Sets of books ---------------------------------------------------------------------------
// The finance pages work on one set of books at a time: ?book=rentals (rentals agency) or ?book=trust (rental trust
// account); no parameter = the sales books. The API is told with X-Book, and links between finance pages keep it.
export const BOOKS = { sales: 'Sales books', rentals: 'Rentals agency books', trust: 'Rental trust account' };
export const BOOK = (() => { const b = new URLSearchParams(location.search).get('book'); return BOOKS[b] && b !== 'sales' ? b : ''; })();
export const withBook = (href) => {
  if (!BOOK || !href || /[?&]book=/.test(href) || !/(^|\/)finance\/|^\.\/[A-Z]/.test(href)) return href;
  const [path, hash] = href.split('#');
  return path + (path.includes('?') ? '&' : '?') + 'book=' + BOOK + (hash !== undefined ? '#' + hash : '');
};
if (BOOK && typeof document !== 'undefined') {
  // Links inside the finance pages (and Edit / View buttons that navigate) stay in the same book.
  document.addEventListener('click', (e) => {
    const a = e.target.closest && e.target.closest('a[href]');
    if (!a) return;
    const raw = a.getAttribute('href');
    const next = withBook(raw);
    if (next !== raw) a.setAttribute('href', next);
  }, true);
}

// Installable app (PWA): the service worker caches only static files, never API data.
if ('serviceWorker' in navigator && location.protocol !== 'file:') navigator.serviceWorker.register('/sw.js').catch(() => {});

// ---- API ------------------------------------------------------------------------------------

export class ApiError extends Error {
  constructor(status, message, errors) {
    super(message);
    this.status = status;
    this.errors = errors || {};
  }
}

function cookie(name) {
  const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
  return m ? decodeURIComponent(m[1]) : null;
}

export async function csrf() {
  await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
}

/**
 * api('/deals')                         GET → parsed JSON
 * api('/leads', { method: 'POST', body: {...} })
 * api('/documents', { method: 'POST', form: formData })
 */
export async function api(path, { method = 'GET', body, form, retry = true, redirectOn401 = true, book } = {}) {
  if (method !== 'GET' && !cookie('XSRF-TOKEN')) await csrf();
  const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
  if (book || BOOK) headers['X-Book'] = book || BOOK;
  const xsrf = cookie('XSRF-TOKEN');
  if (xsrf) headers['X-XSRF-TOKEN'] = xsrf;
  let payload;
  if (form) payload = form;
  else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }

  const res = await fetch(API + path, { method, headers, body: payload, credentials: 'same-origin' });
  if (res.status === 419 && retry) {
    await csrf();
    return api(path, { method, body, form, retry: false, redirectOn401, book });
  }
  if (res.status === 401 && redirectOn401) {
    location.href = '/auth/Login.html?next=' + encodeURIComponent(location.pathname + location.search);
    return new Promise(() => {}); // page is navigating to login — never settle
  }
  if (res.status === 204) return null;
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    const first = data && data.errors ? Object.values(data.errors)[0] : null;
    const err = new ApiError(res.status, (first && first[0]) || (data && data.message) || 'Something went wrong', data && data.errors);
    err.data = data;
    throw err;
  }
  return data;
}

/** Wraps an async action: shows success/failure toast, returns the result (or undefined on error). */
export async function run(action, successMessage) {
  try {
    const out = await action();
    if (successMessage) toast(successMessage, 'ok');
    return out;
  } catch (e) {
    if (e.status !== 401) toast(e.message, 'danger');
  }
}

// ---- Shell ----------------------------------------------------------------------------------

let mePromise;
export function me() {
  return (mePromise ??= api('/auth/me'));
}

/**
 * Every page's componentDidMount starts with this. Returns the values the shared sidebar template
 * binds to. `roles` (Spatie role names) guards the page — anyone else is sent to their own home page.
 */
export async function shell(activeKey, roles) {
  const [session, nav] = await Promise.all([me(), import('../shell/nav-config.js')]);
  const u = session.user;
  if (roles && !roles.includes(u.role)) {
    location.replace(session.home);
    return new Promise(() => {}); // never resolves; page is navigating away
  }
  applyLogoWidth(session.settings.sidebar_logo_width);
  document.querySelector('meta[name="theme-color"]')?.setAttribute('content', brandColor()); // phone status bar in the agency's colour
  mobileNav();
  mountFooter(session.settings);
  setTimeout(() => mountFooter(session.settings), 1500); // in case <main> rendered after this
  const key = BOOK && /^fin-/.test(activeKey) ? (BOOK === 'rentals' ? 'r' : 't') + activeKey : activeKey;
  // SaaS: leave out modules the agency's plan doesn't include.
  PLAN = session.plan || null;
  const hide = session.plan && session.plan.hidden_nav;
  const hidden = (k) => ((k === 'billing' || k === 'get-started') && !session.plan) || (!!hide && !hide.except.includes(k) && (hide.keys.includes(k) || hide.prefixes.some((p) => k.startsWith(p))));
  const navSections = nav.decorateNav(u.nav_role, key).map((sec) => ({ ...sec, items: sec.items.filter((i) => !hidden(i.key)) })).filter((sec) => sec.items.length);
  if (BOOK) bookBanner();
  if (PLAN && PLAN.announcements && PLAN.announcements.length) announcements(PLAN.announcements);
  import('./extras.js').then((x) => x.install(session, navSections)).catch(() => {});
  return {
    me: u,
    navSections,
    roleLabel: nav.roleLabels[u.nav_role],
    company: session.settings.company_name || '',
    userName: u.name,
    userInitials: u.initials,
    onSignOut: signOut,
  };
}

/** Messages from the platform (made in its console), at the top of the page until they are closed or expire. */
function announcements(list) {
  let closed = [];
  try { closed = JSON.parse(localStorage.getItem('announcements-closed') || '[]'); } catch (e) { /* private window */ }
  const show = list.filter((a) => !closed.includes(a.id));
  if (!show.length || document.querySelector('.px-announce')) return;
  const tones = { info: ['#eef0fb', '#2c3a9e', '#cdd3f3'], success: ['#eaf3ee', '#22543d', '#bfdcc4'], warning: ['#fbf3e3', '#7a4d0b', '#ecd6a8'] };
  const place = () => {
    const main = document.querySelector('main');
    if (!main) return false;
    const box = document.createElement('div');
    box.className = 'px-announce no-print';
    for (const a of show) {
      const [bg, fg, line] = tones[a.tone] || tones.info;
      const el = document.createElement('div');
      el.setAttribute('role', 'status');
      el.style.cssText = `display:flex;align-items:flex-start;gap:12px;margin:0 0 14px;padding:12px 14px;border-radius:12px;font-size:13.5px;line-height:1.5;background:${bg};color:${fg};border:1px solid ${line}`;
      const text = document.createElement('div');
      text.style.cssText = 'flex:1;min-width:0;overflow-wrap:anywhere';
      const b = document.createElement('strong');
      b.textContent = a.title;
      text.appendChild(b);
      if (a.body) { const p = document.createElement('div'); p.textContent = a.body; p.style.whiteSpace = 'pre-line'; text.appendChild(p); }
      if (a.link_url) { const l = document.createElement('a'); l.href = a.link_url; l.target = '_blank'; l.rel = 'noopener'; l.textContent = a.link_text || 'Read more'; l.style.cssText = 'font-weight:700;color:inherit;text-decoration:underline'; text.appendChild(l); }
      const x = document.createElement('button');
      x.type = 'button';
      x.setAttribute('aria-label', 'Close this message');
      x.textContent = '×';
      x.style.cssText = 'border:0;background:none;color:inherit;font-size:20px;line-height:1;cursor:pointer;padding:0 4px;min-width:28px;min-height:28px';
      x.onclick = () => { el.remove(); try { localStorage.setItem('announcements-closed', JSON.stringify([...closed, a.id].slice(-50))); closed.push(a.id); } catch (e) { /* ignore */ } };
      el.append(text, x);
      box.appendChild(el);
    }
    main.prepend(box);
    return true;
  };
  if (!place()) { let n = 0; const t = setInterval(() => { if (place() || ++n > 40) clearInterval(t); }, 100); }
}

/** A coloured strip on every finance page that is not in the sales books, so nobody captures into the wrong books. */
function bookBanner() {
  if (document.querySelector('.book-banner')) return;
  const place = () => {
    const main = document.querySelector('main') || document.querySelector('.page-head');
    if (!main) return false;
    const el = document.createElement('div');
    el.className = 'book-banner no-print';
    el.style.cssText = 'margin:0 0 14px;padding:8px 14px;border-radius:10px;font-size:13px;font-weight:600;display:flex;gap:8px;align-items:center;'
      + (BOOK === 'trust' ? 'background:#e8f1fb;color:#174a7c;border:1px solid #b9d3ef' : 'background:#eef7ee;color:#22543d;border:1px solid #bfdcc4');
    el.textContent = (BOOK === 'trust' ? '🛡 ' : '🏠 ') + BOOKS[BOOK] + (BOOK === 'trust' ? ' — money held for landlords and tenants. Kept completely separate from the agency books.' : ' — separate from the sales books. Nothing here mixes with sales.');
    const head = document.querySelector('.page-head');
    if (head) head.parentNode.insertBefore(el, head); else main.prepend(el);
    return true;
  };
  if (!place()) { let n = 0; const t = setInterval(() => { if (place() || ++n > 40) clearInterval(t); }, 100); }
}

/**
 * Phone/tablet navigation: a ☰ button (outside the React tree, so re-renders never remove it) toggles the
 * sidebar drawer styled in ui.css. Tapping the backdrop or a link closes it.
 */
function mobileNav() {
  if (document.querySelector('.mnav-btn')) return;
  const btn = document.createElement('button');
  btn.className = 'mnav-btn';
  btn.type = 'button';
  btn.setAttribute('aria-label', 'Menu');
  const glyph = (open) => import('./icons.js').then((m) => { btn.innerHTML = m.icon(open ? 'x' : 'menu', 22); });
  glyph(false);
  const set = (open) => { document.body.classList.toggle('mnav-open', open); glyph(open); };
  btn.onclick = () => set(!document.body.classList.contains('mnav-open'));
  document.body.appendChild(btn);
  document.addEventListener('click', (e) => {
    if (!document.body.classList.contains('mnav-open') || btn.contains(e.target)) return; // taps on the icon inside count as the button
    const aside = document.querySelector('aside');
    if (!aside || !aside.contains(e.target) || e.target.closest('a')) set(false);
  });
}

/** The sidebar/topbar values every page's renderVals() passes through from state. */
export function shellVals(s) {
  return {
    navSections: s.navSections || [], roleLabel: s.roleLabel || '', userName: s.userName || '',
    userInitials: s.userInitials || '', onSignOut: s.onSignOut || signOut,
  };
}

export async function signOut(e) {
  if (e && e.preventDefault) e.preventDefault();
  await api('/auth/logout', { method: 'POST' }).catch(() => {});
  location.href = '/auth/Login.html';
}

export function applyLogoWidth(w) {
  window.__morenaLogoWidth = w;
  if (window.applyMorenaLogo) window.applyMorenaLogo();
}

// ---- Branding (sign-in panel + footer) ------------------------------------------------------

const hexToRgba = (hex, opacity) => {
  const n = parseInt(String(hex || '#000000').replace('#', ''), 16);
  return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${Math.max(0, Math.min(100, opacity ?? 100)) / 100})`;
};

/** {type, angle, stops:[{color, opacity, position}]} → CSS gradient. Stops without a position are spread evenly. */
export function gradientCss(g) {
  const stops = (g && g.stops && g.stops.length ? g.stops : [{ color: '#1c1a19', opacity: 100 }, { color: '#3a1420', opacity: 100 }]);
  const list = stops.map((s, i) => {
    const pos = s.position ?? (stops.length > 1 ? Math.round((i / (stops.length - 1)) * 100) : 0);
    return hexToRgba(s.color, s.opacity) + ' ' + pos + '%';
  });
  if (list.length === 1) list.push(list[0].replace(/ \d+%$/, ' 100%'));
  return g && g.type === 'radial' ? `radial-gradient(circle at center, ${list.join(', ')})` : `linear-gradient(${(g && g.angle) ?? 160}deg, ${list.join(', ')})`;
}

/** Style object for the sign-in page's right panel: gradient layered over the optional background image. */
export function loginPanelStyle(login) {
  const grad = gradientCss(login && login.gradient);
  return {
    flex: 1, position: 'relative', display: 'flex', alignItems: 'flex-end', padding: 56, boxSizing: 'border-box',
    background: login && login.image_url ? `${grad}, url("${login.image_url}") center / cover no-repeat` : grad,
    backgroundColor: '#1c1a19',
  };
}

/** "Morena CRM · v1.5.0 (build 20261009-1200) · © 2026 Morena Properties" */
export function footerText(b) {
  if (!b) return '';
  const v = b.version || {};
  return [b.system_name, v.number ? 'v' + v.number + (v.build ? ' · build ' + v.build : '') : null, '© ' + new Date().getFullYear() + ' ' + (b.company_name || '')]
    .filter(Boolean).join('  ·  ');
}

/** Footer under every signed-in page (outside the React tree, after <main>). */
function mountFooter(settings) {
  const main = document.querySelector('main');
  if (!main || document.querySelector('.app-footer')) return;
  const f = document.createElement('footer');
  f.className = 'app-footer';
  f.textContent = footerText(settings);
  // The agency's logo is in the sidebar; the platform's own mark sits quietly here.
  const by = document.createElement('a');
  by.className = 'app-powered';
  by.href = 'https://morenacrm.co.za';
  by.target = '_blank';
  by.rel = 'noopener';
  by.innerHTML = '<span>Powered by</span><img src="/assets/logo.png" alt="Morena CRM">';
  f.appendChild(by);
  main.parentElement.appendChild(f);
}

export function param(name) {
  return new URLSearchParams(location.search).get(name);
}

// ---- Formatting -----------------------------------------------------------------------------

/** 2450000 → "2,450,000" (pages put the "R" in the template). */
export function money(n) {
  return n == null ? '—' : Math.round(Number(n)).toLocaleString('en-US');
}

/** 48200000 → "R 48.2m", 1360900 → "R 1.36m", 894200 → "R 894k". */
export function randShort(n, space = true) {
  const v = Number(n) || 0;
  const s = space ? 'R ' : 'R';
  if (Math.abs(v) >= 1e7) return s + trim((v / 1e6).toFixed(1)) + 'm';
  if (Math.abs(v) >= 1e6) return s + trim((v / 1e6).toFixed(2)) + 'm';
  if (Math.abs(v) >= 1e3) return s + Math.round(v / 1e3) + 'k';
  return s + Math.round(v);
}

/** Number without "R": 21400000 → "21.4m". */
export function short(n) {
  return randShort(n, false).slice(1);
}

function trim(s) {
  return s.replace(/\.?0+$/, '');
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];

function toDate(v) {
  if (!v) return null;
  // "YYYY-MM-DD" is a calendar date — don't let the timezone shift it.
  return /^\d{4}-\d{2}-\d{2}$/.test(v) ? new Date(v + 'T00:00:00') : new Date(v);
}

/** "30 Oct 2026" */
export function date(v, fallback = '—') {
  const d = toDate(v);
  return d ? d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() : fallback;
}

/** "20–24 Oct 2026" / "9 Oct 2026" / "28 Sept – 2 Oct 2026" */
export function dateRange(a, b) {
  const x = toDate(a), y = toDate(b);
  if (!y || x.getTime() === y.getTime()) return date(a);
  if (x.getMonth() === y.getMonth() && x.getFullYear() === y.getFullYear()) return x.getDate() + '–' + date(b);
  return x.getDate() + ' ' + MONTHS[x.getMonth()] + ' – ' + date(b);
}

function daysAgo(d) {
  const start = (t) => new Date(t.getFullYear(), t.getMonth(), t.getDate());
  return Math.round((start(new Date()) - start(d)) / 86400000);
}

/** "Today", "Yesterday", "4 days ago", "2 weeks ago" */
export function ago(v) {
  const d = toDate(v);
  if (!d) return '—';
  const n = daysAgo(d);
  if (n <= 0) return 'Today';
  if (n === 1) return 'Yesterday';
  if (n < 7) return n + ' days ago';
  if (n < 30) { const w = Math.floor(n / 7); return w + (w === 1 ? ' week ago' : ' weeks ago'); }
  return date(v);
}

/** "Today, 09:40" / "Yesterday, 16:12" / "3 days ago" */
export function when(v) {
  const d = toDate(v);
  if (!d) return '—';
  const n = daysAgo(d);
  const hm = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
  if (n <= 0) return 'Today, ' + hm;
  if (n === 1) return 'Yesterday, ' + hm;
  return ago(v);
}

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
/** Future-aware: "Today 09:00", "Tomorrow 10:30", "Fri 12 Oct 14:00", "Yesterday 16:00", "3 Oct 09:00". */
export function due(v) {
  const d = toDate(v);
  if (!d) return '—';
  const n = daysAgo(d);
  const hm = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
  if (n === 0) return 'Today ' + hm;
  if (n === -1) return 'Tomorrow ' + hm;
  if (n === 1) return 'Yesterday ' + hm;
  if (n < 0 && n > -7) return DAYS[d.getDay()] + ' ' + d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + hm;
  return d.getDate() + ' ' + MONTHS[d.getMonth()] + (d.getFullYear() !== new Date().getFullYear() ? ' ' + d.getFullYear() : '') + ' ' + hm;
}

// ---- Badges & tones -------------------------------------------------------------------------

export const TONES = {
  ok: ['#eaf3ee', '#2f7d5a'],
  warn: ['#fbf3e3', '#c07c1e'],
  danger: ['#f5e9e9', '#b42318'],
  info: ['#eef0fb', '#3b4cca'],
  brand: ['#f1ede9', 'var(--maroon)'],
  muted: ['#f1ede9', '#6b6660'],
};
/**
 * The agency's brand colour as a real value, for things that can't read CSS variables (Chart.js, maps, colour inputs,
 * e-mail HTML). name: --maroon | --maroon-dark | --maroon-light; alpha gives rgba().
 */
export function brandColor(name = '--maroon', alpha) {
  const v = getComputedStyle(document.documentElement).getPropertyValue(name).trim()
    || { '--maroon': '#7a1528', '--maroon-dark': '#561020', '--maroon-light': '#c23552' }[name] || '#7a1528';
  const m = /^#([0-9a-f]{6})$/i.exec(v);
  if (alpha == null || !m) return v;
  const n = parseInt(m[1], 16);
  return `rgba(${n >> 16}, ${(n >> 8) & 255}, ${n & 255}, ${alpha})`;
}

export const TONE_TEXT = { up: '#2f7d5a', down: '#b42318', neutral: '#6b6660', warn: '#c07c1e', ok: '#2f7d5a', danger: '#b42318', brand: 'var(--maroon)' };

export function badge(tone, extra = {}) {
  const [bg, color] = TONES[tone] || TONES.muted;
  return { fontSize: 11.5, fontWeight: 700, padding: '3px 10px', borderRadius: 999, background: bg, color, ...extra };
}

/** Badge for a pipeline stage, derived from the stage's admin-chosen colour. */
export function stageBadge(hex, extra = {}) {
  if (!hex) return badge('muted', extra);
  const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
  const light = (0.299 * r + 0.587 * g + 0.114 * b) > 170;
  if (light) return badge('muted', extra);
  const mix = (c) => Math.round(c * 0.1 + 255 * 0.9);
  return { fontSize: 11.5, fontWeight: 700, padding: '3px 10px', borderRadius: 999, background: `rgb(${mix(r)},${mix(g)},${mix(b)})`, color: hex, ...extra };
}

/** [label, tone] per status key, per entity. */
export const STATUS = {
  lead: { new: ['New', 'info'], contacted: ['Contacted', 'warn'], qualified: ['Qualified', 'ok'], converted: ['Converted', 'brand'], lost: ['Lost', 'danger'] },
  listing: { active: ['Active', 'ok'], under_offer: ['Under Offer', 'brand'], sold: ['Sold', 'muted'] },
  commission: { paid: ['Paid', 'ok'], pending: ['Pending', 'warn'] },
  contract: { active: ['Active', 'ok'], renewal_due: ['Renewal due', 'warn'], probation: ['Probation', 'info'], terminated: ['Terminated', 'danger'] },
  staff: { active: ['Active', 'ok'], on_leave: ['On Leave', 'warn'], terminated: ['Terminated', 'danger'] },
  link: { uploaded: ['Uploaded — needs filing', 'warn'], filed: ['Filed', 'ok'], awaiting_client: ['Awaiting client', 'muted'], expired: ['Expired', 'danger'] },
  user: { active: ['Active', 'ok'], invited: ['Invited', 'warn'], suspended: ['Suspended', 'danger'] },
  cert: { compliant: ['Compliant', 'ok'], behind: ['CPD behind', 'warn'], pending: ['Registration pending', 'danger'] },
  course: { complete: ['Complete', 'ok'], in_progress: ['In progress', 'warn'], not_started: ['Not started', 'muted'] },
  item: { required: ['Required', 'warn'], uploaded: ['Uploaded', 'ok'], filed: ['Filed', 'ok'] },
};

/** status('lead', 'new') → { label: 'New', style: {...badge} } */
export function status(kind, key, extra) {
  const [label, tone] = (STATUS[kind] && STATUS[kind][key]) || [key, 'muted'];
  return { label, style: badge(tone, extra), tone };
}

export const ROLE_LABELS = {
  admin: 'Administrator', branch_manager: 'Branch Manager', hr: 'HR Staff', finance: 'Finance', agent: 'Sales Agent',
  landlord: 'Landlord (portal)', tenant: 'Tenant (portal)',
};

export const bar = (pct, color = 'var(--maroon)', extra = {}) => ({ width: Math.max(0, Math.min(100, pct)) + '%', height: '100%', borderRadius: 4, background: color, ...extra });

// ---- Toast ----------------------------------------------------------------------------------

export function toast(message, tone = 'ok') {
  const [bg, color] = TONES[tone] || TONES.ok;
  const el = document.createElement('div');
  el.textContent = message;
  Object.assign(el.style, {
    position: 'fixed', right: '24px', bottom: '24px', zIndex: 10001, maxWidth: '380px',
    padding: '12px 16px', borderRadius: '10px', background: bg, color, border: '1px solid ' + color + '33',
    font: "600 13px 'Plus Jakarta Sans', sans-serif", boxShadow: '0 8px 24px rgba(28,26,25,0.12)',
  });
  document.body.appendChild(el);
  setTimeout(() => el.remove(), tone === 'danger' ? 6000 : 3200);
}

// ---- Modal form -----------------------------------------------------------------------------

/**
 * form({ title, intro?, submitLabel?, fields: [{ name, label, type?, options?, value?, required?, hint?, rows? }],
 *        onSubmit: async (values) => {...} })
 * type: text | number | email | date | password | textarea | select | file (multiple: true → File[]) | checkbox | lines (textarea → string[])
 *       | heading (a section title, not a field). half: true puts two fields side by side on wider screens.
 * wide: true makes the dialog wider (long forms).
 * options: [{ value, label }] for select. Resolves with onSubmit's result, or null if cancelled.
 * Server validation errors (ApiError.errors) are shown beneath the matching field.
 */
/**
 * AI assistant: draft text for a listing, lead or deal (POST /ai/draft), edit it, then copy it.
 * tasks: any of listing_description, listing_social, whatsapp, email, summary.
 */
/** Is this module in the agency's plan? (Always on the single-company CRM.) */
let PLAN = null;
export const hasModule = (key) => !PLAN || PLAN.modules.includes(key);

const AI_TASKS = { listing_description: 'Listing description', listing_social: 'Social media post', whatsapp: 'WhatsApp message', email: 'Email', summary: 'Summary & next best action' };
export async function aiDraft(subject, id, tasks) {
  const out = await form({ title: 'AI assistant', submitLabel: 'Write it', wide: true,
    intro: 'Writes a first draft from what is in the system — check it before you send it.',
    fields: [{ name: 'task', label: 'What should it write?', type: 'select', value: tasks[0], options: tasks.map((t) => ({ value: t, label: AI_TASKS[t] })) },
      { name: 'instructions', label: 'Anything to add? (optional)', type: 'textarea', value: '', hint: 'e.g. "mention the show day on Sunday", "more formal"' }],
    onSubmit: (v) => api('/ai/draft', { method: 'POST', body: { subject, id, task: v.task, instructions: v.instructions || null } }) });
  if (!out) return;
  await form({ title: AI_TASKS[out.task] + ' — draft', submitLabel: 'Copy', wide: true, intro: 'Edit as you like, then copy it.',
    fields: [{ name: 'text', label: 'Draft', type: 'textarea', value: out.text, rows: 12 }],
    onSubmit: async (v) => { try { await navigator.clipboard.writeText(v.text); toast('Copied'); } catch { toast('Select the text and copy it', 'warn'); } return true; } });
}

export function form({ title, intro, fields, submitLabel = 'Save', onSubmit, wide = false }) {
  return new Promise((resolve) => {
    const css = {
      label: 'display:block;font-size:12px;font-weight:600;color:#6b6660;margin-bottom:5px',
      input: 'width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #e8e3e0;border-radius:8px;font-family:inherit;font-size:13.5px;background:#fff;color:#1c1a19',
    };
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;inset:0;z-index:10000;background:rgba(28,26,25,0.45);display:flex;align-items:flex-start;justify-content:center;padding:6vh 16px;overflow-y:auto;font-family:"Plus Jakarta Sans",sans-serif';
    const box = document.createElement('form');
    box.noValidate = true;
    box.style.cssText = 'width:100%;max-width:' + (wide ? 640 : 480) + 'px;background:#fff;border-radius:14px;padding:24px;box-shadow:0 20px 50px rgba(28,26,25,0.25);color:#1c1a19';
    box.innerHTML = `<div style="font-size:17px;font-weight:700;margin-bottom:${intro ? 6 : 18}px"></div>` +
      (intro ? '<div style="font-size:13px;color:#6b6660;margin-bottom:18px;white-space:pre-line;line-height:1.55"></div>' : '');
    box.firstChild.textContent = title;
    if (intro) box.children[1].textContent = intro;

    const errEls = {};
    const inputs = {};
    const grid = document.createElement('div');
    grid.style.cssText = 'display:flex;flex-wrap:wrap;column-gap:12px';
    box.appendChild(grid);
    for (const f of fields) {
      const wrap = document.createElement('div');
      wrap.style.cssText = 'margin-bottom:14px;min-width:0;flex:' + (f.half ? '1 1 190px' : '1 1 100%');
      const type = f.type || 'text';
      if (type === 'heading') {
        wrap.style.cssText = 'flex:1 1 100%;margin:6px 0 10px;padding-top:12px;border-top:1px solid #f1ede9;font-size:12px;font-weight:700;letter-spacing:0.05em;text-transform:uppercase;color:var(--maroon)';
        if (!grid.children.length) { wrap.style.borderTop = 'none'; wrap.style.paddingTop = '0'; wrap.style.marginTop = '0'; }
        wrap.textContent = f.label;
        grid.appendChild(wrap);
        continue;
      }
      let input;
      if (type === 'select') {
        input = document.createElement('select');
        for (const o of f.options || []) {
          const opt = document.createElement('option');
          opt.value = o.value ?? '';
          opt.textContent = o.label;
          if (String(o.value) === String(f.value ?? '')) opt.selected = true;
          input.appendChild(opt);
        }
      } else if (type === 'checks') { // several tick boxes → array of the ticked values
        input = document.createElement('div');
        input.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px 16px;padding:4px 0';
        for (const o of f.options || []) {
          const l = document.createElement('label');
          l.style.cssText = 'display:flex;align-items:center;gap:6px;font-size:13px';
          const c = document.createElement('input');
          c.type = 'checkbox';
          c.value = o.value;
          if (typeof o.value === 'number') c.dataset.num = '1';
          c.checked = (f.value || []).map(String).includes(String(o.value));
          l.appendChild(c);
          l.appendChild(document.createTextNode(o.label));
          input.appendChild(l);
        }
      } else if (type === 'textarea' || type === 'lines') {
        input = document.createElement('textarea');
        input.rows = f.rows || 4;
        input.value = Array.isArray(f.value) ? f.value.join('\n') : (f.value ?? '');
      } else {
        input = document.createElement('input');
        input.type = type;
        if (type === 'checkbox') input.checked = !!f.value;
        else if (type !== 'file') input.value = f.value ?? '';
        if (f.accept) input.accept = f.accept;
        if (f.multiple) input.multiple = true;
        if (f.step) input.step = f.step;
      }
      input.name = f.name;
      if (type === 'checkbox') {
        const l = document.createElement('label');
        l.style.cssText = 'display:flex;align-items:center;gap:8px;font-size:13.5px';
        l.appendChild(input);
        l.appendChild(document.createTextNode(f.label));
        wrap.appendChild(l);
      } else {
        const l = document.createElement('label');
        l.style.cssText = css.label;
        l.textContent = f.label + (f.required ? ' *' : '');
        if (type !== 'checks') input.style.cssText = css.input;
        wrap.appendChild(l);
        wrap.appendChild(input);
      }
      if (f.hint) {
        const h = document.createElement('div');
        h.style.cssText = 'font-size:11.5px;color:#6b6660;margin-top:4px';
        h.textContent = f.hint;
        wrap.appendChild(h);
      }
      const err = document.createElement('div');
      err.style.cssText = 'font-size:12px;color:#b42318;margin-top:4px;display:none';
      wrap.appendChild(err);
      errEls[f.name] = err;
      inputs[f.name] = { el: input, f };
      grid.appendChild(wrap);
    }

    const general = document.createElement('div');
    general.style.cssText = 'font-size:12.5px;color:#b42318;margin:-4px 0 12px;display:none';
    box.appendChild(general);
    const actions = document.createElement('div');
    actions.style.cssText = 'display:flex;gap:10px;justify-content:flex-end;margin-top:6px';
    actions.innerHTML =
      '<button type="button" style="padding:10px 18px;border:1px solid #e8e3e0;border-radius:10px;background:#fff;color:#1c1a19;font-weight:600;font-size:13.5px;font-family:inherit;cursor:pointer">Cancel</button>' +
      '<button type="submit" style="padding:10px 18px;border:none;border-radius:10px;background:var(--maroon);color:#fff;font-weight:700;font-size:13.5px;font-family:inherit;cursor:pointer"></button>';
    actions.lastChild.textContent = submitLabel;
    box.appendChild(actions);
    overlay.appendChild(box);
    document.body.appendChild(overlay);
    const first = box.querySelector('input,select,textarea');
    if (first) first.focus();

    const close = (v) => { overlay.remove(); document.removeEventListener('keydown', onKey); resolve(v); };
    const onKey = (e) => { if (e.key === 'Escape') close(null); };
    document.addEventListener('keydown', onKey);
    actions.firstChild.onclick = () => close(null);
    overlay.addEventListener('mousedown', (e) => { if (e.target === overlay) close(null); });

    box.onsubmit = async (e) => {
      e.preventDefault();
      Object.values(errEls).forEach((el) => { el.style.display = 'none'; });
      general.style.display = 'none';
      const values = {};
      let missing = false;
      for (const [name, { el, f }] of Object.entries(inputs)) {
        const t = f.type || 'text';
        let v = t === 'checks' ? [...el.querySelectorAll('input:checked')].map((c) => (c.dataset.num ? Number(c.value) : c.value))
          : t === 'checkbox' ? el.checked : t === 'file' ? (f.multiple ? (el.files.length ? [...el.files] : null) : (el.files[0] || null))
          : t === 'lines' ? el.value.split('\n').map((s) => s.trim()).filter(Boolean)
          : t === 'number' ? (el.value === '' ? null : Number(el.value)) : el.value.trim();
        if (v === '' ) v = null;
        if (f.required && (v === null || (Array.isArray(v) && !v.length))) {
          errEls[name].textContent = 'Required';
          errEls[name].style.display = 'block';
          missing = true;
        }
        values[name] = v;
      }
      if (missing) return;
      const submit = actions.lastChild;
      submit.disabled = true;
      submit.style.opacity = '0.6';
      try {
        close(await onSubmit(values));
      } catch (err) {
        submit.disabled = false;
        submit.style.opacity = '1';
        let placed = false;
        for (const [k, msgs] of Object.entries(err.errors || {})) {
          const key = k.split('.')[0];
          if (errEls[key]) { errEls[key].textContent = msgs[0]; errEls[key].style.display = 'block'; placed = true; }
        }
        if (!placed) { general.textContent = err.message || 'Something went wrong'; general.style.display = 'block'; }
      }
    };
  });
}

/** Build FormData from a values object, skipping nulls (files are appended as-is). */
export function formData(values) {
  const fd = new FormData();
  for (const [k, v] of Object.entries(values)) {
    if (v === null || v === undefined) continue;
    if (typeof v === 'boolean') fd.append(k, v ? '1' : '0');
    else fd.append(k, v);
  }
  return fd;
}

/** Cached option lists for form selects. */
const lookups = {};
export function options(kind) {
  const load = {
    agents: async () => (await api('/staff?department=sales&status=active&per_page=200')).data.map((s) => ({ value: s.id, label: s.name })),
    staff: async () => (await api('/staff?status=active&per_page=200')).data.map((s) => ({ value: s.id, label: s.name })),
    branches: async () => (await api('/branches')).data.map((b) => ({ value: b.id, label: b.name })),
    stages: async () => (await api('/pipeline-stages')).data.map((s) => ({ value: s.id, label: s.name })),
    categories: async () => (await api('/document-categories')).data.map((c) => ({ value: c.id, label: c.name })),
  }[kind];
  return (lookups[kind] ??= load());
}

export const LEAD_SOURCES = [
  { value: 'website', label: 'Website' }, { value: 'referral', label: 'Referral' }, { value: 'walk_in', label: 'Walk-in' },
  { value: 'whatsapp', label: 'WhatsApp' }, { value: 'portal', label: 'Portals (Property24/P24)' },
  { value: 'business_card', label: 'Digital business card' },
  { value: 'valuation', label: 'Home valuation (Insights)' },
  { value: 'showday', label: 'Show day sign-in' },
];

// ---- Delete into the Archive -----------------------------------------------------------------

/**
 * deleteRecords({ type, ids, what }) — the one way records are deleted. Shows everything that will be removed with it
 * (counts per kind of record, warnings), asks for a reason, and for finance records also asks the admin to type DELETE
 * and enter a code emailed to them. Nothing is lost: the deletion goes to Admin → Archive and can be restored.
 * Resolves with the archive batch, or null if cancelled.
 */
export async function deleteRecords({ type, ids, what }) {
  const p = await run(() => api('/archive/preview', { method: 'POST', body: { type, ids } }));
  if (!p) return null;
  const lines = p.tables.map((t) => '• ' + t.count + ' ' + t.label).join('\n');
  const intro = 'This will delete ' + (what || p.names.join(', ')) + ' and everything that belongs to it:\n\n' + lines
    + (p.links ? '\n• ' + p.links + ' other record' + (p.links === 1 ? '' : 's') + ' will just lose the link to it' : '')
    + (p.warnings.length ? '\n\nPlease note: ' + p.warnings.join('\nPlease note: ') : '')
    + '\n\nIt is moved to the Archive (Admin → Archive) and can be restored — with the same IDs and links — at any time.';
  return confirmDeletion({ title: 'Delete ' + (what || 'this'), intro, secure: p.secure, purpose: 'delete:' + type,
    send: (extra) => api('/archive/delete', { method: 'POST', body: { type, ids, ...extra } }) });
}

/** Shared by deleteRecords and the clean-up / finance reset pages. */
export async function confirmDeletion({ title, intro, secure, purpose, send }) {
  const first = await form({ title, intro, submitLabel: secure ? 'Next — email me a code' : 'Delete', wide: true,
    fields: [
      { name: 'reason', label: 'Reason (kept in the Archive)', type: 'textarea', rows: 2, required: true, hint: 'e.g. Duplicate, test data, captured in error' },
      ...(secure ? [{ name: 'confirm', label: 'Type DELETE to confirm', required: true, hint: 'In capitals.' }] : []),
    ],
    onSubmit: async (v) => {
      if (secure) {
        if (v.confirm !== 'DELETE') { const e = new Error('Type DELETE in capitals to confirm.'); e.errors = { confirm: ['Type DELETE in capitals to confirm.'] }; throw e; }
        const sent = await api('/archive/code', { method: 'POST', body: { purpose } });
        return { ...v, sent_to: sent.sent_to };
      }
      return send({ reason: v.reason });
    } });
  if (!first || !secure) { if (first) toast('Deleted — it is in the Archive if you need it back'); return first; }
  const out = await form({ title: 'Enter the code', intro: 'We emailed a 6-digit code to ' + first.sent_to + '. It is valid for 10 minutes.', submitLabel: 'Delete',
    fields: [{ name: 'code', label: 'Code', required: true }],
    onSubmit: (v) => send({ reason: first.reason, confirm: 'DELETE', code: String(v.code).replace(/\D/g, '') }) });
  if (out) toast('Deleted — it is in the Archive if you need it back');
  return out;
}
