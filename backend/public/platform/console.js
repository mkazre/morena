// Platform console (our staff): agencies, packages, billing, leads. Talks to /platform/api (session + 2FA).
const $app = document.getElementById('app');
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const R = (n) => 'R ' + Number(n || 0).toLocaleString('en-ZA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const day = (v) => (v ? new Date(v).toLocaleDateString('en-ZA', { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
const tag = (s) => `<span class="tag t-${esc(s)}">${esc(String(s).replace('_', ' '))}</span>`;
let me = null;

function toast(msg) {
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.style.display = 'block';
  clearTimeout(toast.t);
  toast.t = setTimeout(() => (t.style.display = 'none'), 4000);
}

function xsrf() {
  return decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
}

async function api(path, { method = 'GET', body } = {}) {
  if (method !== 'GET' && !xsrf()) await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' }).catch(() => {});
  const res = await fetch('/platform/api/' + path, { method, credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() }, body: body ? JSON.stringify(body) : undefined });
  const data = await res.json().catch(() => ({}));
  if (res.status === 401) { me = null; renderLogin(); throw new Error('Please sign in'); }
  if (!res.ok) { const e = data.errors ? Object.values(data.errors)[0][0] : data.message; throw new Error(e || 'Something went wrong'); }
  return data;
}

async function run(fn, ok) {
  try { const out = await fn(); if (ok) toast(ok); return out; } catch (e) { toast(e.message); return null; }
}

// ---- sign in -----------------------------------------------------------------------------------

function renderLogin(step = {}) {
  $app.innerHTML = `<div class="login card"><div class="card-title">Platform console</div>
    <form id="lf">
      <div class="field"><label for="em">Email</label><input class="inp" id="em" type="email" autocomplete="username" required value="${esc(step.email || '')}"></div>
      <div class="field"><label for="pw">Password</label><input class="inp" id="pw" type="password" autocomplete="current-password" required value="${esc(step.password || '')}"></div>
      ${step.setup ? `<p class="muted small">Set up two-factor sign-in: scan this with Google or Microsoft Authenticator.</p><div id="qr" style="width:180px;margin:8px 0"></div><p class="small" style="font-family:monospace">${esc(step.setup.secret)}</p>` : ''}
      ${step.setup || step.code ? `<div class="field"><label for="cd">6-digit code</label><input class="inp" id="cd" inputmode="numeric" autocomplete="one-time-code" required></div>` : ''}
      <p class="small" style="color:var(--danger)" id="lm">${esc(step.message || '')}</p>
      <button class="btn btn-primary" style="width:100%;justify-content:center">Sign in</button>
    </form></div>`;
  if (step.setup) drawQr(step.setup.uri);
  document.getElementById('lf').onsubmit = async (e) => {
    e.preventDefault();
    const body = { email: em.value, password: pw.value, code: window.cd ? cd.value : '' };
    try {
      const out = await api('login', { method: 'POST', body });
      if (out.needs_setup) return renderLogin({ ...body, setup: out, message: out.message });
      if (out.needs_code) return renderLogin({ ...body, code: true, message: out.message });
      me = out.user;
      route();
    } catch (err) { document.getElementById('lm').textContent = err.message; }
  };
}

function drawQr(text) {
  const go = () => { const q = window.qrcode(0, 'M'); q.addData(text); q.make(); document.getElementById('qr').innerHTML = q.createSvgTag({ cellSize: 4, margin: 2, scalable: true }); };
  if (window.qrcode) return go();
  const s = document.createElement('script');
  s.src = '../assets/vendor/qrcode.js';
  s.onload = go;
  document.head.appendChild(s);
}

// ---- layout ------------------------------------------------------------------------------------

const PAGES = [['dashboard', 'Dashboard'], ['tenants', 'Agencies'], ['plans', 'Packages'], ['invoices', 'Invoices'], ['leads', 'Sales leads'], ['users', 'Console users']];

function layout(active, html) {
  $app.innerHTML = `<div class="shell"><nav class="side" aria-label="Console"><div class="brand">Platform console</div>
    ${PAGES.map(([k, l]) => `<a href="#/${k}" class="${active === k ? 'on' : ''}">${l}</a>`).join('')}
    <a href="#" id="so" style="margin-top:20px">Sign out · ${esc(me.name)}</a></nav><main>${html}</main></div>`;
  document.getElementById('so').onclick = async (e) => { e.preventDefault(); await run(() => api('logout', { method: 'POST' })); me = null; renderLogin(); };
}

async function route() {
  if (!me) {
    const out = await fetch('/platform/api/me', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!out.ok) return renderLogin();
    me = (await out.json()).user;
  }
  const [, page, id] = (location.hash || '#/dashboard').split('/');
  try {
    if (page === 'tenant' && id) return await tenantPage(id);
    return await ({ dashboard, tenants, plans, invoices, leads, users }[page] || dashboard)();
  } catch (e) { toast(e.message); }
}
window.addEventListener('hashchange', route);

// ---- pages -------------------------------------------------------------------------------------

async function dashboard() {
  const d = await api('dashboard');
  const max = Math.max(1, ...d.revenue.map((m) => m.total));
  const kpi = (l, v, s = '') => `<div class="kpi"><div class="kpi-label">${l}</div><div class="kpi-value">${v}</div><div class="kpi-sub">${s}</div></div>`;
  layout('dashboard', `<div class="page-head"><div><h1>Dashboard</h1><p>Agencies, revenue and what needs attention.</p></div></div>
    <div class="grid grid-4" style="margin-bottom:16px">${kpi('MRR', R(d.mrr), d.paying + ' paying agencies')}${kpi('ARPU', R(d.arpu), 'per paying agency / month')}
    ${kpi('New sign-ups', d.signups_30d, 'last 30 days · ' + d.cancelled_30d + ' cancelled')}${kpi('Unpaid invoices', R(d.open_invoices.total), d.open_invoices.count + ' open')}</div>
    <div class="grid grid-main"><div class="card"><div class="card-title">Revenue received (12 months)</div><div class="bars" style="margin-bottom:24px">
      ${d.revenue.map((m) => `<div style="height:${(m.total / max) * 100}%" title="${esc(m.month)}: ${R(m.total)}"><span>${esc(m.month)}</span></div>`).join('')}</div></div>
    <div class="stack"><div class="card"><div class="card-title">Agencies by status</div>${Object.entries(d.counts).map(([s, n]) => `<div class="btn-row" style="justify-content:space-between;padding:4px 0">${tag(s)}<strong>${n}</strong></div>`).join('') || '<p class="muted">None yet.</p>'}</div>
    <div class="card"><div class="card-title">Trials ending this week</div>${d.trials_ending.map((t) => `<div style="padding:4px 0"><a class="link" href="#/tenant/${t.id}">${esc(t.name)}</a> <span class="muted small">${day(t.trial_ends_at)}</span></div>`).join('') || '<p class="muted small">None.</p>'}
    <p class="small" style="margin-top:10px"><a class="link" href="#/leads">${d.new_leads} new sales leads →</a></p></div></div></div>`);
}

async function tenants() {
  const q = new URLSearchParams(location.hash.split('?')[1] || '');
  const d = await api('tenants?' + q.toString());
  layout('tenants', `<div class="page-head"><div><h1>Agencies</h1><p>${d.data.length} shown.</p></div><button class="btn btn-primary" id="nt">+ New workspace</button></div>
    <div class="btn-row" style="margin-bottom:12px"><input class="inp" id="tq" placeholder="Search name, address or email" style="max-width:280px" value="${esc(q.get('q') || '')}">
    <select class="sel" id="ts" style="max-width:180px"><option value="">All statuses</option>${['trialing', 'active', 'past_due', 'suspended', 'locked', 'cancelled', 'failed', 'provisioning'].map((s) => `<option ${q.get('status') === s ? 'selected' : ''}>${s}</option>`).join('')}</select></div>
    <div class="card flush"><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Agency</th><th>Address</th><th>Plan</th><th>Status</th><th>Trial / next bill</th><th class="num">Storage</th><th>Card</th><th>Created</th></tr></thead><tbody>
    ${d.data.map((t) => `<tr class="click" data-id="${t.id}"><td class="strong">${esc(t.name)}</td><td>${esc(t.host)}</td><td>${esc(t.plan || '—')} <span class="muted small">${esc(t.cycle)}</span></td><td>${tag(t.status)}</td>
      <td>${t.status === 'trialing' ? 'Trial to ' + day(t.trial_ends_at) : day(t.next_billing_at)}</td><td class="num">${t.storage_mb} MB</td><td>${t.card ? '✓' : ''}</td><td>${day(t.created_at)}</td></tr>`).join('') || '<tr><td colspan="8" class="muted">No agencies.</td></tr>'}
    </tbody></table></div></div>`);
  const go = () => { location.hash = '#/tenants?' + new URLSearchParams({ q: tq.value, status: ts.value }).toString(); };
  tq.onchange = go; ts.onchange = go;
  document.querySelectorAll('tr[data-id]').forEach((r) => (r.onclick = () => (location.hash = '#/tenant/' + r.dataset.id)));
  nt.onclick = async () => {
    const plans = (await api('plans')).data;
    const slug = prompt('Workspace address (e.g. acme → acme.' + location.host.replace(/^www\./, '') + ')'); if (!slug) return;
    const name = prompt('Agency name'); if (!name) return;
    const email = prompt('First admin email'); if (!email) return;
    const plan = prompt('Plan: ' + plans.map((p) => p.key).join(', '), 'starter'); if (!plan) return;
    const out = await run(() => api('tenants', { method: 'POST', body: { slug, name, email, plan } }), 'Workspace created — the admin was emailed');
    if (out) location.hash = '#/tenant/' + out.tenant.id;
  };
}

async function tenantPage(id) {
  const d = await api('tenants/' + id);
  const t = d.tenant;
  const act = (a, label, cls = '') => `<button class="btn btn-sm ${cls}" data-act="${a}">${label}</button>`;
  layout('tenants', `<div class="page-head"><div><h1>${esc(t.name)} ${tag(t.status)}</h1><p><a class="link" href="${esc(t.url)}" target="_blank" rel="noopener">${esc(t.host)}</a> · ${esc(t.email || '')} · ${esc(t.admin_name || '')} ${esc(t.mobile || '')}</p></div>
    <div class="btn-row">${act('impersonate', 'Support sign-in')}${act('extend_trial', 'Extend trial')}${t.status === 'suspended' || t.status === 'locked' || t.status === 'cancelled' ? act('reactivate', 'Reactivate') : act('suspend', 'Suspend', 'btn-danger')}
    ${act('set_plan', 'Change plan')}${act('set_addons', 'Add-ons')}${t.status === 'failed' ? act('retry_setup', 'Retry set-up', 'btn-primary') : ''}${t.status !== 'cancelled' ? act('cancel', 'Cancel', 'btn-danger') : ''}</div></div>
    <div class="grid grid-4" style="margin-bottom:16px">
      <div class="kpi"><div class="kpi-label">Plan</div><div class="kpi-value">${esc(t.plan ? t.plan.name : '—')}</div><div class="kpi-sub">${esc(t.billing_cycle)}</div></div>
      <div class="kpi"><div class="kpi-label">Trial ends</div><div class="kpi-value" style="font-size:17px">${day(t.trial_ends_at)}</div></div>
      <div class="kpi"><div class="kpi-label">Paid until</div><div class="kpi-value" style="font-size:17px">${day(t.current_period_end)}</div><div class="kpi-sub">${t.card ? 'Card saved' : 'No card'}</div></div>
      <div class="kpi"><div class="kpi-label">Storage</div><div class="kpi-value" style="font-size:17px">${((t.usage && t.usage.storage_bytes) / 1048576 || 0).toFixed(1)} MB</div><div class="kpi-sub">Add-ons: ${esc(JSON.stringify(t.addons || {}))}</div></div>
    </div>
    <div class="grid grid-main"><div class="stack">
      <div class="card flush"><div class="card-title" style="padding:16px 20px 0">Invoices</div><div class="tbl-wrap"><table class="tbl"><tbody>
        ${d.invoices.map((i) => `<tr><td class="strong">${esc(i.number)}</td><td>${day(i.created_at)}</td><td>${esc(i.description)}</td><td class="num">${R(i.total)}</td><td>${tag(i.status)}</td><td>${i.status === 'open' ? `<button class="btn btn-sm" data-void="${i.id}">Void</button>` : ''}</td></tr>`).join('') || '<tr><td class="muted">No invoices.</td></tr>'}
      </tbody></table></div></div>
      <div class="card flush"><div class="card-title" style="padding:16px 20px 0">Payments</div><div class="tbl-wrap"><table class="tbl"><tbody>
        ${d.payments.map((p) => `<tr><td>${esc(p.reference)}</td><td>${esc(p.method)}</td><td>${day(p.created_at)}</td><td class="num">${R(p.amount_cents / 100)}</td><td>${tag(p.status)}</td><td class="muted small">${esc(p.message || '')}</td></tr>`).join('') || '<tr><td class="muted">No payments.</td></tr>'}
      </tbody></table></div></div></div>
      <div class="card"><div class="card-title">Timeline</div>${d.events.map((e) => `<div style="padding:7px 0;border-top:1px solid var(--line-soft)"><div class="small strong">${esc(e.type)}</div><div class="small">${esc(e.message || '')}</div><div class="muted small">${new Date(e.created_at).toLocaleString('en-ZA')}</div></div>`).join('')}</div>
    </div>`);
  const post = (body, ok) => run(() => api('tenants/' + id + '/action', { method: 'POST', body }), ok).then((x) => x && route());
  document.querySelectorAll('[data-act]').forEach((b) => (b.onclick = async () => {
    const a = b.dataset.act;
    if (a === 'impersonate') {
      const reason = prompt('Reason for the support sign-in (logged for the agency):'); if (!reason) return;
      const out = await run(() => api('tenants/' + id + '/impersonate', { method: 'POST', body: { reason } }));
      if (out) window.open(out.url, '_blank', 'noopener');
      return;
    }
    if (a === 'extend_trial') { const days = parseInt(prompt('Extend the trial by how many days?', '7'), 10); if (days) post({ action: a, days }, 'Trial extended'); return; }
    if (a === 'set_plan') { const plan = prompt('Plan: ' + d.plans.map((p) => p.key).join(', '), t.plan ? t.plan.key : ''); if (!plan) return;
      const cycle = prompt('Cycle: monthly or annual', t.billing_cycle); post({ action: a, plan, cycle }, 'Plan changed'); return; }
    if (a === 'set_addons') { const raw = prompt('Add-ons as JSON, e.g. {"users":5,"storage_gb":50,"insight_reports":100}', JSON.stringify(t.addons || {})); if (raw == null) return;
      try { post({ action: a, addons: JSON.parse(raw || '{}') }, 'Add-ons saved'); } catch { toast('That is not valid JSON'); } return; }
    if (['suspend', 'cancel'].includes(a)) { const reason = prompt('Reason (logged):'); if (reason == null) return; post({ action: a, reason }, 'Done'); return; }
    post({ action: a }, 'Done');
  }));
  document.querySelectorAll('[data-void]').forEach((b) => (b.onclick = () => confirm('Void this invoice?') && post({ action: 'void_invoice', invoice_id: +b.dataset.void }, 'Invoice voided')));
}

async function plans() {
  const d = await api('plans');
  layout('plans', `<div class="page-head"><div><h1>Packages</h1><p>Modules and limits per plan. Prices in rand incl. VAT. Empty limit = unlimited.</p></div><button class="btn btn-primary" id="np">+ New package</button></div>
    <div class="grid grid-2">${d.data.map((p) => `<form class="card" data-id="${p.id}">
      <div class="card-title">${esc(p.name)} <span class="muted small">${esc(p.key)} · ${d.in_use[p.id] || 0} agencies</span></div>
      <div class="grid grid-2"><div class="field"><label>Name</label><input class="inp" name="name" value="${esc(p.name)}"></div><div class="field"><label>Tagline</label><input class="inp" name="tagline" value="${esc(p.tagline || '')}"></div>
      <div class="field"><label>Monthly (R)</label><input class="inp" name="price_monthly" type="number" step="0.01" value="${p.price_monthly / 100}"></div><div class="field"><label>Annual (R)</label><input class="inp" name="price_annual" type="number" step="0.01" value="${p.price_annual / 100}"></div>
      <div class="field"><label>Trial days</label><input class="inp" name="trial_days" type="number" value="${p.trial_days}"></div><div class="field"><label>Order</label><input class="inp" name="sort" type="number" value="${p.sort}"></div></div>
      <div class="field"><label>Limits</label><div class="grid grid-3">${Object.entries(d.limits).map(([k, l]) => `<label class="small">${esc(l)}<input class="inp" name="limit_${k}" type="number" value="${p.limits[k] ?? ''}"></label>`).join('')}</div></div>
      <div class="field"><label>Modules</label><div class="grid grid-2">${d.modules.filter((m) => !m.always).map((m) => `<label class="small"><input type="checkbox" name="mod_${m.key}" ${p.modules.includes('*') || p.modules.includes(m.key) ? 'checked' : ''}> ${esc(m.label)}</label>`).join('')}</div></div>
      <div class="btn-row"><label class="small"><input type="checkbox" name="is_public" ${p.is_public ? 'checked' : ''}> On the website</label><label class="small"><input type="checkbox" name="is_featured" ${p.is_featured ? 'checked' : ''}> Featured</label>
      <button class="btn btn-primary btn-sm" style="margin-left:auto">Save</button></div></form>`).join('')}</div>`);
  const body = (f) => { const v = Object.fromEntries(new FormData(f)); return { name: v.name, tagline: v.tagline, price_monthly: +v.price_monthly, price_annual: +v.price_annual, trial_days: +v.trial_days, sort: +v.sort,
    is_public: !!v.is_public, is_featured: !!v.is_featured, limits: Object.fromEntries(Object.keys(d.limits).map((k) => [k, v['limit_' + k] === '' ? null : +v['limit_' + k]])),
    modules: d.modules.filter((m) => !m.always && v['mod_' + m.key]).map((m) => m.key) }; };
  document.querySelectorAll('form[data-id]').forEach((f) => (f.onsubmit = (e) => { e.preventDefault(); run(() => api('plans/' + f.dataset.id, { method: 'PUT', body: body(f) }), 'Package saved'); }));
  np.onclick = async () => { const key = prompt('Package key (letters, e.g. team)'); if (!key) return;
    await run(() => api('plans', { method: 'POST', body: { key, name: key[0].toUpperCase() + key.slice(1), price_monthly: 0, price_annual: 0, trial_days: 14, modules: ['sales'], limits: {}, is_public: false } }), 'Package created'); route(); };
}

async function invoices() {
  const d = await api('invoices');
  layout('invoices', `<div class="page-head"><div><h1>Invoices</h1><p>Every tax invoice to agencies.</p></div></div><div class="card flush"><div class="tbl-wrap"><table class="tbl">
    <thead><tr><th>Invoice</th><th>Agency</th><th>Date</th><th>Description</th><th class="num">Total</th><th class="num">VAT</th><th>Status</th></tr></thead><tbody>
    ${d.data.map((i) => `<tr><td class="strong">${esc(i.number)}</td><td>${i.tenant ? `<a class="link" href="#/tenant/${i.tenant.id}">${esc(i.tenant.name)}</a>` : ''}</td><td>${day(i.created_at)}</td><td>${esc(i.description)}</td><td class="num">${R(i.total)}</td><td class="num">${R(i.vat)}</td><td>${tag(i.status)}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">No invoices yet.</td></tr>'}
    </tbody></table></div></div>`);
}

async function leads() {
  const d = await api('leads');
  layout('leads', `<div class="page-head"><div><h1>Sales leads</h1><p>Contact and demo requests from the website.</p></div></div><div class="card flush"><div class="tbl-wrap"><table class="tbl">
    <thead><tr><th>Date</th><th>Type</th><th>Name</th><th>Company</th><th>Email / phone</th><th>Message</th><th>Status</th></tr></thead><tbody>
    ${d.data.map((l) => `<tr><td>${day(l.created_at)}</td><td>${esc(l.kind)}</td><td>${esc(l.name || '')}</td><td>${esc(l.company || '')}</td><td>${esc(l.email)}<br><span class="muted small">${esc(l.phone || '')}</span></td>
      <td class="small" style="max-width:320px">${esc(l.message || '')}</td><td><select class="sel" data-lead="${l.id}">${['new', 'contacted', 'won', 'lost'].map((s) => `<option ${l.status === s ? 'selected' : ''}>${s}</option>`).join('')}</select></td></tr>`).join('') || '<tr><td colspan="7" class="muted">No leads yet.</td></tr>'}
    </tbody></table></div></div>`);
  document.querySelectorAll('[data-lead]').forEach((s) => (s.onchange = () => run(() => api('leads/' + s.dataset.lead, { method: 'PUT', body: { status: s.value } }), 'Saved')));
}

async function users() {
  const d = await api('users');
  layout('users', `<div class="page-head"><div><h1>Console users</h1><p>Owner: everything · Support: agencies and sign-ins · Finance: billing.</p></div><button class="btn btn-primary" id="nu">+ Add</button></div>
    <div class="card flush"><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Two-factor</th><th>Last sign-in</th></tr></thead><tbody>
    ${d.data.map((u) => `<tr><td class="strong">${esc(u.name)}</td><td>${esc(u.email)}</td><td>${esc(u.role)}</td><td>${u.two_factor_confirmed_at ? '✓' : 'Not set up'}</td><td>${day(u.last_login_at)}</td></tr>`).join('')}
    </tbody></table></div></div>`);
  nu.onclick = async () => { const name = prompt('Name'); if (!name) return; const email = prompt('Email'); if (!email) return; const role = prompt('Role: owner, support or finance', 'support'); if (!role) return;
    const out = await run(() => api('users', { method: 'POST', body: { name, email, role } })); if (out) { alert('Temporary password (shown once): ' + out.temporary_password); route(); } };
}

route();
