// Platform console (our staff): sign-in, layout and router. Pages are in pages-*.js; building blocks in core.js.
import { $, $$, api, bind, can, field, flash, go, html, icon, initials, loading, on, onSignedOut, put, run, skyline, state } from './core.js?v=3';
import * as home from './pages-home.js?v=3';
import * as agencies from './pages-agencies.js?v=3';
import * as revenue from './pages-revenue.js?v=3';
import * as growth from './pages-growth.js?v=3';
import * as system from './pages-system.js?v=3';
import * as website from './pages-website.js?v=3';

const app = $('#app');

// ---- sign in --------------------------------------------------------------------------------------------------

const art = html`<aside class="login-art"><img src="../assets/logo.png" alt="Morena CRM"><div class="mid"><span class="kick">Platform console</span><h2>Every agency, one place to run it.</h2>
  <p>Sign-ups, subscriptions, support and system health for the whole Morena CRM platform.</p>
  <ul><li>${icon('building')} Agencies and their workspaces</li><li>${icon('line-chart')} Revenue, invoices and collections</li><li>${icon('shield')} Protected by two-factor sign-in</li></ul></div><footer>For Morena CRM staff only. Every action is recorded.</footer>${skyline}</aside>`;

function screen(title, lead, body) {
  put(app, html`<div class="login">${art}<main class="login-form"><div class="login-mob"><img src="../assets/logo.png" alt="Morena CRM"></div><form novalidate><h1>${title}</h1><p class="lead">${lead}</p>${body}</form></main></div>`);
  return $('form', app);
}

function login(email = '', note = '') {
  document.title = 'Sign in · ' + state.product + ' Console';
  const form = screen('Welcome back', 'Sign in to the platform console.', html`${note ? html`<div class="callout info" style="margin-bottom:20px">${note}</div>` : ''}${field({ name: 'email', label: 'Email', type: 'email', value: email, required: true, auto: 'username' })}${field({ name: 'password', label: 'Password', type: 'password', required: true, auto: 'current-password' })}
    <button type="submit" class="btn primary block">Continue</button><p class="form-msg" role="alert" style="margin-top:14px"></p><p class="muted small" style="margin-top:22px">Can’t sign in? Ask an owner to reset your password or two-factor under Team.</p>`);
  bind(form, async (v) => ({ v, out: await api('login', { method: 'POST', body: v }) }), ({ v, out }) => (out.ok ? enter(out) : code(v, out)));
  form.elements[email ? 'password' : 'email'].focus();
}

function code(cred, info) {
  const setup = !!info.needs_setup;
  const form = screen(setup ? 'Secure your account' : 'Enter your code', setup ? 'Two-factor sign-in protects every agency on the platform. You only set it up once.' : 'Open your authenticator app and type the 6-digit code for ' + state.product + '.', html`
    ${setup ? html`<ol class="steps"><li><span>Install <b>Google Authenticator</b> or <b>Microsoft Authenticator</b> on your phone.</span></li><li><span>Scan this code with it, or type the key <b class="mono" style="overflow-wrap:anywhere">${info.secret}</b>.</span></li></ol><div class="qr" id="qr"></div><ol class="steps" style="counter-reset:s 2"><li><span>Type the 6 digits the app shows.</span></li></ol>` : ''}
    <div class="otp" role="group" aria-label="6-digit code">${[0, 1, 2, 3, 4, 5].map((i) => html`<input inputmode="numeric" maxlength="1" aria-label="Digit ${i + 1}" ${i === 0 ? html`autocomplete="one-time-code"` : html`autocomplete="off"`}>`)}</div>
    <button type="submit" class="btn primary block">${setup ? 'Finish and sign in' : 'Sign in'}</button><p class="form-msg" role="alert" style="margin-top:14px"></p><p style="margin-top:20px"><button type="button" class="link" id="back">Use another account</button></p>`);
  if (setup) drawQr(info.uri);
  const boxes = $$('.otp input', form);
  const set = (text, at) => { [...text.replace(/\D/g, '')].slice(0, 6 - at).forEach((c, i) => { boxes[at + i].value = c; }); const next = boxes.find((b) => !b.value); (next || boxes[5]).focus(); if (!next) form.requestSubmit(); };
  boxes.forEach((b, i) => {
    b.addEventListener('input', () => { const t = b.value; b.value = ''; if (t) set(t, i); });
    b.addEventListener('paste', (e) => { e.preventDefault(); set((e.clipboardData || window.clipboardData).getData('text'), 0); });
    b.addEventListener('keydown', (e) => { if (e.key === 'Backspace') { e.preventDefault(); if (b.value) b.value = ''; else if (i) { boxes[i - 1].value = ''; boxes[i - 1].focus(); } } if (e.key === 'ArrowLeft' && i) boxes[i - 1].focus(); if (e.key === 'ArrowRight' && i < 5) boxes[i + 1].focus(); });
    b.addEventListener('focus', () => b.select());
  });
  // The first box takes a code filled in by the phone or a password manager.
  boxes[0].removeAttribute('maxlength');
  let busy = false;
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (busy) return;
    const c = boxes.map((b) => b.value).join('');
    const msg = $('.form-msg', form), btn = $('button[type=submit]', form);
    if (c.length < 6) { msg.textContent = 'Enter all 6 digits.'; return; }
    busy = true; btn.disabled = true; msg.textContent = '';
    try { enter(await api('login', { method: 'POST', body: { ...cred, code: c } })); } catch (err) { msg.textContent = err.message; boxes.forEach((b) => { b.value = ''; }); boxes[0].focus(); busy = false; btn.disabled = false; }
  });
  $('#back', form).onclick = () => login();
  boxes[0].focus();
}

function drawQr(text) {
  const draw = () => { const q = window.qrcode(0, 'M'); q.addData(text); q.make(); const el = $('#qr'); if (el) el.innerHTML = q.createSvgTag({ cellSize: 4, margin: 0, scalable: true }); };
  if (window.qrcode) return draw();
  const s = document.createElement('script');
  s.src = '../assets/vendor/qrcode.js';
  s.onload = draw;
  document.head.appendChild(s);
}

function enter(out) {
  Object.assign(state, { me: out.user, product: out.product, domain: out.domain, version: out.version });
  shell();
  route();
}

// ---- layout ----------------------------------------------------------------------------------------------------

const NAV = [
  ['', [['dashboard', 'Dashboard', 'dashboard']]],
  ['Agencies', [['agencies', 'All agencies', 'building'], ['new-agency', 'New agency', 'plus-circle', 'agencies']]],
  ['Revenue', [['invoices', 'Invoices', 'receipt'], ['payments', 'Payments', 'payments'], ['collections', 'Collections', 'wallet'], ['packages', 'Packages', 'tag']]],
  ['Growth', [['leads', 'Sales leads', 'leads'], ['messages', 'Messages', 'mail']]],
  ['Website', [['blog', 'Blog', 'library'], ['help', 'Help centre', 'documents'], ['careers', 'Careers', 'certifications'], ['status', 'Status page', 'meter']]],
  ['Platform', [['system', 'System', 'database'], ['activity', 'Activity log', 'audit'], ['team', 'Team', 'team'], ['settings', 'Settings', 'settings']]],
];

const PAGES = {
  dashboard: home.dashboard, account: home.account,
  agencies: (r, id, tab) => (id ? agencies.agency(r, id, tab) : agencies.list(r)), 'new-agency': agencies.create,
  invoices: revenue.invoices, payments: revenue.payments, collections: revenue.collections, packages: (r, id) => (id ? revenue.packageForm(r, id) : revenue.packages(r)),
  leads: (r, id) => (id === 'new' ? growth.leadNew(r) : id ? growth.lead(r, id) : growth.leads(r)), messages: growth.messages,
  blog: website.blog, help: website.help, careers: website.careers, status: website.status,
  system: system.system, activity: system.activity, team: system.team, settings: system.settings,
};

function shell() {
  const me = state.me;
  put(app, html`<div class="shell"><aside class="side" aria-label="Console"><a class="side-brand" href="#/dashboard"><img src="../assets/logo.png" alt="${state.product}"><span>Platform console</span></a>
    <nav class="side-nav">${NAV.map(([title, items]) => html`${title ? html`<h3>${title}</h3>` : ''}${items.filter((x) => !x[3] || can(x[3])).map(([k, l, ic]) => html`<a href="#/${k}" data-nav="${k}">${icon(ic)}<span>${l}</span></a>`)}`)}</nav>
    <div class="side-user"><a class="avatar" href="#/account" aria-label="Your account">${initials(me.name)}</a><a class="who" href="#/account"><b>${me.name}</b><small>${me.role}</small></a><button type="button" class="icon-btn" id="out" aria-label="Sign out">${icon('arrow-right')}</button></div></aside>
    <button type="button" class="scrim" aria-label="Close menu"></button>
    <div class="main"><header class="top"><button type="button" class="icon-btn burger" aria-label="Menu" aria-expanded="false">${icon('menu')}</button><nav class="crumbs" aria-label="Breadcrumb"></nav>
      <div class="search" role="search">${icon('search')}<input type="search" placeholder="Search agencies, invoices, posts" aria-label="Search" autocomplete="off"><div class="search-out hide"></div></div></header><main class="page" id="page"></main></div></div>`);
  const nav = (open) => { document.documentElement.classList.toggle('nav-open', open); $('.burger').setAttribute('aria-expanded', String(open)); };
  $('.burger').onclick = () => nav(true);
  $('.scrim').onclick = () => nav(false);
  on($('.side'), 'click', 'a', () => nav(false));
  $('.shell').addEventListener('keydown', (e) => { if (e.key === 'Escape') nav(false); });
  $('#out').onclick = async () => { await run(() => api('logout', { method: 'POST' })); state.me = null; nav(false); login(); };
  search();
}

function search() {
  const box = $('.search'), input = $('input', box), out = $('.search-out', box);
  let timer, n = 0;
  const hide = () => out.classList.add('hide');
  input.addEventListener('input', () => {
    clearTimeout(timer);
    const q = input.value.trim();
    if (q.length < 2) return hide();
    timer = setTimeout(async () => {
      const mine = ++n;
      const d = await run(() => api('search?q=' + encodeURIComponent(q)));
      if (!d || mine !== n) return;
      put(out, d.results.length ? d.results.map((r) => html`<a href="${r.href}"><span class="dot brand">${icon(r.icon)}</span><span><b>${r.title}</b><small>${r.sub || ''}</small></span><span class="kind">${r.kind}</span></a>`) : html`<div class="empty" style="padding:20px">Nothing found for “${q}”.</div>`);
      out.classList.remove('hide');
    }, 220);
  });
  box.addEventListener('keydown', (e) => {
    const links = $$('a', out), i = links.findIndex((a) => a.classList.contains('on'));
    if (e.key === 'Escape') { input.value = ''; hide(); }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); links.forEach((a) => a.classList.remove('on')); const k = links[(i + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length]; if (k) k.classList.add('on'); }
    if (e.key === 'Enter' && links.length) go((links[i] || links[0]).getAttribute('href'));
  });
  window.addEventListener('hashchange', () => { input.value = ''; hide(); });
  document.addEventListener('click', (e) => { if (!box.contains(e.target)) hide(); });
}

/** Where we are: [label, hash] … the last one is the page itself. */
export function crumbs(...list) {
  const el = $('.crumbs');
  if (!el) return;
  put(el, list.map(([l, h], i) => (i < list.length - 1 ? html`<a href="${h}">${l}</a><span class="sep">/</span>` : html`<b>${l}</b>`)));
  document.title = list[list.length - 1][0] + ' · ' + state.product + ' Console';
}

// ---- router -----------------------------------------------------------------------------------------------------

let turn = 0;
export async function route() {
  if (!state.me) return start();
  const mine = ++turn;
  let [, page, id, tab] = (location.hash.split('?')[0] || '#/dashboard').split('/');
  if (page === 'tenants') page = 'agencies'; // old links
  if (page === 'tenant') { page = 'agencies'; }
  const fn = PAGES[page] || PAGES.dashboard;
  if (!PAGES[page]) page = 'dashboard';
  const key = page === 'new-agency' ? 'new-agency' : page;
  $$('[data-nav]').forEach((a) => { a.classList.toggle('on', a.dataset.nav === key); if (a.dataset.nav === key) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
  const old = $('#page');
  const root = document.createElement('main');
  root.className = 'page';
  root.id = 'page';
  // Keep showing the old page until the new one has its data, then swap.
  const slow = setTimeout(() => { if (mine === turn && old.isConnected) put(old, loading); }, 350);
  try {
    await fn(root, id, tab);
    clearTimeout(slow);
    if (mine !== turn || !state.me) return;
    old.replaceWith(root);
    root.dispatchEvent(new Event('shown'));
    window.scrollTo(0, 0);
    const h = $('h1', root);
    if (h && !$('[autofocus]', root)) h.focus({ preventScroll: true });
  } catch (e) {
    clearTimeout(slow);
    if (mine !== turn || e.status === 401) return;
    put(old, html`<div class="card empty">${icon('alert')}<b>${e.status === 404 ? 'Not found' : 'This page could not be opened'}</b><p>${e.message}</p><p style="margin-top:14px"><button class="btn" id="again">Try again</button></p></div>`);
    $('#again', old).onclick = route;
  }
}
/** The current page again (after a change). */
export const reload = () => route();

/** Small number badges in the menu. */
export function badge(key, n) {
  const a = $(`[data-nav="${key}"]`);
  if (!a) return;
  const c = $('.count', a);
  if (c) c.remove();
  if (n) a.insertAdjacentHTML('beforeend', '<span class="count">' + Number(n) + '</span>');
}

async function start() {
  const res = await fetch('/platform/api/me', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => null);
  if (!res || !res.ok) return login();
  enter(await res.json());
}

onSignedOut(() => { if ($('.shell')) { document.documentElement.classList.remove('nav-open'); login('', 'You were signed out. Please sign in again.'); } });
window.addEventListener('hashchange', route);
window.addEventListener('error', (e) => { if (state.me && e.message) flash('Something went wrong on this page.', true); });
start();
