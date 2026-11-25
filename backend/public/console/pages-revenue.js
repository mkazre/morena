// Invoices, payments, collections and packages.
import { $, $$, R, R0, api, bind, can, copy, day, dt, field, fields, flash, go, head, html, icon, iso, n0, on, panel, plural, put, raw, rowPanel, table, tag, tile } from './core.js?v=3';
import { badge, crumbs, reload } from './app.js?v=3';
import { invoiceAction } from './pages-agencies.js?v=3';

const query = () => new URLSearchParams(location.hash.split('?')[1] || '');
const actOn = (tenant) => (action, body) => api('tenants/' + tenant + '/action', { method: 'POST', body: { action, ...body } });
const done = (o) => { flash(o.message || 'Done'); reload(); };

export async function invoices(root) {
  const d = await api('invoices');
  crumbs(['Revenue', '#/invoices'], ['Invoices']);
  put(root, html`${head('Invoices', 'Every tax invoice to agencies.')}<div class="grid g4" style="margin-bottom:18px">${tile('wallet', 'Waiting to be paid', R0(d.totals.open), plural(d.totals.open_count, 'invoice'))}${tile('check-circle', 'Received this month', R0(d.totals.paid_month))}${tile('line-chart', 'Received this year', R0(d.totals.paid_year))}${tile('receipt', 'VAT in this month', R0(d.totals.vat_month), 'included in what was received')}</div>
    <div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="q" placeholder="Invoice or agency" aria-label="Search invoices"></div><div class="seg" role="group" aria-label="Status">${[['', 'All'], ['open', 'Unpaid'], ['paid', 'Paid'], ['void', 'Void']].map(([k, l]) => html`<button type="button" data-s="${k}">${l}</button>`)}</div></div><div class="card flush"><div id="tb"></div></div>`);
  let st = query().get('status') || '';
  const draw = () => {
    $$('[data-s]', root).forEach((b) => { b.classList.toggle('on', b.dataset.s === st); b.setAttribute('aria-pressed', String(b.dataset.s === st)); });
    const q = $('#q', root).value.trim().toLowerCase();
    const rows = d.data.filter((i) => (!st || i.status === st) && (!q || (i.number + ' ' + i.description + ' ' + (i.tenant ? i.tenant.name : '')).toLowerCase().includes(q)));
    table($('#tb', root), { rows, csv: 'invoices', empty: { icon: 'receipt', title: d.data.length ? 'No invoice matches' : 'No invoices yet' }, columns: [
      { key: 'number', label: 'Invoice', sortable: true, render: (i) => html`<b>${i.number}</b><br><span class="muted small wrap">${i.description}</span>` }, { key: 'agency', label: 'Agency', sort: (i) => (i.tenant ? i.tenant.name : ''), render: (i) => (i.tenant ? html`<a class="strong" href="#/agencies/${i.tenant.id}/billing">${i.tenant.name}</a>` : '—') }, { key: 'created_at', label: 'Date', sortable: true, csv: (i) => iso(i.created_at), render: (i) => day(i.created_at) },
      { key: 'vat', label: 'VAT', cls: 'num', sort: (i) => i.vat, render: (i) => R(i.vat) }, { key: 'total', label: 'Total', cls: 'num', sort: (i) => i.total, render: (i) => html`<b>${R(i.total)}</b>` }, { key: 'status', label: 'Status', sortable: true, render: (i) => html`${tag(i.status)} <span class="muted small">${i.paid_at ? day(i.paid_at) : ''}</span>` },
      { key: 'x', label: '', render: (i) => html`<div class="acts"><a class="btn sm ghost" href="/platform/api/invoices/${i.id}" target="_blank" rel="noopener">View</a>${can('billing') && i.status === 'open' && i.tenant ? html`<button class="btn sm" data-inv="paid" data-id="${i.id}">Mark paid</button><button class="btn sm" data-inv="send" data-id="${i.id}">Email</button><button class="btn sm danger" data-inv="void" data-id="${i.id}">Void</button>` : ''}</div>` }] });
  };
  on(root, 'click', '[data-s]', (e, b) => { st = b.dataset.s; draw(); });
  on(root, 'click', '[data-inv]', (e, b) => { const i = d.data.find((x) => x.id === +b.dataset.id); invoiceAction(b, b.dataset.inv, i, actOn(i.tenant.id), done); });
  $('#q', root).oninput = draw;
  draw();
}

export async function payments(root) {
  const d = await api('payments');
  crumbs(['Revenue', '#/invoices'], ['Payments']);
  const sum = (s) => d.data.filter((p) => p.status === s).reduce((a, p) => a + p.amount, 0), failed = d.data.filter((p) => p.status === 'failed');
  put(root, html`${head('Payments', 'PayFast checkouts, charges on saved cards and payments recorded by hand.')}<div class="grid g3" style="margin-bottom:18px">${tile('check-circle', 'Received', R0(sum('complete')), plural(d.data.filter((p) => p.status === 'complete').length, 'payment'))}${tile('clock', 'On their way', R0(sum('pending')), 'waiting for PayFast')}${tile('alert', 'Failed', n0(failed.length), failed.length ? 'see the notes below' : 'none')}</div>
    <div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="q" placeholder="Agency, invoice or reference" aria-label="Search payments"></div><select class="inp" id="st" aria-label="Status"><option value="">All statuses</option>${['complete', 'pending', 'failed', 'cancelled'].map((s) => html`<option value="${s}">${s[0].toUpperCase() + s.slice(1)}</option>`)}</select></div><div class="card flush"><div id="tb"></div></div>`);
  const draw = () => {
    const q = $('#q', root).value.trim().toLowerCase(), st = $('#st', root).value;
    table($('#tb', root), { rows: d.data.filter((p) => (!st || p.status === st) && (!q || [p.reference, p.invoice, p.tenant && p.tenant.name, p.pf_payment_id].join(' ').toLowerCase().includes(q))), csv: 'payments', empty: { icon: 'payments', title: 'No payments yet' }, columns: [
      { key: 'at', label: 'When', sortable: true, render: (p) => html`<b>${dt(p.at)}</b><br><span class="muted small mono">${p.reference}</span>` }, { key: 'tenant', label: 'Agency', sort: (p) => (p.tenant ? p.tenant.name : ''), render: (p) => (p.tenant ? html`<a class="strong" href="#/agencies/${p.tenant.id}/billing">${p.tenant.name}</a>` : '—') }, { key: 'invoice', label: 'Invoice', render: (p) => p.invoice || '—' }, { key: 'method', label: 'Method', sortable: true, render: (p) => ({ checkout: 'PayFast', card: 'Saved card', eft: 'EFT', cash: 'Cash', other: 'Other' })[p.method] || p.method }, { key: 'amount', label: 'Amount', cls: 'num', sort: (p) => p.amount, render: (p) => html`<b>${R(p.amount)}</b>` }, { key: 'status', label: 'Status', sortable: true, render: (p) => tag(p.status) }, { key: 'message', label: 'Note', render: (p) => html`<span class="muted small wrap">${p.message || ''}</span>` }] });
  };
  $('#q', root).oninput = draw; $('#st', root).oninput = draw;
  draw();
}

export async function collections(root) {
  const d = await api('collections');
  crumbs(['Revenue', '#/invoices'], ['Collections']);
  badge('collections', d.data.length);
  const owed = d.data.reduce((s, t) => s + (t.invoice ? t.invoice.total : 0), 0);
  put(root, html`${head('Collections', 'Agencies with an overdue invoice, longest first. Reminders, retries and closing happen by themselves; step in here when it helps.')}
    <div class="grid g3" style="margin-bottom:18px">${tile('wallet', 'Owed', R0(owed), plural(d.data.length, 'agency').replace('agencys', 'agencies'))}${tile('lock', 'Read-only or locked', n0(d.data.filter((t) => t.status !== 'past_due').length))}${tile('card', 'With a saved card', n0(d.data.filter((t) => t.card).length), 'can be charged now')}</div><div class="card flush"><div id="tb"></div></div>`);
  table($('#tb', root), { rows: d.data, per: 50, empty: { icon: 'check-circle', title: 'Nobody owes anything', text: 'Every invoice is paid.' }, columns: [
    { key: 'name', label: 'Agency', sortable: true, render: (t) => html`<a class="strong" href="#/agencies/${t.id}/billing">${t.name}</a><br><span class="muted small wrap">${t.email || ''}${t.mobile ? ' · ' + t.mobile : ''}</span>` }, { key: 'invoice', label: 'Owes', cls: 'num', sort: (t) => (t.invoice ? t.invoice.total : 0), render: (t) => (t.invoice ? html`<b>${R(t.invoice.total)}</b><br><span class="muted small">${t.invoice.number}</span>` : '—') }, { key: 'days', label: 'Overdue', cls: 'num', sort: (t) => t.days, render: (t) => plural(t.days, 'day') }, { key: 'status', label: 'Status', render: (t) => tag(t.status) },
    { key: 'next', label: 'Next', render: (t) => (t.next ? html`<b>${t.next.what}</b><br><span class="muted small">in ${plural(t.next.in_days, 'day')}</span>` : '—') }, { key: 'last', label: 'Last try', render: (t) => (t.last_attempt ? html`${tag(t.last_attempt.status)}<br><span class="muted small">${day(t.last_attempt.at)}</span>` : html`<span class="muted">—</span>`) },
    { key: 'x', label: '', render: (t) => (t.invoice && can('billing') ? html`<div class="acts">${t.card ? html`<button class="btn sm primary" data-inv="charge" data-t="${t.id}">Charge card</button>` : ''}<button class="btn sm" data-inv="send" data-t="${t.id}">Email</button><button class="btn sm" data-inv="paid" data-t="${t.id}">Mark paid</button><button class="btn sm ghost" data-copy="${t.pay_link}">${icon('link')} Pay link</button></div>` : '') }] });
  on(root, 'click', '[data-inv]', (e, b) => { const t = d.data.find((x) => x.id === b.dataset.t); invoiceAction(b, b.dataset.inv, t.invoice, actOn(t.id), done, t.email); });
  on(root, 'click', '[data-copy]', (e, b) => copy(b.dataset.copy, b));
}

/** "5 users", "1 branch", "10 GB storage", "Unlimited listings" */
const ONE = { users: 'user', branches: 'branch', listings: 'active listing', insight_reports: 'insight report a month' };
const limit = (k, l, n) => { const w = k === 'storage_gb' ? 'storage' : l.toLowerCase(); return n == null ? 'Unlimited ' + w : k === 'storage_gb' ? n0(n) + ' GB storage' : n0(n) + ' ' + (n === 1 ? ONE[k] || w : w); };

// ---- packages -------------------------------------------------------------------------------------------------------

export async function packages(root) {
  const d = await api('plans');
  crumbs(['Revenue', '#/invoices'], ['Packages']);
  const label = Object.fromEntries(d.modules.map((m) => [m.key, m.label]));
  put(root, html`${head('Packages', 'What agencies can buy. Prices and limits here are live on the website at once. All prices include VAT.', can('plans') ? html`<a class="btn primary" href="#/packages/new">${icon('plus')} New package</a>` : '')}<div class="slot" id="slot"></div><div class="grid g3">${d.data.map((p) => html`<div class="card pkg ${p.is_featured ? 'star' : ''}"><div class="row between"><h2>${p.name}</h2><span class="row" style="gap:6px">${p.is_featured ? html`<span class="tag plain brand">Most popular</span>` : ''}${p.is_public ? html`<span class="tag ok">On the website</span>` : html`<span class="tag">Hidden</span>`}</span></div><p class="muted small" style="margin-top:4px">${p.tagline || ''}</p>
    <div class="price">${p.price_monthly ? R0(p.price_monthly / 100) : 'Custom'}<span class="small muted" style="font-weight:600">${p.price_monthly ? ' / month' : ''}</span></div><div class="muted small">${p.price_annual ? R0(p.price_annual / 100) + ' a year' : 'Price agreed per agency'} · ${p.trial_days} days free</div>
    <div class="row" style="margin-top:14px;gap:22px"><div><small class="muted">Agencies</small><br><b>${n0(d.in_use[p.id] || 0)}</b></div><div><small class="muted">A month</small><br><b>${R0(d.mrr[p.id] || 0)}</b></div></div>
    <ul>${Object.entries(d.limits).map(([k, l]) => html`<li>${icon('check')}<span>${limit(k, l, p.limits[k])}</span></li>`)}</ul><div class="chips">${p.modules.includes('*') ? html`<span class="tag plain ok">Every module</span>` : p.modules.map((m) => html`<span class="tag plain">${label[m] || m}</span>`)}</div>
    ${can('plans') ? html`<footer><a class="btn sm" href="#/packages/${p.id}">${icon('pen')} Edit</a>${d.in_use[p.id] ? '' : html`<button class="btn sm danger" data-del="${p.id}">Delete</button>`}</footer>` : ''}</div>`)}</div>`);
  on(root, 'click', '[data-del]', (e, b) => { const p = d.data.find((x) => x.id === +b.dataset.del); panel($('#slot', root), { title: 'Delete ' + p.name, intro: 'Nobody is on this package.', submit: 'Delete package', danger: true, onSubmit: () => api('plans/' + p.id, { method: 'DELETE' }), onDone: () => { flash('Deleted'); reload(); } }); });
}

export async function packageForm(root, id) {
  const d = await api('plans');
  const p = id === 'new' ? { name: '', key: '', tagline: '', price_monthly: 0, price_annual: 0, trial_days: 14, modules: ['sales', 'clients', 'documents'], limits: {}, is_public: false, is_featured: false, sort: d.data.length + 1 } : d.data.find((x) => x.id === +id);
  if (!p) throw Object.assign(new Error('That package does not exist.'), { status: 404 });
  crumbs(['Packages', '#/packages'], [id === 'new' ? 'New package' : p.name]);
  const all = p.modules.includes('*');
  put(root, html`${head(id === 'new' ? 'New package' : 'Edit ' + p.name, id === 'new' ? '' : plural(d.in_use[p.id] || 0, 'agency').replace('agencys', 'agencies') + ' on it. New limits and modules apply to them at once, a new price from their next invoice.')}<form id="f"><div class="split"><div class="stack"><div class="card"><div class="card-head"><h2>Name and price</h2></div>${fields([{ name: 'name', label: 'Name', value: p.name, required: true, half: true }, id === 'new' ? { name: 'key', label: 'Short name', required: true, half: true, hint: 'Letters only, can’t be changed later. e.g. team' } : { name: 'sort', label: 'Place in the list', type: 'number', value: p.sort, half: true }, { name: 'tagline', label: 'One line about it', value: p.tagline }, { name: 'price_monthly', label: 'Per month', type: 'money', value: p.price_monthly / 100, required: true, half: true, hint: 'VAT included' }, { name: 'price_annual', label: 'Per year', type: 'money', value: p.price_annual / 100, required: true, half: true, hint: raw('<span id="save"></span>') }, { name: 'trial_days', label: 'Free trial', type: 'number', suffix: 'days', value: p.trial_days, required: true, half: true }])}</div>
    <div class="card"><div class="card-head"><div><h2>Modules</h2><p>Dashboard, staff, tasks and calendar are always included.</p></div><button type="button" class="btn sm" id="all">Choose all</button></div><div class="picks">${d.modules.filter((m) => !m.always).map((m) => html`<label class="pick"><input type="checkbox" name="modules" value="${m.key}" data-many ${all || p.modules.includes(m.key) ? raw('checked') : ''}><b>${m.label}</b><small>${m.about}</small></label>`)}</div></div></div>
    <div class="stack"><div class="card"><div class="card-head"><div><h2>Limits</h2><p>Empty means unlimited.</p></div></div>${fields(Object.entries(d.limits).map(([k, l]) => ({ name: 'limit_' + k, label: l, type: 'number', min: 0, value: p.limits[k] ?? '', placeholder: 'Unlimited' })), 'one')}</div><div class="card"><div class="card-head"><h2>Website</h2></div>${fields([{ name: 'is_public', label: 'Sell it on the website', type: 'switch', value: p.is_public }, { name: 'is_featured', label: 'Mark as most popular', type: 'switch', value: p.is_featured, hint: 'One package at a time.' }], 'one')}</div><div class="card"><div class="form-foot" style="margin:0"><button type="submit" class="btn primary">Save package</button><a class="btn ghost" href="#/packages">Cancel</a><span class="form-msg" role="alert"></span></div></div></div></div></form>`);
  const f = $('#f', root);
  const save = () => { const m = Number(f.elements.price_monthly.value), y = Number(f.elements.price_annual.value); $('#save', f).textContent = m && y ? (y < m * 12 ? Math.round((1 - y / (m * 12)) * 100) + '% less than 12 months' : 'No saving on 12 months') : 'VAT included'; };
  f.addEventListener('input', save); save();
  $('#all', f).onclick = () => { const boxes = $$('[name=modules]', f), on_ = boxes.some((b) => !b.checked); boxes.forEach((b) => { b.checked = on_; }); };
  bind(f, (v) => {
    const body = { ...v, limits: Object.fromEntries(Object.keys(d.limits).map((k) => [k, v['limit_' + k]])), sort: v.sort ?? p.sort };
    Object.keys(body).filter((k) => k.startsWith('limit_')).forEach((k) => delete body[k]);
    if (all && (v.modules || []).length === d.modules.filter((m) => !m.always).length) body.modules = ['*'];
    return api(id === 'new' ? 'plans' : 'plans/' + id, { method: id === 'new' ? 'POST' : 'PUT', body });
  }, () => { flash('Package saved'); go('#/packages'); });
}
