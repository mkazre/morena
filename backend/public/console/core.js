// Console building blocks: safe templates, API, forms, in-page panels, tables, charts. No browser pop-ups anywhere:
// every action opens a panel in the page (panel()) or a row (rowPanel()).

// ---- safe templates: everything is escaped unless it is itself a template or raw() --------------------------
class Raw { constructor(s) { this.s = s; } toString() { return this.s; } }
export const raw = (s) => new Raw(String(s));
const escape = (v) => String(v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const part = (v) => (v == null || v === false || v === true ? '' : v instanceof Raw ? v.s : Array.isArray(v) ? v.map(part).join('') : escape(v));
export const html = (s, ...v) => new Raw(s.reduce((out, x, i) => out + x + (i < v.length ? part(v[i]) : ''), ''));
export const put = (el, tpl) => { el.innerHTML = part(tpl); return el; };
export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
export const on = (root, type, sel, fn) => root.addEventListener(type, (e) => { const t = e.target.closest && e.target.closest(sel); if (t && root.contains(t)) fn(e, t); });
export const icon = (n) => html`<span class="i i-${n}" aria-hidden="true"></span>`;

// ---- words and numbers ---------------------------------------------------------------------------------------
export const R = (n) => 'R ' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).replace(/,/g, ' ');
export const R0 = (n) => 'R ' + Math.round(Number(n || 0)).toLocaleString('en-US').replace(/,/g, ' ');
export const short = (n) => (n >= 1e6 ? 'R' + (n / 1e6).toFixed(1).replace(/\.0$/, '') + 'm' : n >= 1e4 ? 'R' + Math.round(n / 1e3) + 'k' : 'R' + Math.round(n).toLocaleString('en-US').replace(/,/g, ' '));
export const n0 = (n) => Number(n || 0).toLocaleString('en-US').replace(/,/g, ' ');
export const day = (v) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
export const dt = (v) => (v ? new Date(v).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—');
export const iso = (v) => (v ? new Date(v).toISOString().slice(0, 10) : '');
export const today = () => { const d = new Date(); return new Date(d - d.getTimezoneOffset() * 6e4).toISOString().slice(0, 10); };
export function ago(v) {
  if (!v) return 'never';
  const s = (Date.now() - new Date(v)) / 1000;
  if (s < 60) return 'just now';
  for (const [d, w] of [[31536000, 'year'], [2592000, 'month'], [86400, 'day'], [3600, 'hour'], [60, 'minute']]) if (s >= d) { const k = Math.floor(s / d); return k + ' ' + w + (k > 1 ? 's' : '') + ' ago'; }
}
export const inDays = (v) => { const d = Math.ceil((new Date(v) - Date.now()) / 864e5); return d < 0 ? Math.abs(d) + ' day' + (d === -1 ? '' : 's') + ' ago' : d === 0 ? 'today' : d === 1 ? 'tomorrow' : 'in ' + d + ' days'; };
export const initials = (n) => String(n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('');
export const size = (b) => (b == null ? '—' : b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');
export const plural = (n, w) => n0(n) + ' ' + w + (n === 1 ? '' : 's');

const TONES = { trialing: 'info', active: 'ok', past_due: 'warn', suspended: 'bad', locked: 'bad', failed: 'bad', cancelled: '', provisioning: 'info', paid: 'ok', open: 'warn', void: '', complete: 'ok', pending: 'info',
  new: 'info', contacted: 'brand', demo: 'brand', proposal: 'warn', won: 'ok', lost: '', good: 'ok', watch: 'warn', risk: 'bad', none: '', live: 'ok', published: 'ok', draft: '', scheduled: 'info', ended: '', off: '', invited: 'info' };
const WORDS = { past_due: 'Overdue', trialing: 'Trial', suspended: 'Read-only', provisioning: 'Setting up', none: '—', risk: 'At risk', good: 'Healthy', watch: 'Watch' };
export const tag = (s, word) => (s === 'none' ? html`<span class="muted">—</span>` : html`<span class="tag ${TONES[s] ?? ''}">${word || WORDS[s] || String(s).charAt(0).toUpperCase() + String(s).slice(1).replace(/_/g, ' ')}</span>`);

// ---- session & API -------------------------------------------------------------------------------------------
export const state = { me: null, product: 'Morena CRM', domain: location.hostname, version: '' };
export const can = (what) => !!state.me && state.me.can.includes(what);
let signedOut = () => {};
export const onSignedOut = (fn) => { signedOut = fn; };
const xsrf = () => decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');

export async function api(path, { method = 'GET', body, retry = true } = {}) {
  if (method !== 'GET' && !xsrf()) await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' }).catch(() => {});
  let res;
  try {
    res = await fetch('/platform/api/' + path, { method, credentials: 'same-origin', headers: { Accept: 'application/json', ...(body instanceof FormData ? {} : { 'Content-Type': 'application/json' }), 'X-XSRF-TOKEN': xsrf() }, body: body instanceof FormData ? body : body ? JSON.stringify(body) : undefined });
  } catch (e) { throw Object.assign(new Error('No connection. Check your internet and try again.'), { errors: {} }); }
  if (res.status === 419 && retry) { await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' }).catch(() => {}); return api(path, { method, body, retry: false }); }
  const data = await res.json().catch(() => ({}));
  if (res.status === 401) { state.me = null; signedOut(); throw Object.assign(new Error('Please sign in again.'), { errors: {}, status: 401 }); }
  if (!res.ok) {
    const first = data.errors && Object.values(data.errors)[0];
    throw Object.assign(new Error(res.status === 429 ? 'Too many tries. Wait a few minutes.' : res.status === 500 ? 'Something went wrong on the server.' : data.message || (first && first[0]) || 'Something went wrong.'), { errors: data.errors || {}, status: res.status, data });
  }
  return data;
}

/** Short confirmation in the corner (nothing to click). */
export function flash(msg, bad) {
  const el = document.createElement('div');
  if (bad) el.className = 'bad';
  put(el, html`${icon(bad ? 'alert' : 'check-circle')}<span>${msg}</span>`);
  $('#flash').appendChild(el);
  setTimeout(() => el.remove(), bad ? 7000 : 4000);
}
export async function run(fn, ok) { try { const out = await fn(); if (ok) flash(typeof ok === 'function' ? ok(out) : ok); return out; } catch (e) { if (e.status !== 401) flash(e.message, true); return null; } }
export const go = (hash) => { location.hash = hash; };
export async function copy(text, btn) { try { await navigator.clipboard.writeText(text); flash('Copied'); } catch (e) { const r = document.createRange(); r.selectNodeContents(btn); getSelection().removeAllRanges(); getSelection().addRange(r); } }

// ---- forms --------------------------------------------------------------------------------------------------
/** A form field. type: text, email, number, money, date, datetime, password, textarea, select, check, switch, picks (one), chips (many) */
export function field(f) {
  const id = 'f-' + f.name + '-' + Math.random().toString(36).slice(2, 7);
  const req = f.required ? raw(' required') : '';
  const v = f.value ?? '';
  const a = html`id="${id}" name="${f.name}"${req} ${f.placeholder ? html`placeholder="${f.placeholder}"` : ''} ${f.min != null ? html`min="${f.min}"` : ''} ${f.max != null ? html`max="${f.max}"` : ''} ${f.auto ? html`autocomplete="${f.auto}"` : ''}`;
  const opts = (f.options || []).map((o) => (typeof o === 'object' ? o : { value: o, label: o }));
  let input;
  switch (f.type) {
    case 'textarea': input = html`<textarea class="inp" rows="${f.rows || 4}" ${a}>${v}</textarea>`; break;
    case 'select': input = html`<select class="inp" ${a}>${opts.map((o) => html`<option value="${o.value ?? ''}" ${String(o.value ?? '') === String(v) ? raw('selected') : ''}>${o.label}</option>`)}</select>`; break;
    case 'check': case 'switch': return html`<div class="f ${f.half ? '' : 'full'}" data-type="bool"><label class="${f.type}"><input type="checkbox" id="${id}" name="${f.name}" ${v ? raw('checked') : ''}>${f.type === 'switch' ? raw('<i></i>') : ''}<span><b>${f.label}</b>${f.hint ? html`<small>${f.hint}</small>` : ''}</span></label><div class="err" data-err="${f.name}"></div></div>`;
    case 'picks': input = html`<div class="picks" role="radiogroup">${opts.map((o) => html`<label class="pick"><input type="radio" name="${f.name}" value="${o.value}" ${String(o.value) === String(v) ? raw('checked') : ''}><b>${o.label}</b>${o.sub ? html`<small>${o.sub}</small>` : ''}</label>`)}</div>`; break;
    case 'chips': input = html`<div class="chips">${opts.map((o) => html`<label class="chip"><input type="checkbox" name="${f.name}" value="${o.value}" data-many ${(f.value || []).map(String).includes(String(o.value)) ? raw('checked') : ''}>${o.label}</label>`)}</div>`; break;
    case 'money': input = html`<div class="addon"><span>R</span><input class="inp" type="number" step="0.01" inputmode="decimal" ${a} value="${v}">${f.suffix ? html`<span>${f.suffix}</span>` : ''}</div>`; break;
    case 'password': input = html`<div class="pw"><input class="inp" type="password" ${a}><button type="button" data-show>Show</button></div>`; break;
    case 'datetime': input = html`<input class="inp" type="datetime-local" ${a} value="${v}">`; break;
    default: input = html`<input class="inp" type="${f.type || 'text'}" ${f.type === 'number' ? raw('inputmode="numeric" step="any"') : ''} ${a} value="${v}">`;
      if (f.prefix || f.suffix) input = html`<div class="addon">${f.prefix ? html`<span>${f.prefix}</span>` : ''}${input}${f.suffix ? html`<span>${f.suffix}</span>` : ''}</div>`;
  }
  const lab = ['picks', 'chips'].includes(f.type) ? html`<span class="lab">${f.label}</span>` : html`<label for="${id}">${f.label}${f.required ? '' : f.optional ? html` <span class="muted">(optional)</span>` : ''}</label>`;
  return html`<div class="f ${f.half || f.third ? '' : 'full'}" data-field="${f.name}">${f.label ? lab : ''}${input}${f.hint ? html`<div class="hint">${f.hint}</div>` : ''}<div class="err" data-err="${f.name}"></div></div>`;
}
export const fields = (list, cls = '') => html`<div class="fields ${cls}">${list.map((f) => (f instanceof Raw ? f : field(f)))}</div>`;

export function values(form) {
  const out = {};
  for (const el of form.elements) {
    if (!el.name || el.disabled) continue;
    if (el.dataset.many !== undefined) { (out[el.name] ||= []); if (el.checked) out[el.name].push(el.value); continue; }
    if (el.type === 'checkbox') out[el.name] = el.checked;
    else if (el.type === 'radio') { if (el.checked) out[el.name] = el.value; else if (!(el.name in out)) out[el.name] = null; }
    else if (el.type === 'number') out[el.name] = el.value === '' ? null : Number(el.value);
    else out[el.name] = el.value.trim() === '' ? null : el.value.trim();
  }
  return out;
}

/** Wire a form: busy button, errors under the right field, message at the bottom. */
export function bind(form, submit, done) {
  form.noValidate = true;
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = e.submitter && e.submitter.type === 'submit' ? e.submitter : $('button[type=submit]', form);
    const msg = $('.form-msg', form);
    $$('[data-err]', form).forEach((x) => { x.textContent = ''; });
    $$('[aria-invalid]', form).forEach((x) => x.removeAttribute('aria-invalid'));
    if (msg) msg.textContent = '';
    const miss = $$('[required]', form).filter((x) => !x.value.trim());
    const fail = (name, text) => { const slot = $(`[data-err="${CSS.escape(name)}"]`, form); const input = form.elements[name]; if (slot) slot.textContent = text; if (input && input.setAttribute) input.setAttribute('aria-invalid', 'true'); return !!slot; };
    if (miss.length) { miss.forEach((x) => fail(x.name, 'Required')); miss[0].focus(); return; }
    const keep = btn && btn.innerHTML;
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spin sm"></span> ' + btn.textContent; }
    try {
      const out = await submit(values(form), btn);
      if (btn && btn.isConnected) { btn.disabled = false; btn.innerHTML = keep; }
      if (done) done(out);
    } catch (err) {
      if (btn) { btn.disabled = false; btn.innerHTML = keep; }
      let placed = false;
      for (const [k, m] of Object.entries(err.errors || {})) placed = fail(k, m[0]) || fail(k.split('.')[0], m[0]) || placed;
      if (msg && !placed) msg.textContent = err.message;
      const bad = $('[aria-invalid]', form);
      if (bad) bad.focus();
    }
  });
}
document.addEventListener('click', (e) => { const b = e.target.closest && e.target.closest('[data-show]'); if (b) { const i = b.previousElementSibling; i.type = i.type === 'password' ? 'text' : 'password'; b.textContent = i.type === 'password' ? 'Show' : 'Hide'; } });

/**
 * An action in the page: opens under the header (or wherever the slot is), closes with Cancel, Esc or the cross.
 * typed: text that must be typed to go ahead with something serious.
 */
export function panel(slot, { title, intro, list = [], cls = '', submit = 'Save', danger = false, typed, extra, onSubmit, onDone, setup }) {
  const all = typed ? [...list, { name: '_typed', label: 'Type ' + typed + ' to confirm', required: true, auto: 'off' }] : list;
  put(slot, html`<section class="panel ${danger ? 'danger' : ''}" aria-label="${title}"><header><div><h2>${title}</h2>${intro ? html`<p>${intro}</p>` : ''}</div><button type="button" class="icon-btn" data-close aria-label="Close">${icon('x')}</button></header>
    <form>${all.length ? fields(all, cls) : ''}${extra || ''}<div class="form-foot"><button type="submit" class="btn ${danger ? 'danger solid' : 'primary'}">${submit}</button><button type="button" class="btn ghost" data-close>Cancel</button><span class="form-msg" role="alert"></span></div></form></section>`);
  const close = () => { put(slot, ''); slot.dispatchEvent(new Event('closed')); };
  $$('[data-close]', slot).forEach((b) => b.addEventListener('click', close));
  slot.onkeydown = (e) => { if (e.key === 'Escape') close(); };
  const form = $('form', slot);
  bind(form, async (v, btn) => {
    if (typed) { if (String(v._typed || '').toLowerCase() !== typed.toLowerCase()) throw Object.assign(new Error(''), { errors: { _typed: ['Type exactly: ' + typed] } }); delete v._typed; }
    return onSubmit(v, btn);
  }, (out) => { if (out === false) return; close(); if (onDone) onDone(out); });
  if (setup) setup(form);
  slot.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  const first = $('input:not([type=hidden]):not([type=radio]):not([type=checkbox]), select, textarea', form) || $('button[type=submit]', form);
  if (first) first.focus({ preventScroll: true });
  return close;
}

/** The same, opened under a table row. */
export function rowPanel(btn, opts) {
  const tr = btn.closest('tr');
  const next = tr.nextElementSibling;
  if (next && next.classList.contains('x')) next.remove();
  $$('tr.x', tr.parentNode).forEach((x) => x.remove());
  const x = document.createElement('tr');
  x.className = 'x';
  x.innerHTML = `<td colspan="${tr.children.length}"><div class="slot"></div></td>`;
  tr.after(x);
  const slot = $('.slot', x);
  slot.addEventListener('closed', () => x.remove());
  return panel(slot, opts);
}

// ---- tables ---------------------------------------------------------------------------------------------------
/** columns: {key, label, cls, render(row), sort(row), csv(row)}; first column is the headline on phones. */
export function table(el, { columns, rows, href, empty, per = 25, sort, dir = -1, csv }) {
  let page = 0, key = sort || null, way = dir;
  const draw = () => {
    const col = columns.find((c) => c.key === key);
    const val = (r) => (col.sort ? col.sort(r) : r[key]);
    const list = col ? [...rows].sort((a, b) => { const x = val(a) ?? '', y = val(b) ?? ''; return (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true })) * way; }) : rows;
    const pages = Math.max(1, Math.ceil(list.length / per));
    page = Math.min(page, pages - 1);
    const shown = list.slice(page * per, page * per + per);
    put(el, rows.length ? html`<div class="tw"><table class="t"><thead><tr>${columns.map((c) => html`<th class="${c.cls || ''}" ${c.key === key ? html`aria-sort="${way > 0 ? 'ascending' : 'descending'}"` : ''}>${c.label && (c.sort || c.sortable) ? html`<button type="button" data-sort="${c.key}">${c.label}${c.key === key ? (way > 0 ? ' ↑' : ' ↓') : ''}</button>` : c.label}</th>`)}</tr></thead>
      <tbody>${shown.map((r) => html`<tr class="${href ? 'go' : ''}" ${href ? html`data-href="${href(r)}"` : ''} data-i="${rows.indexOf(r)}">${columns.map((c, i) => html`<td class="${c.cls || ''} ${i === 0 ? 'lead' : ''}" data-l="${c.label || ''}"><div class="c">${c.render ? c.render(r) : r[c.key]}</div></td>`)}</tr>`)}</tbody></table></div>
      ${pages > 1 || csv ? html`<div class="pager"><span>${n0(rows.length)} in total</span><span class="row">${csv ? html`<button class="btn sm ghost" data-csv>${icon('download')} CSV</button>` : ''}${pages > 1 ? html`<button class="btn sm" data-pg="-1" ${page === 0 ? raw('disabled') : ''}>Back</button><span>${page + 1} / ${pages}</span><button class="btn sm" data-pg="1" ${page >= pages - 1 ? raw('disabled') : ''}>Next</button>` : ''}</span></div>` : ''}`
      : html`<div class="empty">${icon(empty?.icon || 'inbox')}<b>${empty?.title || 'Nothing here yet'}</b>${empty?.text || ''}</div>`);
  };
  draw();
  if (el._wired) { el._table = { draw, rows, columns }; } else { el._wired = true; }
  el.onclick = (e) => {
    const s = e.target.closest('[data-sort]'), p = e.target.closest('[data-pg]'), x = e.target.closest('[data-csv]');
    if (s) { way = key === s.dataset.sort ? -way : 1; key = s.dataset.sort; draw(); return; }
    if (p) { page += +p.dataset.pg; draw(); el.scrollIntoView({ block: 'nearest' }); return; }
    if (x) { toCsv(csv, columns, rows); return; }
    const tr = e.target.closest('tr.go');
    if (tr && !e.target.closest('a,button,input,select,label,.panel') && !String(getSelection())) go(tr.dataset.href);
  };
}
export function toCsv(name, columns, rows) {
  const cell = (v) => { let s = v == null ? '' : String(v); if (/^[=+\-@\t]/.test(s) && isNaN(Number(s))) s = "'" + s; return '"' + s.replace(/"/g, '""') + '"'; };
  const cols = columns.filter((c) => c.label);
  const text = [cols.map((c) => cell(c.label)).join(','), ...rows.map((r) => cols.map((c) => cell(c.csv ? c.csv(r) : c.sort ? c.sort(r) : r[c.key])).join(','))].join('\r\n');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob(['﻿' + text], { type: 'text/csv' }));
  a.download = name + '-' + today() + '.csv';
  a.click();
  setTimeout(() => URL.revokeObjectURL(a.href), 5000);
}

// ---- charts: one brand colour, labelled, with hover and a table view -------------------------------------------
const nice = (max) => { if (max <= 0) return 1; const p = 10 ** Math.floor(Math.log10(max)); for (const m of [1, 2, 2.5, 5, 10]) if (max <= m * p) return m * p; };
const asTable = (data, fmt) => html`<details class="astable"><summary>Show as a table</summary><table>${data.map((d) => html`<tr><td>${d.label}</td><td class="num strong">${fmt(d.value)}</td></tr>`)}</table></details>`;

/** Monthly columns (kind 'bar') or a line with a light fill (kind 'line'). data: [{label, value, note}] */
export function chart(el, data, { kind = 'bar', fmt = n0, axis = fmt, label = '' } = {}) {
  const phone = innerWidth < 760; // drawn smaller there, so the labels stay readable
  const W = phone ? 350 : 720, H = phone ? 200 : 240, L = phone ? 44 : 52, B = 26, T = 18, n = data.length;
  const top = nice(Math.max(...data.map((d) => d.value), 0)) || 1;
  const x = (i) => L + ((W - L) / n) * (i + 0.5);
  const y = (v) => T + (H - T - B) * (1 - v / top);
  const ticks = [0, 0.5, 1].map((t) => t * top);
  const bw = Math.min(24, ((W - L) / n) * 0.62);
  const last = data[n - 1], pts = data.map((d, i) => x(i).toFixed(1) + ',' + y(d.value).toFixed(1)).join(' ');
  const peak = data.reduce((a, d, i) => (d.value > data[a].value ? i : a), 0);
  const marks = kind === 'bar'
    ? data.map((d, i) => { const h = Math.max(0, y(0) - y(d.value)), r = Math.min(4, h); return d.value > 0 ? `<path class="mark" data-m="${i}" fill="#7a1528" d="M${x(i) - bw / 2},${y(0)} v${-(h - r)} q0,${-r} ${r},${-r} h${bw - 2 * r} q${r},0 ${r},${r} v${h - r} z"/>` : ''; }).join('')
    : `<polygon points="${x(0)},${y(0)} ${pts} ${x(n - 1)},${y(0)}" fill="#7a1528" opacity=".1"/><polyline points="${pts}" fill="none" stroke="#7a1528" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/><circle cx="${x(n - 1)}" cy="${y(last.value)}" r="5" fill="#7a1528" stroke="#fff" stroke-width="2"/><g data-cross style="display:none"><line y1="${T}" y2="${y(0)}" stroke="#cfc7c1"/><circle r="5" fill="#7a1528" stroke="#fff" stroke-width="2"/></g>`;
  const cap = kind === 'bar' ? peak : n - 1;
  const every = n > 8 ? (phone ? 3 : 2) : 1;
  put(el, html`<div class="chart">${raw(`<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${escape(label)}">
    ${ticks.map((t) => `<line x1="${L}" x2="${W}" y1="${y(t)}" y2="${y(t)}" stroke="#efeae6"/><text x="${L - 10}" y="${y(t) + 4}" text-anchor="end">${escape(axis(t))}</text>`).join('')}
    ${marks}${data[cap].value > 0 ? `<text class="val" x="${Math.min(W - 4, x(cap))}" y="${y(data[cap].value) - 9}" text-anchor="${cap === n - 1 ? 'end' : 'middle'}">${escape(fmt(data[cap].value))}</text>` : ''}
    ${data.map((d, i) => ((n - 1 - i) % every ? '' : `<text x="${x(i)}" y="${H - 6}" text-anchor="middle">${escape(d.label.slice(0, 3))}</text>`)).join('')}
    ${data.map((d, i) => `<rect class="hit" data-i="${i}" x="${x(i) - (W - L) / n / 2}" y="0" width="${(W - L) / n}" height="${H}"/>`).join('')}</svg>`)}<div class="tip"></div></div>${asTable(data, fmt)}`);
  const box = $('.chart', el), tip = $('.tip', el), cross = $('[data-cross]', el);
  on(box, 'pointerover', '.hit', (e, r) => {
    const i = +r.dataset.i, d = data[i], k = box.clientWidth / W;
    put(tip, html`<b>${fmt(d.value)}</b>${d.label}${d.note ? html` · ${d.note}` : ''}`);
    tip.style.left = Math.min(box.clientWidth - 70, Math.max(70, x(i) * k)) + 'px';
    tip.style.top = y(d.value) * k + 'px';
    tip.classList.add('on');
    $$('.mark', box).forEach((m) => m.classList.toggle('on', m.dataset.m === String(i)));
    if (cross) { cross.style.display = ''; $('line', cross).setAttribute('x1', x(i)); $('line', cross).setAttribute('x2', x(i)); $('circle', cross).setAttribute('cx', x(i)); $('circle', cross).setAttribute('cy', y(d.value)); }
  });
  box.addEventListener('pointerleave', () => { tip.classList.remove('on'); if (cross) cross.style.display = 'none'; $$('.mark', box).forEach((m) => m.classList.remove('on')); });
}
export const hbars = (data, fmt = n0) => { const max = Math.max(1, ...data.map((d) => d.value)); return html`<div class="hbars">${data.map((d) => html`<div title="${d.label}: ${fmt(d.value)}"><span>${d.label}</span><div class="bar"><i style="width:${(d.value / max) * 100}%"></i></div><b class="num">${fmt(d.value)}${d.note ? html` <span class="muted small">${d.note}</span>` : ''}</b></div>`)}</div>`; };
export const meter = (used, limit) => { const p = limit ? Math.min(100, (used / limit) * 100) : 0; return html`<div class="bar ${limit && p >= 100 ? 'bad' : p >= 80 ? 'warn' : ''}"><i style="width:${limit ? p : 0}%"></i></div>`; };

// ---- page pieces -----------------------------------------------------------------------------------------------
export const head = (title, text, actions = '') => html`<div class="page-head"><div><h1 tabindex="-1">${title}</h1>${text ? html`<p>${text}</p>` : ''}</div>${actions ? html`<div class="row">${actions}</div>` : ''}</div>`;
export const tile = (ic, k, v, s = '') => html`<div class="tile"><div class="k"><span class="ico">${icon(ic)}</span>${k}</div><div class="v">${v}</div><div class="s">${s}</div></div>`;
export const skyline = raw('<svg class="sky" viewBox="0 0 600 180" preserveAspectRatio="xMidYMax slice" aria-hidden="true"><path fill="#fff" fill-rule="evenodd" d="M0 180V122h38V180zM44 180V140l26.0 -24 26.0 24V180zM102 180V76h34V180zM140 180V106h46V180zM192 180V134l29.0 -28 29.0 28V180zM256 180V48h30V180zM290 180V88h44V180zM340 180V142l25.0 -22 25.0 22V180zM396 180V68h40V180zM440 180V114h32V180zM478 180V130l30.0 -30 30.0 30V180zM544 180V96h56V180zM6.5 134h6v9h-6zM25.5 134h6v9h-6zM6.5 154h6v9h-6zM25.5 154h6v9h-6zM107.5 88h6v9h-6zM124.5 88h6v9h-6zM107.5 108h6v9h-6zM124.5 108h6v9h-6zM107.5 128h6v9h-6zM124.5 128h6v9h-6zM107.5 148h6v9h-6zM124.5 148h6v9h-6zM148.5 118h6v9h-6zM171.5 118h6v9h-6zM148.5 138h6v9h-6zM171.5 138h6v9h-6zM148.5 158h6v9h-6zM171.5 158h6v9h-6zM260.5 60h6v9h-6zM275.5 60h6v9h-6zM260.5 80h6v9h-6zM275.5 80h6v9h-6zM260.5 100h6v9h-6zM275.5 100h6v9h-6zM260.5 120h6v9h-6zM275.5 120h6v9h-6zM260.5 140h6v9h-6zM275.5 140h6v9h-6zM298.0 100h6v9h-6zM320.0 100h6v9h-6zM298.0 120h6v9h-6zM320.0 120h6v9h-6zM298.0 140h6v9h-6zM320.0 140h6v9h-6zM403.0 80h6v9h-6zM423.0 80h6v9h-6zM403.0 100h6v9h-6zM423.0 100h6v9h-6zM403.0 120h6v9h-6zM423.0 120h6v9h-6zM403.0 140h6v9h-6zM423.0 140h6v9h-6zM445.0 126h6v9h-6zM461.0 126h6v9h-6zM445.0 146h6v9h-6zM461.0 146h6v9h-6zM550.3 108h6v9h-6zM569.0 108h6v9h-6zM587.7 108h6v9h-6zM550.3 128h6v9h-6zM569.0 128h6v9h-6zM587.7 128h6v9h-6zM550.3 148h6v9h-6zM569.0 148h6v9h-6zM587.7 148h6v9h-6z"/></svg>');
export const loading = html`<div class="empty"><span class="spin"></span></div>`;
