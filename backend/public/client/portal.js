// Mackenzie Bonds client portal: apply for a service (no account needed to start), then sign in or register to
// submit and follow the application — progress, documents, bank offers and messages with the consultant.
// Plain JavaScript; every action happens in the page (no browser pop-ups).
import * as I from '/client/intake.js';

const API = '/api/v1';
const app = document.getElementById('app');
const S = { info: null, me: undefined, wiz: null, view: null };

// ---- small helpers ----------------------------------------------------------------------------------------------------
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
const rand = (v) => (v === null || v === undefined || v === '' ? '—' : 'R ' + Math.round(Number(v)).toLocaleString('en-ZA').replace(/,/g, ' '));
const date = (v) => (v ? new Date(v).toLocaleDateString('en-ZA', { day: 'numeric', month: 'short', year: 'numeric' }) : '');
const when = (v) => (v ? new Date(v).toLocaleString('en-ZA', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '');
const size = (b) => (b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');
const initials = (n) => String(n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((x) => x[0].toUpperCase()).join('');
const cookie = (n) => decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith(n + '=')) || '').split('=')[1] || '');

const PATHS = {
  home: '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M9.5 21v-6h5v6"/>',
  calculator: '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M8 6h8M8 10h.01M12 10h.01M16 10h.01M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01M16 18h.01"/>',
  shield: '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>',
  payments: '<path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/>',
  wallet: '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>',
  building: '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M9 22v-4h6v4M8 6h.01M16 6h.01M12 6h.01M12 10h.01M12 14h.01M16 10h.01M16 14h.01M8 10h.01M8 14h.01"/>',
  courses: '<path d="M22 10 12 5 2 10l10 5 10-5Z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/>',
  user: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
  team: '<circle cx="9" cy="8" r="4"/><path d="M1 21a8 8 0 0 1 16 0"/><path d="M17 4a4 4 0 0 1 0 8M23 21a8 8 0 0 0-5-7.4"/>',
  listings: '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><circle cx="12" cy="14" r="2.5"/>',
  contracts: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M9 13h6M9 17h4"/>',
  check: '<path d="M20 6 9 17l-5-5"/>', upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>',
  file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
  trash: '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/>', x: '<path d="M18 6 6 18M6 6l12 12"/>',
  message: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
  phone: '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/>',
  mail: '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>',
  clock: '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>', pin: '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
  arrow: '<path d="M5 12h14M12 5l7 7-7 7"/>', back: '<path d="M19 12H5M12 19l-7-7 7-7"/>', lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
  bank: '<path d="M3 21h18M5 21V10M19 21V10M9 21V10M15 21V10M2 10l10-7 10 7"/>', info: '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
  spark: '<path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1"/>',
  whatsapp: '<path d="M3 21l1.65-4.8A9 9 0 1 1 8.3 19.7Z"/><path d="M9 10a.5.5 0 0 0 1 0V9a.5.5 0 0 0-1 0v1a5 5 0 0 0 5 5h1a.5.5 0 0 0 0-1h-1a.5.5 0 0 0 0 1"/>',
};
const icon = (n, size) => `<span class="ico" aria-hidden="true" style="--i:url(&quot;data:image/svg+xml,${encodeURIComponent(`<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'>${(PATHS[n] || PATHS.file).replace(/"/g, "'")}</svg>`)}&quot;)${size ? ';width:' + size + 'px;height:' + size + 'px' : ''}"></span>`;

function toast(msg, bad = false) {
  let box = $('#toasts');
  if (!box) { box = document.createElement('div'); box.id = 'toasts'; box.setAttribute('role', 'status'); document.body.appendChild(box); }
  const t = document.createElement('div');
  t.className = 'toast' + (bad ? ' bad' : '');
  t.textContent = msg;
  box.appendChild(t);
  setTimeout(() => t.remove(), 4200);
}

/** An in-page sheet (confirmations, small forms). Resolves with the clicked button's value. */
function sheet(html, onOpen) {
  return new Promise((resolve) => {
    const back = document.createElement('div');
    back.className = 'sheet-back';
    back.innerHTML = `<div class="sheet" role="dialog" aria-modal="true">${html}</div>`;
    const close = (v) => { back.remove(); document.removeEventListener('keydown', key); resolve(v); };
    const key = (e) => { if (e.key === 'Escape') close(null); };
    back.addEventListener('click', (e) => { if (e.target === back) close(null); const b = e.target.closest('[data-v]'); if (b) close(b.dataset.v); });
    document.addEventListener('keydown', key);
    document.body.appendChild(back);
    const first = back.querySelector('input, textarea, button');
    if (first) first.focus();
    if (onOpen) onOpen(back.firstElementChild, close);
  });
}
const confirmSheet = (title, text, ok = 'Yes', danger = false) => sheet(`<h3>${esc(title)}</h3><p class="muted" style="margin-top:8px">${esc(text)}</p>
  <div class="row" style="margin-top:20px;justify-content:flex-end"><button class="btn" data-v="">Cancel</button><button class="btn ${danger ? 'btn-danger' : 'btn-gold'}" data-v="yes">${esc(ok)}</button></div>`).then((v) => v === 'yes');

// ---- API --------------------------------------------------------------------------------------------------------------
function draftKey() {
  let k = '';
  try { k = localStorage.getItem('mb_key') || ''; } catch (e) { /* private mode */ }
  if (k.length < 32) {
    k = [...crypto.getRandomValues(new Uint8Array(24))].map((b) => b.toString(16).padStart(2, '0')).join('');
    try { localStorage.setItem('mb_key', k); } catch (e) { /* kept for this visit only */ }
  }
  return k;
}
const drafts = {
  get(slug) { try { return JSON.parse(localStorage.getItem('mb_drafts') || '{}')[slug] || null; } catch (e) { return null; } },
  set(slug, id) { try { const d = JSON.parse(localStorage.getItem('mb_drafts') || '{}'); if (id) d[slug] = id; else delete d[slug]; localStorage.setItem('mb_drafts', JSON.stringify(d)); } catch (e) { /* ignore */ } },
};

class ApiError extends Error {
  constructor(status, data) {
    const first = data && data.errors ? Object.values(data.errors)[0] : null;
    super((Array.isArray(first) ? first[0] : first) || (data && data.message) || 'Something went wrong. Please try again.');
    this.status = status; this.errors = (data && data.errors) || {};
  }
}
async function csrf() { await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' }); }
async function api(path, { method = 'GET', body, form, retry = true } = {}) {
  if (method !== 'GET' && !cookie('XSRF-TOKEN')) await csrf();
  const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Draft-Token': draftKey() };
  const x = cookie('XSRF-TOKEN');
  if (x) headers['X-XSRF-TOKEN'] = x;
  let payload;
  if (form) payload = form;
  else if (body !== undefined) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
  const res = await fetch(API + path, { method, headers, body: payload, credentials: 'same-origin' });
  if (res.status === 419 && retry) { await csrf(); return api(path, { method, body, form, retry: false }); }
  if (res.status === 204) return null;
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new ApiError(res.status, data);
  return data;
}

async function loadMe(force = false) {
  if (S.me !== undefined && !force) return S.me;
  try { S.me = (await api('/client/me')).user; } catch (e) { S.me = null; S.staff = e.status === 403; }
  return S.me;
}

// ---- layout -----------------------------------------------------------------------------------------------------------
function shell(body, active = '') {
  const c = S.info.company;
  const nav = S.me
    ? `<a href="#/home" class="${active === 'home' ? 'on' : ''}">My applications</a><a href="#/apply" class="${active === 'apply' ? 'on' : ''}">Apply</a><a href="#/tools" class="${active === 'tools' ? 'on' : ''}">Calculators</a><a href="#/profile" class="${active === 'profile' ? 'on' : ''}">${esc(S.me.name.split(' ')[0])}</a>`
    : `<a href="#/apply" class="${active === 'apply' ? 'on' : ''}">Apply</a><a href="#/tools" class="${active === 'tools' ? 'on' : ''}">Calculators</a><a href="#/" data-go="contact">Contact</a><a href="#/login" class="${active === 'login' ? 'on' : ''}">Sign in</a><a href="#/register" class="btn btn-gold btn-sm" style="color:#fff">Create account</a>`;
  app.innerHTML = `<header class="top"><div class="wrap">
      <a class="brand" href="#/" aria-label="${esc(c.name)} home"><img src="/assets/logo.png" alt="${esc(c.name)}"></a>
      <button class="burger" aria-label="Menu" aria-expanded="false" data-act="menu"><span></span></button>
      <nav aria-label="Main">${nav}</nav></div></header>
    <main id="main">${body}</main>
    <footer class="foot"><div class="wrap"><div class="row" style="gap:14px"><img src="/assets/logo-mark.png" alt=""><div><div class="strong" style="color:var(--ink)">${esc(c.name)}</div><div>${esc(c.compliance || '')}</div></div></div>
      <div class="row" style="gap:16px">${c.phone ? `<a href="tel:${esc(c.phone.replace(/\s/g, ''))}">${esc(c.phone)}</a>` : ''}${c.email ? `<a href="mailto:${esc(c.email)}">${esc(c.email)}</a>` : ''}<a href="/auth/Login.html">Staff sign-in</a></div></div></footer>`;
  window.scrollTo(0, 0);
}
function loading() { app.innerHTML = '<div class="loading"><span class="spin" aria-label="Loading"></span></div>'; }
const typeIcon = (k) => ({ individual: 'user', couple: 'team', estate_agent: 'listings', company: 'building', trust: 'shield', developer: 'building', attorney: 'contracts' }[k] || 'user');

// ---- home -------------------------------------------------------------------------------------------------------------
function serviceCards(list) {
  return `<div class="services">${list.map((s) => `<a class="service" href="#/apply/${esc(s.slug)}">
    <div class="badge-ico">${icon(s.icon || 'home')}</div><h3>${esc(s.name)}</h3><p>${esc(s.summary || '')}</p>
    ${s.turnaround ? `<div class="tiny muted">${icon('clock', 14)} ${esc(s.turnaround)}</div>` : ''}
    <div class="go">Start ${icon('arrow', 18)}</div></a>`).join('')}</div>`;
}
function home() {
  const c = S.info.company;
  shell(`<section class="hero"><div class="wrap">
      <div><span class="kicker">Bond origination · South Africa</span>
        <h1 style="margin-top:16px">Your bond, <span class="gold-text">approved</span> — without the paperwork chase.</h1>
        <p class="lead">${esc(c.welcome || '')}</p>
        <div class="row cta"><a class="btn btn-gold btn-lg" href="#/apply">Start an application ${icon('arrow', 18)}</a>
        ${S.me ? '<a class="btn btn-lg" href="#/home">My applications</a>' : '<a class="btn btn-lg" href="#/login">Track my application</a>'}</div>
        <p class="small muted" style="margin-top:14px">${icon('lock', 14)} Start without an account — you only sign in when you submit.</p></div>
      <div class="hero-card"><img class="logo" src="/assets/logo-full.png" alt="${esc(c.name)}">
        <div class="trust">
          <div>${icon('check')} No cost to you — the bank pays our fee</div>
          <div>${icon('bank')} One application, submitted to ${S.info.banks_count || 'all the major'} banks</div>
          <div>${icon('payments')} We negotiate your interest rate</div>
          <div>${icon('shield')} ${esc(c.compliance || 'NCA & POPIA aligned')}</div>
          <div>${icon('message')} One consultant from application to keys</div></div></div></div></section>
    <section class="section"><div class="wrap"><div class="section-head"><span class="kicker">What we do</span><h2 style="margin-top:12px">Choose what you need</h2>
      <p>Pick a service — we ask only the questions and documents that apply to you.</p></div>${serviceCards(S.info.services)}</div></section>
    <section class="section alt"><div class="wrap"><div class="section-head"><span class="kicker">How it works</span><h2 style="margin-top:12px">From application to keys in hand</h2></div>
      <div class="steps"><div><h3>Apply online</h3><p>Answer a few questions and upload your documents — from your phone, in minutes.</p></div>
      <div><h3>We check & submit</h3><p>Your consultant verifies your FICA documents and submits to several banks at once.</p></div>
      <div><h3>Banks decide</h3><p>You see every offer in your portal. We negotiate and help you choose the best one.</p></div>
      <div><h3>Registered</h3><p>We coordinate the attorneys and keep you updated until your bond is registered.</p></div></div></div></section>
    <section class="section" id="contact"><div class="wrap"><div class="section-head"><span class="kicker">Talk to us</span><h2 style="margin-top:12px">We respond within 30 minutes on business days</h2></div>
      <div class="contact">
        ${c.phone ? `<div class="card flat">${icon('phone')}<div><div class="strong">Call</div><a href="tel:${esc(c.phone.replace(/\s/g, ''))}">${esc(c.phone)}</a></div></div>` : ''}
        ${c.whatsapp ? `<div class="card flat">${icon('whatsapp')}<div><div class="strong">WhatsApp</div><a href="https://wa.me/${esc(c.whatsapp.replace(/\D/g, '').replace(/^0/, '27'))}" target="_blank" rel="noopener">Message us</a></div></div>` : ''}
        ${c.email ? `<div class="card flat">${icon('mail')}<div><div class="strong">Email</div><a href="mailto:${esc(c.email)}">${esc(c.email)}</a></div></div>` : ''}
        ${c.address ? `<div class="card flat">${icon('pin')}<div><div class="strong">Visit</div><span class="small">${esc(c.address)}</span>${c.hours ? `<div class="tiny muted">${esc(c.hours)}</div>` : ''}</div></div>` : ''}
      </div></div></section>`);
  if (S.scrollTo === 'contact') { S.scrollTo = null; $('#contact')?.scrollIntoView(); }
}
function chooser() {
  shell(`<div class="wrap page"><div class="page-head"><div><span class="kicker">Apply</span><h2 style="margin-top:10px">What would you like to apply for?</h2>
    <p>No account needed to start. You sign in or register only when you submit.</p></div></div>${serviceCards(S.info.services)}</div>`, 'apply');
}

// ---- apply wizard -----------------------------------------------------------------------------------------------------
const clientType = () => (S.me ? S.me.client_type : S.wiz.clientType);
function steps() {
  const w = S.wiz;
  const list = [];
  if (!S.me) list.push({ key: 'who', name: 'About you' });
  const fs = I.fields(w.service, w.answers, clientType()).filter((f) => f.type !== 'consultant');
  const secs = [];
  fs.forEach((f) => { const s = f.section || 'Details'; if (!secs.includes(s)) secs.push(s); });
  secs.forEach((s) => list.push({ key: 'sec:' + s, name: s, fields: fs.filter((f) => (f.section || 'Details') === s) }));
  if (w.service.documents.length) list.push({ key: 'docs', name: 'Documents' });
  list.push({ key: 'review', name: 'Review & submit' });
  return list;
}

async function apply(slug, draftId, inviteToken) {
  loading();
  // A consultant's personal link: remembered for this service, so the application comes back to them.
  if (inviteToken) { try { sessionStorage.setItem('mb_invite_' + slug, inviteToken); } catch (e) { /* ignore */ } }
  let token = inviteToken;
  try { token = token || sessionStorage.getItem('mb_invite_' + slug); } catch (e) { /* ignore */ }
  const invite = token ? await api('/portal/invites/' + token).catch(() => null) : null;
  const service = await api('/portal/services/' + slug).catch(() => null);
  if (!service) { shell('<div class="wrap page"><div class="empty"><h2>That service is not available</h2><p style="margin-top:10px"><a href="#/apply">See all services</a></p></div></div>'); return; }
  const w = S.wiz = { service, answers: {}, clientType: S.me?.client_type || null, step: 0, draftId: draftId || drafts.get(slug), docs: [], errors: {}, consents: {}, invite: invite ? { ...invite, token } : null };
  if (w.draftId) {
    try {
      const d = await api('/portal/drafts/' + w.draftId);
      w.answers = d.answers && !Array.isArray(d.answers) ? d.answers : {}; w.docs = d.documents; w.clientType = w.clientType || d.client_type;
    } catch (e) { w.draftId = null; drafts.set(slug, null); }
  }
  if (S.me && !Object.keys(w.answers).length) prefill();
  if (w.invite && !S.me?.is_partner) {
    const has = (k) => service.fields.some((f) => f.key === k);
    if (w.invite.client_name && has('full_name') && !w.answers.full_name) w.answers.full_name = w.invite.client_name;
    if (w.invite.client_email && has('email') && !w.answers.email) w.answers.email = w.invite.client_email;
    if (w.invite.client_phone && has('cell') && !w.answers.cell) w.answers.cell = w.invite.client_phone;
  }
  if (w.draftId && Object.keys(w.answers).length) toast('Welcome back — we kept your answers.');
  renderWizard();
}
function prefill() {
  const w = S.wiz, m = S.me;
  const has = (k) => w.service.fields.some((f) => f.key === k);
  if (m.is_partner) return; // partners apply for someone else
  if (has('full_name')) w.answers.full_name = m.name;
  if (has('email')) w.answers.email = m.email;
  if (has('cell') && m.phone) w.answers.cell = m.phone;
  if (has('entity_name') && m.organisation) w.answers.entity_name = m.organisation;
  if (has('entity_number') && m.registration_number) w.answers.entity_number = m.registration_number;
}

function fieldHtml(f) {
  const w = S.wiz, v = w.answers[f.key], err = w.errors[f.key];
  const id = 'f_' + f.key, req = f.required && f.type !== 'consultant' ? ' <span class="req">*</span>' : '';
  const full = f.width !== 'half' || ['radio', 'checkbox', 'textarea', 'yesno'].includes(f.type);
  let input;
  const opts = f.options || [];
  if (f.type === 'radio' || f.type === 'yesno') {
    input = `<div class="choices" role="radiogroup" aria-label="${esc(f.label)}">${opts.map((o) => `<label class="choice ${String(v) === String(o) ? 'on' : ''}"><input type="radio" name="${esc(f.key)}" value="${esc(o)}" ${String(v) === String(o) ? 'checked' : ''}><span class="tick"></span><span>${esc(o)}</span></label>`).join('')}</div>`;
  } else if (f.type === 'checkbox') {
    const vs = Array.isArray(v) ? v : [];
    input = `<div class="choices">${opts.map((o) => `<label class="choice box ${vs.includes(o) ? 'on' : ''}"><input type="checkbox" name="${esc(f.key)}" value="${esc(o)}" ${vs.includes(o) ? 'checked' : ''}><span class="tick"></span><span>${esc(o)}</span></label>`).join('')}</div>`;
  } else if (f.type === 'select' || f.type === 'consultant') {
    const list = f.type === 'consultant' ? [{ v: '', l: 'Any consultant — assign one for me' }, ...S.info.consultants.map((c) => ({ v: c.id, l: c.name }))] : [{ v: '', l: 'Choose…' }, ...opts.map((o) => ({ v: o, l: o }))];
    input = `<select class="inp${err ? ' bad' : ''}" id="${id}" name="${esc(f.key)}">${list.map((o) => `<option value="${esc(o.v)}" ${String(v ?? '') === String(o.v) ? 'selected' : ''}>${esc(o.l)}</option>`).join('')}</select>`;
  } else if (f.type === 'textarea') {
    input = `<textarea class="inp${err ? ' bad' : ''}" id="${id}" name="${esc(f.key)}" placeholder="${esc(f.placeholder || '')}">${esc(v ?? '')}</textarea>`;
  } else {
    const t = { money: 'text', number: 'text', date: 'date', email: 'email', phone: 'tel' }[f.type] || 'text';
    const mode = { money: 'decimal', number: 'decimal', phone: 'tel', id_number: 'text' }[f.type] || '';
    const auto = { email: 'email', phone: 'tel' }[f.type] || (f.key === 'full_name' ? 'name' : 'off');
    const show = f.type === 'money' && v !== undefined && v !== '' && !isNaN(Number(v)) ? Number(v).toLocaleString('en-ZA').replace(/,/g, ' ') : (v ?? '');
    input = `<input class="inp${err ? ' bad' : ''}" id="${id}" name="${esc(f.key)}" type="${t}" ${mode ? `inputmode="${mode}"` : ''} autocomplete="${auto}" value="${esc(show)}" placeholder="${esc(f.placeholder || '')}">`;
    if (f.type === 'money') input = `<div class="money"><span>R</span>${input}</div>`;
  }
  return `<div class="${full ? 'full' : ''}" data-field="${esc(f.key)}"><label class="lbl" for="${id}">${esc(f.label)}${req}</label>${input}
    ${f.help ? `<div class="help">${esc(f.help)}</div>` : ''}${err ? `<div class="err" role="alert">${esc(err)}</div>` : ''}</div>`;
}

function readStep(root) {
  const w = S.wiz;
  $$('[data-field]', root).forEach((box) => {
    const k = box.dataset.field;
    const f = w.service.fields.find((x) => x.key === k);
    if (!f) return;
    if (f.type === 'checkbox') w.answers[k] = $$('input:checked', box).map((i) => i.value);
    else if (f.type === 'radio' || f.type === 'yesno') { const c = $('input:checked', box); if (c) w.answers[k] = c.value; }
    else { const el = $('[name]', box); let v = el.value.trim(); if (f.type === 'money' || f.type === 'number') v = v.replace(/[\s,]/g, ''); w.answers[k] = v; }
  });
}

function renderWizard() {
  const w = S.wiz, list = steps();
  w.step = Math.min(w.step, list.length - 1);
  const st = list[w.step];
  const pct = Math.round(100 * (w.step + 1) / list.length);
  let body = '';
  if (st.key === 'who') {
    body = `<h2>Who is applying?</h2><p class="muted" style="margin-top:6px">This decides which questions and documents apply.</p>
      <div class="types" style="margin-top:18px">${S.info.client_types.filter((t) => !w.service.client_types || w.service.client_types.includes(t.key)).map((t) => `<label class="choice ${w.clientType === t.key ? 'on' : ''}"><input type="radio" name="client_type" value="${esc(t.key)}" ${w.clientType === t.key ? 'checked' : ''}><span class="tick"></span><span>${esc(t.name)}<small>${esc(t.description || '')}</small></span></label>`).join('')}</div>
      ${w.errors.client_type ? `<div class="err">${esc(w.errors.client_type)}</div>` : ''}`;
  } else if (st.key === 'docs') {
    body = docsStep();
  } else if (st.key === 'review') {
    body = reviewStep();
  } else {
    body = `<h2>${esc(st.name)}</h2><div class="grid2" style="margin-top:20px">${st.fields.map(fieldHtml).join('')}</div>`;
  }
  shell(`<div class="wrap narrow wiz">
    <div class="wiz-head"><a class="btn btn-ghost btn-sm" href="#/apply" aria-label="All services">${icon('back', 16)}</a><div class="grow"><div class="tiny muted strong" style="text-transform:uppercase;letter-spacing:.1em">${esc(w.service.name)}</div><div class="small muted">Step ${w.step + 1} of ${list.length}${w.draftId ? ' · <span class="saved">Saved</span>' : ''}</div></div></div>
    ${w.invite && w.invite.consultant ? `<div class="notice ok" style="margin-bottom:14px">${icon('user')}<div><strong>${esc(w.invite.consultant)}</strong> sent you this link and will handle your application personally.${w.invite.note ? `<div class="small" style="margin-top:4px">${esc(w.invite.note)}</div>` : ''}</div></div>` : ''}
    <div class="progress" aria-hidden="true"><i style="width:${pct}%"></i></div>
    <div class="stepnames">${list.map((x, i) => `<span class="${i === w.step ? 'on' : i < w.step ? 'done' : ''}">${esc(x.name)}</span>`).join('')}</div>
    <form class="card" id="step" novalidate>${body}
      <div class="wiz-nav">${w.step > 0 ? '<button type="button" class="btn" data-act="prev">Back</button>' : '<span></span>'}
      ${st.key === 'review' ? `<button type="submit" class="btn btn-gold btn-lg">${S.me ? 'Submit application' : 'Continue to submit'} ${icon('arrow', 18)}</button>` : '<button type="submit" class="btn btn-gold btn-lg">Next ' + icon('arrow', 18) + '</button>'}</div></form></div>`, 'apply');
  const form = $('#step');
  // live: changing an answer can show/hide later questions on the same step
  form.addEventListener('change', (e) => {
    const box = e.target.closest('.choice');
    if (box) { $$('.choice', box.parentElement).forEach((c) => c.classList.toggle('on', !!$('input', c)?.checked)); }
    if (st.key === 'who') { w.clientType = e.target.value; return; }
    if (st.fields) { readStep(form); const before = st.fields.map((f) => f.key).join(); const now = (steps()[w.step].fields || []).map((f) => f.key).join(); if (before !== now) renderWizard(); }
  });
  form.addEventListener('submit', (e) => { e.preventDefault(); next(); });
  if (st.key === 'docs') bindUploads(form, (doc, files) => uploadDraft(doc, files), (file) => deleteDraftFile(file));
  const firstErr = $('.err', form);
  if (firstErr) firstErr.parentElement.scrollIntoView({ block: 'center' });
}

async function saveDraft() {
  const w = S.wiz;
  const body = { service: w.service.slug, client_type: clientType(), answers: w.answers, invite: w.invite ? w.invite.token : null };
  const d = w.draftId ? await api('/portal/drafts/' + w.draftId, { method: 'PUT', body }) : await api('/portal/drafts', { method: 'POST', body });
  w.draftId = d.id; w.docs = d.documents;
  drafts.set(w.service.slug, d.id);
}

async function next() {
  const w = S.wiz, list = steps(), st = list[w.step], form = $('#step');
  w.errors = {};
  if (st.key === 'who') {
    const c = $('input[name=client_type]:checked', form);
    if (!c) { w.errors.client_type = 'Choose one to continue.'; return renderWizard(); }
    w.clientType = c.value;
  }
  if (st.fields) {
    readStep(form);
    (steps()[w.step].fields || []).forEach((f) => { const m = I.check(f, w.answers[f.key]); if (m) w.errors[f.key] = m; });
    if (Object.keys(w.errors).length) { renderWizard(); toast('Please check the highlighted answers.', true); return; }
  }
  if (st.key === 'review') return submitFlow();
  const btn = $('button[type=submit]', form);
  btn.disabled = true; btn.innerHTML = '<span class="spin"></span> Saving';
  try { await saveDraft(); } catch (e) { btn.disabled = false; btn.textContent = 'Next'; toast(e.message, true); return; }
  w.step++;
  renderWizard();
}

// documents step (shared look with the portal's document list)
function groupDocs(docs) {
  const groups = {};
  docs.forEach((d) => { const g = d.category || 'Documents'; (groups[g] = groups[g] || []).push(d); });
  return groups;
}
function docCard(d, { canUpload = true } = {}) {
  const tone = { outstanding: 'grey', uploaded: 'info', accepted: 'ok', rejected: 'bad', waived: 'grey' }[d.status] || 'grey';
  return `<div class="doc" data-doc="${d.id}"><div class="top-line"><div class="grow"><div class="name">${esc(d.name)}${d.required ? '' : ' <span class="tiny muted">(if you have it)</span>'}</div>
      ${d.description ? `<div class="desc">${esc(d.description)}</div>` : ''}${d.max_age_days && !/month|days/i.test(d.description || '') ? `<div class="desc">Not older than ${d.max_age_days >= 85 && d.max_age_days <= 100 ? '3 months' : d.max_age_days + ' days'}.</div>` : ''}
      ${d.status === 'rejected' && d.review_note ? `<div class="err">${esc(d.review_note)}</div>` : ''}${d.due_on ? `<div class="desc strong">Please upload by ${date(d.due_on)}</div>` : ''}</div>
      <span class="pill ${tone}">${esc(d.status_label)}</span></div>
    ${d.files.length ? `<div class="files">${d.files.map((f) => `<div class="file">${icon('file', 16)}<span class="grow">${f.url ? `<a href="${esc(f.url)}" target="_blank" rel="noopener">${esc(f.name)}</a>` : esc(f.name)}</span><span class="tiny muted">${size(f.size)}</span>
      ${f.can_delete && canUpload ? `<button type="button" class="btn btn-ghost btn-sm" data-del="${f.id}" aria-label="Remove ${esc(f.name)}">${icon('trash', 15)}</button>` : ''}</div>`).join('')}</div>` : ''}
    ${canUpload && !['accepted', 'waived'].includes(d.status) ? `<label class="drop" tabindex="0">${icon('upload', 18)} <strong>${d.files.length ? 'Add another file' : 'Upload'}</strong> or take a photo — PDF, JPG, PNG, HEIC or Word, up to 15 MB
      <input type="file" class="sr" multiple accept=".pdf,.jpg,.jpeg,.png,.heic,.heif,.webp,.doc,.docx,image/*"></label>` : ''}</div>`;
}
function docsStep() {
  const w = S.wiz;
  const docs = w.docs || [];
  if (!docs.length) return '<h2>Documents</h2><p class="muted" style="margin-top:8px">Nothing to upload for this service right now.</p>';
  const groups = groupDocs(docs);
  return `<h2>Your documents</h2><div class="notice" style="margin-top:12px">${icon('info')}<div>Upload what you have now — photos from your phone are fine. Anything missing can be added later from your portal; your consultant will remind you.</div></div>
    <div style="margin-top:20px">${Object.entries(groups).map(([g, ds]) => `<div class="docgroup"><h4>${esc(g)}</h4>${ds.map((d) => docCard(d)).join('')}</div>`).join('')}</div>`;
}
function bindUploads(root, upload, remove) {
  root.addEventListener('change', async (e) => {
    if (e.target.type !== 'file' || !e.target.files.length) return;
    const card = e.target.closest('[data-doc]');
    const drop = e.target.closest('.drop');
    drop.innerHTML = '<span class="spin" style="display:inline-block;width:16px;height:16px;border:2px solid var(--gold);border-right-color:transparent;border-radius:50%;animation:spin .7s linear infinite"></span> Uploading…';
    try { await upload(+card.dataset.doc, [...e.target.files]); toast('Uploaded — thank you.'); } catch (err) { toast(err.message, true); }
  });
  root.addEventListener('click', async (e) => {
    const del = e.target.closest('[data-del]');
    if (!del) return;
    e.preventDefault();
    if (!(await confirmSheet('Remove this file?', 'You can upload it again at any time.', 'Remove', true))) return;
    try { await remove(+del.dataset.del); } catch (err) { toast(err.message, true); }
  });
  ['dragover', 'dragleave', 'drop'].forEach((t) => root.addEventListener(t, (e) => {
    const drop = e.target.closest && e.target.closest('.drop');
    if (!drop) return;
    e.preventDefault();
    drop.classList.toggle('over', t === 'dragover');
    if (t === 'drop' && e.dataTransfer.files.length) { const inp = $('input[type=file]', drop); inp.files = e.dataTransfer.files; inp.dispatchEvent(new Event('change', { bubbles: true })); }
  }));
}
function filesForm(files) { const fd = new FormData(); files.forEach((f) => fd.append('files[]', f)); return fd; }
async function uploadDraft(doc, files) {
  const w = S.wiz;
  const d = await api(`/portal/drafts/${w.draftId}/documents/${doc}/files`, { method: 'POST', form: filesForm(files) });
  w.docs = w.docs.map((x) => (x.id === d.id ? d : x));
  renderWizard();
}
async function deleteDraftFile(file) {
  const w = S.wiz;
  const d = await api(`/portal/drafts/${w.draftId}/files/${file}`, { method: 'DELETE' });
  w.docs = w.docs.map((x) => (x.id === d.id ? d : x));
  renderWizard();
}

function reviewStep() {
  const w = S.wiz, fs = I.fields(w.service, w.answers, clientType());
  const secs = {};
  fs.forEach((f) => { const s = f.section || 'Details'; (secs[s] = secs[s] || []).push(f); });
  const show = (f) => { const v = w.answers[f.key]; if (Array.isArray(v)) return v.join(', ') || '—'; if (f.type === 'money') return rand(v); if (f.type === 'consultant') return (S.info.consultants.find((c) => String(c.id) === String(v)) || {}).name || 'Any consultant'; return v === undefined || v === '' ? '—' : v; };
  const stepIdx = (s) => steps().findIndex((x) => x.key === 'sec:' + s);
  const open = (w.docs || []).filter((d) => d.required && d.status === 'outstanding');
  const c = w.consents;
  const box = (k, text, req = true) => `<label class="check${w.errors['consents.' + k] ? ' bad' : ''}"><input type="checkbox" data-consent="${k}" ${c[k] ? 'checked' : ''}><span>${text}${req ? '' : ' <span class="muted">(optional)</span>'}</span></label>`;
  return `<h2>Check and submit</h2><div class="review" style="margin-top:10px">${Object.entries(secs).map(([s, list]) => `<h4><span>${esc(s)}</span><button type="button" class="link-btn small" data-goto="${stepIdx(s)}">Change</button></h4>
      <dl>${list.map((f) => `<dt>${esc(f.label)}</dt><dd>${esc(show(f))}</dd>`).join('')}</dl>`).join('')}</div>
    ${open.length ? `<div class="notice" style="margin-top:20px">${icon('info')}<div><strong>${open.length} document${open.length === 1 ? '' : 's'} still to upload.</strong> You can submit now and upload ${open.length === 1 ? 'it' : 'them'} from your portal.</div></div>` : ''}
    <div class="stack" style="margin-top:22px">
      ${box('declaration', 'I confirm the information I gave is true and complete, and I will tell my consultant if anything changes.')}
      ${w.service.needs_credit_consent ? box('credit_check', `I allow ${esc(S.info.company.name)} and the banks it submits to, to do credit and identity checks for this application (National Credit Act).`) : ''}
      ${box('popia', `I agree that ${esc(S.info.company.name)} may process my personal information to handle this application and share it with lenders, attorneys and valuers for this purpose (POPIA).`)}
      ${box('marketing', 'Send me occasional rate updates and tips. I can unsubscribe at any time.', false)}
    </div>`;
}

// ---- submitting: sign in or register first ---------------------------------------------------------------------------
function readConsents() { $$('[data-consent]').forEach((i) => { S.wiz.consents[i.dataset.consent] = i.checked; }); }
async function submitFlow() {
  const w = S.wiz;
  readConsents();
  w.errors = {};
  const need = ['declaration', 'popia'].concat(w.service.needs_credit_consent ? ['credit_check'] : []);
  need.forEach((k) => { if (!w.consents[k]) w.errors['consents.' + k] = 1; });
  if (Object.keys(w.errors).length) { renderWizard(); toast('Please tick the boxes above to continue.', true); return; }
  try { await saveDraft(); } catch (e) { toast(e.message, true); return; }
  if (!S.me) { authScreen('register', { reason: 'submit' }); return; }
  await finalSubmit();
}
async function finalSubmit() {
  const w = S.wiz;
  loading();
  try {
    if (!w.claimed) { await api(`/client/drafts/${w.draftId}/claim`, { method: 'POST' }); w.claimed = true; }
    const done = await api(`/client/drafts/${w.draftId}/submit`, { method: 'POST', body: { consents: w.consents } });
    drafts.set(w.service.slug, null);
    S.wiz = null;
    shell(`<div class="wrap narrow page" style="text-align:center"><div class="badge-ico" style="margin:20px auto 18px;width:72px;height:72px;background:var(--ok-tint);color:var(--ok)">${icon('check', 34)}</div>
      <h2>Thank you — we have your application</h2><p class="muted" style="margin:10px auto 0;max-width:50ch">Your reference is <strong style="color:var(--ink)">${esc(done.reference)}</strong>. ${done.consultant ? esc(done.consultant.name) + ' is your consultant and' : 'A consultant'} will be in touch shortly. We have emailed you a copy.</p>
      <div class="row" style="justify-content:center;margin-top:24px"><a class="btn btn-gold btn-lg" href="#/applications/${esc(done.reference)}">Track my application</a><a class="btn btn-lg" href="#/home">My applications</a></div></div>`, 'home');
  } catch (e) {
    toast(e.message, true);
    // a missing answer sends the client back to the question
    const key = Object.keys(e.errors || {})[0];
    if (key && !key.startsWith('consents')) { w.errors = Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v])); w.step = Math.max(0, steps().findIndex((s) => (s.fields || []).some((f) => f.key === key))); }
    renderWizard();
  }
}

// ---- sign in / register / verify / reset ------------------------------------------------------------------------------
function authScreen(tab = 'login', opts = {}) {
  const c = S.info.company, w = S.wiz;
  const submitting = opts.reason === 'submit';
  const types = S.info.client_types;
  const pre = w?.clientType || opts.type || '';
  const reg = `<form id="reg" novalidate class="stack">
      <div><span class="lbl">I am a…</span><div class="types">${types.map((t) => `<label class="choice ${pre === t.key ? 'on' : ''}"><input type="radio" name="client_type" value="${esc(t.key)}" ${pre === t.key ? 'checked' : ''} data-business="${t.is_business ? 1 : 0}" data-partner="${t.is_partner ? 1 : 0}"><span class="tick"></span><span>${esc(t.name)}<small>${esc(t.description || '')}</small></span></label>`).join('')}</div></div>
      <div id="org" class="${types.find((t) => t.key === pre)?.is_business ? '' : 'hide'}"><label class="lbl" for="r_org">Registered name (company, trust, agency or firm)</label><input class="inp" id="r_org" name="organisation" autocomplete="organization">
        <div class="grid2" style="margin-top:12px"><div><label class="lbl" for="r_reg">Registration number</label><input class="inp" id="r_reg" name="registration_number"></div>
        <div id="ppra" class="${pre === 'estate_agent' ? '' : 'hide'}"><label class="lbl" for="r_ppra">PPRA / FFC number</label><input class="inp" id="r_ppra" name="ppra_number"></div></div></div>
      <div><label class="lbl" for="r_name">Your full name</label><input class="inp" id="r_name" name="name" autocomplete="name" value="${esc(w?.answers?.full_name || '')}"></div>
      <div class="grid2"><div><label class="lbl" for="r_email">Email</label><input class="inp" id="r_email" name="email" type="email" autocomplete="email" value="${esc(w?.answers?.email || '')}"></div>
        <div><label class="lbl" for="r_phone">Cell number</label><input class="inp" id="r_phone" name="phone" type="tel" autocomplete="tel" value="${esc(w?.answers?.cell || '')}"></div></div>
      <div><label class="lbl" for="r_pw">Choose a password</label><input class="inp" id="r_pw" name="password" type="password" autocomplete="new-password"><div class="help">At least 8 characters, with letters and numbers.</div></div>
      <label class="check"><input type="checkbox" name="popia" ${w?.consents?.popia ? 'checked' : ''}><span>I agree to the processing of my personal information as described (POPIA).</span></label>
      <label class="check"><input type="checkbox" name="marketing"><span>Send me occasional rate updates. <span class="muted">(optional)</span></span></label>
      <div class="err hide" id="reg_err" role="alert"></div>
      <button class="btn btn-gold btn-lg" style="width:100%">Create account${submitting ? ' & submit' : ''}</button></form>`;
  const login = `<form id="login" novalidate class="stack">
      <div><label class="lbl" for="l_email">Email</label><input class="inp" id="l_email" name="email" type="email" autocomplete="username"></div>
      <div><label class="lbl" for="l_pw">Password</label><input class="inp" id="l_pw" name="password" type="password" autocomplete="current-password"></div>
      <div class="row between"><label class="row small" style="gap:8px"><input type="checkbox" name="remember" checked style="accent-color:var(--gold);width:18px;height:18px"> Keep me signed in</label><a href="#/forgot" class="small">Forgot password?</a></div>
      <div class="err hide" id="login_err" role="alert"></div>
      <button class="btn btn-gold btn-lg" style="width:100%">Sign in${submitting ? ' & submit' : ''}</button></form>`;
  shell(`<div class="auth"><aside class="auth-art"><img src="/assets/logo-full.png" alt="${esc(c.name)}"><h2>${submitting ? 'Almost done — one last step.' : 'Always know where your bond application stands.'}</h2>
      <p class="muted">${submitting ? 'Create your account (or sign in) to submit. Your answers and documents are saved.' : 'Follow every step, upload documents, see bank offers and talk to your consultant — in one place.'}</p>
      <div class="trust">${['Progress tracker from application to registration', 'Email updates at every step', 'Your documents kept safe (POPIA)'].map((t) => `<div>${icon('check')} ${t}</div>`).join('')}</div></aside>
    <section class="auth-form"><div>${submitting ? `<div class="notice ok" style="margin-bottom:18px">${icon('check')}<div>Your <strong>${esc(w.service.name)}</strong> application is saved. Sign in or create an account to submit it.</div></div>` : ''}
      <div class="tabs" role="tablist"><button type="button" role="tab" class="${tab === 'register' ? 'on' : ''}" data-tab="register">Create account</button><button type="button" role="tab" class="${tab === 'login' ? 'on' : ''}" data-tab="login">Sign in</button></div>
      ${tab === 'register' ? reg : login}</div></section></div>`, tab);
  $$('[data-tab]').forEach((b) => b.addEventListener('click', () => authScreen(b.dataset.tab, opts)));
  const regForm = $('#reg');
  if (regForm) {
    regForm.addEventListener('change', (e) => {
      if (e.target.name === 'client_type') {
        $$('.choice', regForm).forEach((c) => c.classList.toggle('on', !!$('input', c)?.checked));
        $('#org').classList.toggle('hide', e.target.dataset.business !== '1');
        $('#ppra').classList.toggle('hide', e.target.value !== 'estate_agent');
        if (w && !S.me) w.clientType = e.target.value;
      }
    });
    regForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = regForm.elements, errBox = $('#reg_err');
      const body = { client_type: ($('input[name=client_type]:checked', regForm) || {}).value, name: f.name.value.trim(), email: f.email.value.trim(), phone: f.phone.value.trim(),
        password: f.password.value, organisation: f.organisation.value.trim() || null, registration_number: f.registration_number.value.trim() || null, ppra_number: f.ppra_number.value.trim() || null,
        popia: f.popia.checked, marketing: f.marketing.checked };
      const btn = $('button.btn-gold', regForm);
      btn.disabled = true;
      try {
        const r = await api('/client/register', { method: 'POST', body });
        if (w) w.clientType = body.client_type;
        verifyScreen(r.email, opts);
      } catch (err) { errBox.textContent = err.message; errBox.classList.remove('hide'); btn.disabled = false; }
    });
  }
  const loginForm = $('#login');
  if (loginForm) {
    loginForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = loginForm.elements, errBox = $('#login_err'), btn = $('button.btn-gold', loginForm);
      btn.disabled = true;
      try {
        await csrf();
        const r = await api('/auth/login', { method: 'POST', body: { email: f.email.value.trim(), password: f.password.value, remember: f.remember.checked } });
        if (r.verify_email) return verifyScreen(r.email, opts);
        if (r.two_factor_required) { errBox.textContent = 'This account uses two-factor sign-in — please use the staff sign-in page.'; errBox.classList.remove('hide'); btn.disabled = false; return; }
        if (r.home && r.home !== '/client/') { location.href = r.home; return; }
        await afterSignIn(opts);
      } catch (err) { errBox.textContent = err.message; errBox.classList.remove('hide'); btn.disabled = false; }
    });
  }
}
function verifyScreen(email, opts = {}) {
  shell(`<div class="wrap narrow page"><div class="card" style="max-width:480px;margin:20px auto;text-align:center">
    <div class="badge-ico" style="margin:0 auto 14px;width:60px;height:60px">${icon('mail', 28)}</div><h2>Check your email</h2>
    <p class="muted" style="margin-top:8px">We sent a 6-digit code to <strong style="color:var(--ink)">${esc(email)}</strong>. Enter it to confirm your email${opts.reason === 'submit' ? ' and submit your application' : ''}.</p>
    <form id="ver" novalidate style="margin-top:20px" class="stack"><label class="sr" for="code">Code</label><input class="inp code" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="••••••">
      <div class="err hide" id="ver_err" role="alert"></div><button class="btn btn-gold btn-lg" style="width:100%">Confirm</button></form>
    <p class="small muted" style="margin-top:16px">No email? Check your spam folder, or <button class="link-btn" id="resend">send a new code</button>.</p></div></div>`);
  $('#ver').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('#ver button');
    btn.disabled = true;
    try {
      await api('/client/verify', { method: 'POST', body: { email, code: $('#code').value.trim() } });
      await afterSignIn(opts);
    } catch (err) { const b = $('#ver_err'); b.textContent = err.message; b.classList.remove('hide'); btn.disabled = false; }
  });
  $('#code').addEventListener('input', (e) => { if (e.target.value.replace(/\D/g, '').length === 6) $('#ver').requestSubmit(); });
  $('#resend').addEventListener('click', async () => { await api('/client/resend', { method: 'POST', body: { email } }).catch(() => {}); toast('A new code is on its way.'); });
}
async function afterSignIn(opts) {
  S.me = undefined;
  await loadMe(true);
  if (opts.reason === 'submit' && S.wiz) { S.wiz.clientType = S.me.client_type; return finalSubmit(); }
  location.hash = opts.next || '#/home';
}
function forgot() {
  shell(`<div class="wrap narrow page"><div class="card" style="max-width:480px;margin:20px auto"><h2>Reset your password</h2><p class="muted" style="margin-top:8px">We will email you a link to choose a new password.</p>
    <form id="fg" class="stack" style="margin-top:18px" novalidate><div><label class="lbl" for="fg_email">Email</label><input class="inp" id="fg_email" type="email" autocomplete="email"></div>
    <button class="btn btn-gold btn-lg" style="width:100%">Send reset link</button></form><p class="small" style="margin-top:14px"><a href="#/login">Back to sign in</a></p></div></div>`, 'login');
  $('#fg').addEventListener('submit', async (e) => {
    e.preventDefault();
    await api('/auth/forgot-password', { method: 'POST', body: { email: $('#fg_email').value.trim() } }).catch(() => {});
    $('#fg').outerHTML = `<div class="notice ok" style="margin-top:18px">${icon('check')}<div>If that email has an account, a reset link is on its way.</div></div>`;
  });
}
function reset(params) {
  shell(`<div class="wrap narrow page"><div class="card" style="max-width:480px;margin:20px auto"><h2>Choose a new password</h2>
    <form id="rs" class="stack" style="margin-top:18px" novalidate><div><label class="lbl" for="rs_pw">New password</label><input class="inp" id="rs_pw" type="password" autocomplete="new-password"><div class="help">At least 8 characters.</div></div>
    <div class="err hide" id="rs_err" role="alert"></div><button class="btn btn-gold btn-lg" style="width:100%">Save password</button></form></div></div>`, 'login');
  $('#rs').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      await api('/auth/reset-password', { method: 'POST', body: { token: params.get('token'), email: params.get('email'), password: $('#rs_pw').value } });
      toast('Password changed — please sign in.');
      location.hash = '#/login';
    } catch (err) { const b = $('#rs_err'); b.textContent = err.message; b.classList.remove('hide'); }
  });
}

// ---- signed in: my applications ---------------------------------------------------------------------------------------
const statusTone = (s) => ({ draft: 'grey', submitted: 'info', in_progress: '', approved: 'ok', registered: 'ok', completed: 'ok', declined: 'bad', withdrawn: 'grey' }[s] ?? '');
async function dashboard() {
  loading();
  const { data } = await api('/client/applications');
  const subs = data.filter((a) => a.status !== 'draft'), dr = data.filter((a) => a.status === 'draft');
  const m = S.me;
  const todo = subs.reduce((t, a) => t + a.documents_open, 0), unread = subs.reduce((t, a) => t + a.unread, 0);
  shell(`<div class="wrap page"><div class="page-head"><div><span class="kicker">${esc(m.client_type_name || 'My portal')}</span><h2 style="margin-top:10px">Hello, ${esc(m.name.split(' ')[0])}</h2>
      <p>${m.is_partner ? 'Applications you sent us for your clients, and where each one stands.' : 'Here is where your applications stand.'}</p></div><a class="btn btn-gold btn-lg" href="#/apply">New application ${icon('arrow', 18)}</a></div>
    ${subs.length ? `<div class="stats" style="margin-bottom:22px"><div class="stat"><b>${subs.length}</b><span>Application${subs.length === 1 ? '' : 's'}</span></div><div class="stat"><b>${todo}</b><span>Document${todo === 1 ? '' : 's'} to upload</span></div><div class="stat"><b>${unread}</b><span>New message${unread === 1 ? '' : 's'}</span></div></div>` : ''}
    ${dr.length ? `<h3 style="margin-bottom:10px">Not sent yet</h3><div class="apps" style="margin-bottom:26px">${dr.map((a) => `<div class="app-card"><div class="badge-ico">${icon(a.icon || 'file')}</div>
      <div><div class="strong">${esc(a.service)}</div><div class="meta"><span>Started ${date(a.updated_at)}</span></div></div>
      <div class="row"><a class="btn btn-gold btn-sm" href="#/apply/${esc(a.service_slug)}?draft=${a.id}">Continue</a><button class="btn btn-ghost btn-sm" data-drop="${a.id}" aria-label="Delete">${icon('trash', 16)}</button></div></div>`).join('')}</div>` : ''}
    ${subs.length ? `<div class="apps">${subs.map((a) => `<a class="app-card" href="#/applications/${esc(a.reference)}"><div class="badge-ico">${icon(a.icon || 'file')}</div>
        <div><div class="row" style="gap:8px"><span class="strong">${esc(a.service)}</span><span class="pill ${statusTone(a.status)}">${esc(a.status_label)}</span></div>
          <div class="meta"><span>${esc(a.reference)}</span>${m.is_partner || a.applicant !== m.name ? `<span>${esc(a.applicant)}</span>` : ''}${a.stage ? `<span>${esc(a.stage)}</span>` : ''}${a.consultant ? `<span>${esc(a.consultant)}</span>` : ''}</div>
          <div class="progress" aria-label="${a.progress}% done"><i style="width:${a.progress}%"></i></div></div>
        <div class="row" style="gap:6px">${a.documents_open ? `<span class="pill warn">${a.documents_open} to upload</span>` : ''}${a.unread ? `<span class="pill info">${a.unread} new</span>` : ''}${icon('arrow', 18)}</div></a>`).join('')}</div>`
      : `<div class="card empty"><div class="badge-ico">${icon('home', 28)}</div><h3>No applications yet</h3><p style="margin-top:6px">Start one now — it takes about ten minutes.</p><a class="btn btn-gold" style="margin-top:16px" href="#/apply">Start an application</a></div>`}</div>`, 'home');
  $$('[data-drop]').forEach((b) => b.addEventListener('click', async () => {
    if (!(await confirmSheet('Delete this unfinished application?', 'Your answers and uploads for it will be removed.', 'Delete', true))) return;
    await api('/client/drafts/' + b.dataset.drop, { method: 'DELETE' }).catch((e) => toast(e.message, true));
    dashboard();
  }));
}

async function detail(ref) {
  loading();
  let a;
  try { a = await api('/client/applications/' + encodeURIComponent(ref)); } catch (e) { shell('<div class="wrap page"><div class="empty"><h2>Application not found</h2><p style="margin-top:10px"><a href="#/home">Back to my applications</a></p></div></div>', 'home'); return; }
  renderDetail(a);
}
function renderDetail(a) {
  S.view = a;
  const open = a.documents.filter((d) => ['outstanding', 'rejected'].includes(d.status));
  const done = a.documents.filter((d) => !['outstanding', 'rejected'].includes(d.status));
  const cur = a.tracker.find((t) => t.state === 'current');
  const c = a.consultant;
  shell(`<div class="wrap page">
    <a href="#/home" class="small">${icon('back', 14)} My applications</a>
    <div class="page-head" style="margin-top:12px"><div><span class="kicker">${esc(a.reference)}</span><h2 style="margin-top:10px">${esc(a.service.name)}</h2>
      <p>${esc(a.applicant)} · submitted ${date(a.submitted_at)}</p></div><span class="pill ${statusTone(a.status)}" style="font-size:13px;padding:7px 14px">${esc(a.status_label)}</span></div>
    ${a.status === 'declined' ? `<div class="notice bad" style="margin-bottom:18px">${icon('info')}<div>Unfortunately the banks could not approve this application. Your consultant will talk you through the options — including credit coaching.</div></div>` : ''}
    <div class="layout"><div class="stack">
      <div class="card"><div class="row between"><h3>Your progress</h3>${a.approved_amount ? `<span class="pill ok">Approved ${rand(a.approved_amount)}${a.accepted_bank ? ' · ' + esc(a.accepted_bank) : ''}</span>` : ''}</div>
        <ol class="tracker" style="margin-top:18px">${a.tracker.map((t) => `<li class="${t.state}"><span class="dot"></span><div><div class="lab">${esc(t.label)}</div>${t.at && t.state !== 'todo' ? `<div class="when">${date(t.at)}</div>` : ''}
          ${t.state === 'current' && t.description ? `<div class="what">${esc(t.description)}</div>` : ''}</div></li>`).join('')}</ol></div>
      ${a.offers.length ? `<div class="card"><h3>Bank offers</h3><p class="muted small" style="margin-top:4px">${a.banks.submitted} bank${a.banks.submitted === 1 ? '' : 's'} received your application · ${a.banks.approved} approved</p>
        <div class="stack" style="margin-top:14px">${a.offers.map((o) => `<div class="offer" style="--c:${esc(o.color || '#86660f')}"><div class="row between"><span class="strong">${esc(o.bank)}</span>${o.status === 'accepted' ? '<span class="pill ok">Accepted</span>' : '<span class="pill">Offer</span>'}</div>
          <div class="amt">${rand(o.approved_amount)}</div><dl><div><dt>Interest</dt><dd>${o.interest_rate !== null ? o.interest_rate.toFixed(2) + '%' : '—'}${o.prime_offset !== null ? ` <span class="tiny muted">(prime ${o.prime_offset >= 0 ? '+' : '−'} ${Math.abs(o.prime_offset).toFixed(2)})</span>` : ''}</dd></div>
          <div><dt>Term</dt><dd>${o.term_months ? Math.round(o.term_months / 12) + ' years' : '—'}</dd></div><div><dt>Monthly</dt><dd>${o.monthly_instalment ? rand(o.monthly_instalment) : '—'}</dd></div></dl>
          ${o.conditions ? `<p class="small muted" style="margin-top:10px">${esc(o.conditions)}</p>` : ''}
          ${o.status !== 'accepted' && !a.accepted_bank ? `<button class="btn btn-sm" style="margin-top:12px" data-offer="${o.id}">I'd like to accept this offer</button>` : ''}</div>`).join('')}</div></div>` : ''}
      <div class="card" id="docs"><div class="row between"><h3>Documents</h3>${open.length ? `<span class="pill warn">${open.length} needed</span>` : '<span class="pill ok">All in</span>'}</div>
        ${open.length ? `<div class="stack" style="margin-top:14px">${open.map((d) => docCard(d)).join('')}</div>` : '<p class="muted small" style="margin-top:8px">We have everything we asked for. Thank you!</p>'}
        ${done.length ? `<h4 class="small muted" style="margin:20px 0 10px;text-transform:uppercase;letter-spacing:.08em">Received</h4><div class="stack">${done.map((d) => docCard(d)).join('')}</div>` : ''}</div>
      <details class="card answers"><summary>Your application details</summary><div class="review" style="margin-top:10px"><dl>${a.answers.map((x) => `<dt>${esc(x.label)}</dt><dd>${esc(x.value)}</dd>`).join('')}</dl></div>
        ${a.can_withdraw ? '<button class="btn btn-sm btn-danger" style="margin-top:16px" data-act="withdraw">Withdraw this application</button>' : ''}</details>
    </div><div class="stack">
      ${c ? `<div class="card"><div class="person"><div class="av"><img src="${esc(c.photo)}" alt="" onerror="this.remove()"><span>${initials(c.name)}</span></div><div><div class="tiny muted strong" style="text-transform:uppercase;letter-spacing:.08em">Your consultant</div><div class="strong">${esc(c.name)}</div></div></div>
        <div class="row" style="margin-top:14px">${c.phone ? `<a class="btn btn-sm" href="tel:${esc(c.phone.replace(/\s/g, ''))}">${icon('phone', 15)} Call</a><a class="btn btn-sm" href="https://wa.me/${esc(c.phone.replace(/\D/g, '').replace(/^0/, '27'))}" target="_blank" rel="noopener">${icon('whatsapp', 15)} WhatsApp</a>` : ''}<a class="btn btn-sm" href="mailto:${esc(c.email)}">${icon('mail', 15)} Email</a></div></div>`
        : `<div class="card"><h3>Your consultant</h3><p class="muted small" style="margin-top:6px">We are assigning a consultant — usually within 30 minutes on business days.</p></div>`}
      ${cur ? `<div class="card" style="background:var(--gold-tint);border-color:#ecdcb2"><div class="tiny strong" style="color:var(--gold-dark);text-transform:uppercase;letter-spacing:.08em">Now</div><h3 style="margin-top:6px">${esc(cur.label)}</h3>${cur.description ? `<p class="small" style="margin-top:6px">${esc(cur.description)}</p>` : ''}</div>` : ''}
      <div class="card"><h3>Messages</h3><div class="thread" id="thread" style="margin-top:12px">${a.messages.length ? a.messages.map((m) => `<div class="msg ${m.from_client ? 'me' : ''}">${esc(m.body)}<small>${m.from_client ? '' : esc(m.name) + ' · '}${when(m.at)}</small></div>`).join('') : '<p class="muted small">Questions? Ask your consultant here.</p>'}</div>
        <form id="say" class="stack" style="margin-top:12px"><label class="sr" for="say_t">Message</label><textarea class="inp" id="say_t" placeholder="Write a message…" style="min-height:80px"></textarea><button class="btn btn-gold" style="width:100%">Send</button></form></div>
    </div></div></div>`, 'home');
  const th = $('#thread');
  th.scrollTop = th.scrollHeight;
  bindUploads($('#docs'), async (doc, files) => { await api(`/client/applications/${a.reference}/documents/${doc}/files`, { method: 'POST', form: filesForm(files) }); detail(a.reference); },
    async (file) => { await api(`/client/applications/${a.reference}/files/${file}`, { method: 'DELETE' }); detail(a.reference); });
  $('#say').addEventListener('submit', async (e) => {
    e.preventDefault();
    const t = $('#say_t').value.trim();
    if (!t) return;
    try { renderDetail(await api(`/client/applications/${a.reference}/messages`, { method: 'POST', body: { body: t } })); toast('Message sent.'); } catch (err) { toast(err.message, true); }
  });
  $$('[data-offer]').forEach((b) => b.addEventListener('click', async () => {
    if (!(await confirmSheet('Accept this offer?', 'We will tell your consultant, who will confirm with you and the bank before anything is signed.', 'Yes, tell my consultant'))) return;
    try { renderDetail(await api(`/client/applications/${a.reference}/offers/${b.dataset.offer}/interest`, { method: 'POST' })); toast('Your consultant has been told.'); } catch (err) { toast(err.message, true); }
  }));
  const wd = $('[data-act=withdraw]');
  if (wd) wd.addEventListener('click', async () => {
    const reason = await sheet(`<h3>Withdraw this application?</h3><p class="muted" style="margin-top:8px">Your consultant will stop working on it. You can apply again at any time.</p>
      <label class="lbl" for="wd_r" style="margin-top:16px">Reason (optional)</label><textarea class="inp" id="wd_r" style="min-height:80px"></textarea>
      <div class="row" style="margin-top:18px;justify-content:flex-end"><button class="btn" data-v="">Keep it</button><button class="btn btn-danger" id="wd_go">Withdraw</button></div>`,
      (el, close) => $('#wd_go', el).addEventListener('click', () => close({ reason: $('#wd_r', el).value })));
    if (!reason || typeof reason !== 'object') return;
    try { renderDetail(await api(`/client/applications/${a.reference}/withdraw`, { method: 'POST', body: reason })); toast('Application withdrawn.'); } catch (err) { toast(err.message, true); }
  });
}

async function profile() {
  const m = await loadMe(true);
  shell(`<div class="wrap narrow page"><div class="page-head"><div><span class="kicker">${esc(m.client_type_name || '')}</span><h2 style="margin-top:10px">My profile</h2></div><button class="btn" data-act="out">Sign out</button></div>
    <form class="card stack" id="pf" novalidate><div class="grid2"><div><label class="lbl" for="p_name">Full name</label><input class="inp" id="p_name" value="${esc(m.name)}"></div>
      <div><label class="lbl" for="p_phone">Cell number</label><input class="inp" id="p_phone" type="tel" value="${esc(m.phone || '')}"></div>
      <div class="full"><label class="lbl">Email</label><input class="inp" value="${esc(m.email)}" disabled><div class="help">To change your email, ask your consultant.</div></div>
      ${m.is_business ? `<div><label class="lbl" for="p_org">Registered name</label><input class="inp" id="p_org" value="${esc(m.organisation || '')}"></div><div><label class="lbl" for="p_reg">Registration number</label><input class="inp" id="p_reg" value="${esc(m.registration_number || '')}"></div>` : ''}
      ${m.client_type === 'estate_agent' ? `<div><label class="lbl" for="p_ppra">PPRA / FFC number</label><input class="inp" id="p_ppra" value="${esc(m.ppra_number || '')}"></div>` : ''}</div>
      <label class="check"><input type="checkbox" id="p_upd" ${m.email_updates ? 'checked' : ''}><span>Email me when my applications move forward</span></label>
      <label class="check"><input type="checkbox" id="p_mkt" ${m.marketing_consent ? 'checked' : ''}><span>Send me occasional rate updates and tips</span></label>
      <button class="btn btn-gold">Save</button></form>
    <form class="card stack" id="pw" style="margin-top:18px" novalidate><h3>Change password</h3><div class="grid2"><div><label class="lbl" for="pw_c">Current password</label><input class="inp" id="pw_c" type="password" autocomplete="current-password"></div>
      <div><label class="lbl" for="pw_n">New password</label><input class="inp" id="pw_n" type="password" autocomplete="new-password"></div></div><button class="btn">Change password</button></form></div>`, 'profile');
  $('#pf').addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = { name: $('#p_name').value.trim(), phone: $('#p_phone').value.trim(), email_updates: $('#p_upd').checked, marketing_consent: $('#p_mkt').checked };
    if ($('#p_org')) { body.organisation = $('#p_org').value.trim(); body.registration_number = $('#p_reg').value.trim(); }
    if ($('#p_ppra')) body.ppra_number = $('#p_ppra').value.trim();
    try { S.me = (await api('/client/profile', { method: 'PUT', body })).user; toast('Saved.'); } catch (err) { toast(err.message, true); }
  });
  $('#pw').addEventListener('submit', async (e) => {
    e.preventDefault();
    try { await api('/auth/password', { method: 'PUT', body: { current_password: $('#pw_c').value, password: $('#pw_n').value } }); toast('Password changed.'); e.target.reset(); } catch (err) { toast(err.message, true); }
  });
  $('[data-act=out]').addEventListener('click', async () => { await api('/auth/logout', { method: 'POST' }).catch(() => {}); S.me = null; location.hash = '#/'; });
}

// ---- calculators -------------------------------------------------------------------------------------------------------
function tools() {
  const prime = S.info.prime_rate || 10.5;
  shell(`<div class="wrap page"><div class="page-head"><div><span class="kicker">Calculators</span><h2 style="margin-top:10px">Plan your bond</h2><p>Estimates only — the banks decide the final amount and rate.</p></div></div>
    <div class="calc">
      <form class="card stack" id="c1"><h3>Monthly repayment</h3><div><label class="lbl" for="c1a">Loan amount</label><div class="money"><span>R</span><input class="inp" id="c1a" inputmode="decimal" value="1 200 000"></div></div>
        <div class="grid2"><div><label class="lbl" for="c1r">Interest rate (%)</label><input class="inp" id="c1r" inputmode="decimal" value="${prime}"></div><div><label class="lbl" for="c1y">Years</label><input class="inp" id="c1y" inputmode="numeric" value="20"></div></div>
        <div class="result"><span>You'd pay about</span><b id="c1o">—</b><span id="c1t"></span></div></form>
      <form class="card stack" id="c2"><h3>What can I afford?</h3><div><label class="lbl" for="c2i">Gross monthly income (combined)</label><div class="money"><span>R</span><input class="inp" id="c2i" inputmode="decimal" value="45 000"></div></div>
        <div><label class="lbl" for="c2d">Monthly debt repayments</label><div class="money"><span>R</span><input class="inp" id="c2d" inputmode="decimal" value="3 500"></div></div>
        <div class="grid2"><div><label class="lbl" for="c2r">Interest rate (%)</label><input class="inp" id="c2r" inputmode="decimal" value="${prime}"></div><div><label class="lbl" for="c2y">Years</label><input class="inp" id="c2y" inputmode="numeric" value="20"></div></div>
        <div class="result"><span>Banks may lend you up to about</span><b id="c2o">—</b><span id="c2t"></span></div></form>
      <form class="card stack" id="c3"><h3>Transfer duty</h3><div><label class="lbl" for="c3p">Purchase price</label><div class="money"><span>R</span><input class="inp" id="c3p" inputmode="decimal" value="1 800 000"></div></div>
        <div class="result"><span>Transfer duty (SARS)</span><b id="c3o">—</b><span id="c3t"></span></div>
        <p class="tiny muted">${esc(S.info.transfer_duty?.note || '')}</p></form></div>
    <div class="card" style="margin-top:22px;text-align:center"><h3>Ready to find out for sure?</h3><p class="muted" style="margin-top:6px">A free pre-approval gives you a real figure to take to sellers.</p><a class="btn btn-gold" style="margin-top:14px" href="#/apply/pre-approval">Get pre-approved</a></div></div>`, 'tools');
  const num = (id) => Number(String($(id).value).replace(/[\s,]/g, '')) || 0;
  const pmt = (p, rate, years) => { const r = rate / 1200, n = years * 12; return r ? p * r / (1 - Math.pow(1 + r, -n)) : p / n; };
  const calc = () => {
    const m = pmt(num('#c1a'), num('#c1r'), num('#c1y'));
    $('#c1o').textContent = rand(m) + ' a month'; $('#c1t').textContent = 'Total over the term: ' + rand(m * num('#c1y') * 12);
    const inst = Math.max(0, num('#c2i') * 0.3 - num('#c2d') * 0.5), r = num('#c2r') / 1200, n = num('#c2y') * 12;
    const max = r ? inst * (1 - Math.pow(1 + r, -n)) / r : inst * n;
    $('#c2o').textContent = rand(max); $('#c2t').textContent = 'At about ' + rand(inst) + ' a month (30% of income, less part of your debt)';
    const price = num('#c3p'), br = (S.info.transfer_duty?.brackets || []).slice().reverse().find((b) => price > b.from);
    const duty = br ? br.base + (price - br.from) * br.rate / 100 : 0;
    $('#c3o').textContent = rand(duty); $('#c3t').textContent = duty ? 'Paid to SARS through the transfer attorney' : 'No transfer duty at this price';
  };
  ['#c1', '#c2', '#c3'].forEach((id) => { $(id).addEventListener('input', calc); $(id).addEventListener('submit', (e) => e.preventDefault()); });
  calc();
}

// ---- router -------------------------------------------------------------------------------------------------------------
async function route() {
  const [path, query] = (location.hash.replace(/^#/, '') || '/').split('?');
  const params = new URLSearchParams(query || '');
  const parts = path.split('/').filter(Boolean);
  document.body.classList.remove('menu-open');
  try {
    if (!parts.length) return home();
    switch (parts[0]) {
      case 'apply': return parts[1] ? apply(parts[1], params.get('draft') ? +params.get('draft') : null, params.get('invite')) : chooser();
      case 'login': return S.me ? (location.hash = '#/home') : authScreen('login');
      case 'register': return S.me ? (location.hash = '#/home') : authScreen('register');
      case 'forgot': return forgot();
      case 'reset': return reset(params);
      case 'tools': return tools();
      case 'home': case 'applications': case 'profile':
        if (!(await loadMe())) { authScreen('login', { next: location.hash }); if (S.staff) toast('You are signed in with a staff account — sign out of the CRM to use the client portal.', true); return; }
        return parts[0] === 'home' ? dashboard() : parts[0] === 'profile' ? profile() : detail(decodeURIComponent(parts[1] || ''));
      default: return home();
    }
  } catch (e) {
    shell(`<div class="wrap page"><div class="empty"><h2>Something went wrong</h2><p style="margin-top:8px">${esc(e.message)}</p><p style="margin-top:12px"><a href="#/">Home</a></p></div></div>`);
  }
}

document.addEventListener('click', (e) => {
  const m = e.target.closest('[data-act=menu]');
  if (m) { const nav = $('.top nav'); const open = nav.classList.toggle('open'); m.setAttribute('aria-expanded', open); return; }
  const go = e.target.closest('[data-go]');
  if (go) { S.scrollTo = go.dataset.go; if (location.hash === '#/' || location.hash === '') { e.preventDefault(); home(); } }
  const g = e.target.closest('[data-goto]');
  if (g && S.wiz) { e.preventDefault(); readConsents(); S.wiz.step = +g.dataset.goto; renderWizard(); }
  const prev = e.target.closest('[data-act=prev]');
  if (prev && S.wiz) { const form = $('#step'); if (form) readStep(form); readConsents(); S.wiz.errors = {}; S.wiz.step = Math.max(0, S.wiz.step - 1); renderWizard(); }
});
window.addEventListener('hashchange', route);

(async function boot() {
  try {
    S.info = await api('/portal/info');
    S.info.banks_count = S.info.banks_count || null;
    document.title = S.info.company.name + ' — Client portal';
  } catch (e) {
    app.innerHTML = '<div class="loading"><p>We could not load the portal. Please check your connection and reload.</p></div>';
    return;
  }
  await loadMe();
  route();
})();
