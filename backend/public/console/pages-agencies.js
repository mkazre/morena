// Agencies: the list, a new one, and everything about one agency.
import { $, $$, R, R0, ago, api, bind, can, day, dt, fields, flash, go, head, html, icon, inDays, initials, iso, loading, meter, n0, on, panel, plural, put, raw, rowPanel, run, size, state, table, tag, tile, today } from './core.js?v=3';
import { crumbs } from './app.js?v=3';

const STATUSES = ['trialing', 'active', 'past_due', 'suspended', 'locked', 'cancelled', 'failed', 'provisioning'];
const STATUS_WORD = { trialing: 'Trial', active: 'Active', past_due: 'Overdue', suspended: 'Read-only', locked: 'Locked', cancelled: 'Cancelled', failed: 'Failed', provisioning: 'Setting up' };
export const PROVINCES = ['Eastern Cape', 'Free State', 'Gauteng', 'KwaZulu-Natal', 'Limpopo', 'Mpumalanga', 'North West', 'Northern Cape', 'Western Cape'];
const ADDONS = { users: 'Extra users', storage_gb: 'Extra storage (GB)', insight_reports: 'Extra insight reports' };
const query = () => new URLSearchParams(location.hash.split('?')[1] || '');

// ---- list -------------------------------------------------------------------------------------------------------

export async function list(root) {
  const d = await api('tenants');
  const q0 = query();
  crumbs(['Agencies']);
  put(root, html`${head('Agencies', 'Every workspace on the platform, how it is doing and what it is worth.', can('agencies') ? html`<a class="btn primary" href="#/new-agency">${icon('plus')} New agency</a>` : '')}
    <div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="q" placeholder="Name, address or email" aria-label="Search agencies" value="${q0.get('q') || ''}"></div>
    <select class="inp" id="st" aria-label="Status"><option value="">All statuses</option>${STATUSES.map((s) => html`<option value="${s}" ${q0.get('status') === s ? raw('selected') : ''}>${STATUS_WORD[s]}</option>`)}</select>
    <select class="inp" id="pl" aria-label="Package"><option value="">All packages</option>${d.plans.map((p) => html`<option value="${p.key}">${p.name}</option>`)}</select>
    <select class="inp" id="he" aria-label="Health"><option value="">Any health</option><option value="good">Healthy</option><option value="watch">Watch</option><option value="risk">At risk</option><option value="new">New</option></select></div>
    <div class="card flush"><div id="tb"></div></div>`);
  const columns = [
    { key: 'name', label: 'Agency', sortable: true, render: (t) => html`<div class="cell"><span class="avatar light">${initials(t.name)}</span><span><b>${t.name}</b><small>${t.host}</small></span></div>` },
    { key: 'plan', label: 'Package', sortable: true, render: (t) => html`${t.plan || '—'}<br><span class="muted small">${t.cycle === 'annual' ? 'yearly' : 'monthly'}</span>` },
    { key: 'status', label: 'Status', sortable: true, render: (t) => tag(t.status) },
    { key: 'health', label: 'Health', sortable: true, render: (t) => tag(t.health) },
    { key: 'next', label: 'Next', sort: (t) => (t.status === 'trialing' ? t.trial_ends_at : t.next_billing_at) || '', csv: (t) => iso(t.status === 'trialing' ? t.trial_ends_at : t.next_billing_at), render: (t) => html`<span class="small">${t.status === 'trialing' ? html`Trial ${new Date(t.trial_ends_at) < Date.now() ? 'ended' : 'ends'} ${inDays(t.trial_ends_at)}` : t.next_billing_at ? html`Bills ${day(t.next_billing_at)}` : '—'}</span>` },
    { key: 'users', label: 'Users', cls: 'num', sort: (t) => t.users ?? -1, csv: (t) => t.users ?? '', render: (t) => t.users ?? '—' },
    { key: 'last_login_at', label: 'Last used', sortable: true, csv: (t) => iso(t.last_login_at), render: (t) => html`<span class="small">${t.last_login_at ? ago(t.last_login_at) : '—'}</span>` },
    { key: 'mrr', label: 'Per month', cls: 'num', sort: (t) => t.mrr, render: (t) => html`<b>${t.mrr ? R0(t.mrr) : '—'}</b>` },
    { key: 'created_at', label: 'Joined', sortable: true, csv: (t) => iso(t.created_at), render: (t) => html`<span class="small">${day(t.created_at)}</span>` },
  ];
  const draw = () => {
    const q = $('#q', root).value.trim().toLowerCase(), st = $('#st', root).value, pl = $('#pl', root).value, he = $('#he', root).value;
    const rows = d.data.filter((t) => (!q || [t.name, t.slug, t.email].some((x) => String(x || '').toLowerCase().includes(q))) && (!st || t.status === st) && (!pl || t.plan_key === pl) && (!he || t.health === he));
    table($('#tb', root), { columns, rows, href: (t) => '#/agencies/' + t.id, sort: 'created_at', csv: 'agencies', empty: { icon: 'building', title: d.data.length ? 'No agency matches' : 'No agencies yet', text: d.data.length ? 'Change the search or filters.' : 'They appear here as soon as someone signs up.' } });
  };
  ['q', 'st', 'pl', 'he'].forEach((id) => $('#' + id, root).addEventListener('input', draw));
  draw();
}

// ---- new agency ---------------------------------------------------------------------------------------------------

export async function create(root) {
  const leadId = query().get('lead');
  const [p, l] = await Promise.all([api('plans'), leadId ? api('leads/' + leadId) : null]);
  const lead = l && l.lead;
  crumbs(['Agencies', '#/agencies'], ['New agency']);
  const slug = (v) => String(v || '').toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40);
  put(root, html`${head('New agency', 'Creates the workspace with its own database and emails the first admin a link to choose a password. It takes about a minute.')}
    ${lead ? html`<div class="callout info" style="margin-bottom:18px">${icon('leads')}<span>From the sales lead <b>${lead.company || lead.name}</b>. It is marked won when the workspace is ready.</span></div>` : ''}
    <form id="f"><div class="split"><div class="stack"><div class="card"><div class="card-head"><h2>The agency</h2></div>${fields([
      { name: 'name', label: 'Agency name', required: true, value: lead ? lead.company : '', half: true }, { name: 'slug', label: 'Workspace address', required: true, value: lead ? slug(lead.company) : '', suffix: '.' + state.domain, half: true },
      { name: 'ppra_number', label: 'PPRA firm number', optional: true, half: true }, { name: 'province', label: 'Province', type: 'select', options: [{ value: '', label: 'Choose…' }, ...PROVINCES], half: true }])}</div>
      <div class="card"><div class="card-head"><div><h2>First administrator</h2><p>Runs the workspace and receives the invoices.</p></div></div>${fields([{ name: 'admin_name', label: 'Full name', required: true, value: lead ? lead.name : '', half: true }, { name: 'email', label: 'Email', type: 'email', required: true, value: lead ? lead.email : '', half: true }, { name: 'mobile', label: 'Mobile', value: lead ? lead.phone : '', optional: true, half: true }])}</div>
      <div class="card"><div class="card-head"><h2>Package</h2></div>${fields([{ name: 'plan', label: '', type: 'picks', value: (p.data.find((x) => x.is_featured) || p.data[0] || {}).key, options: p.data.map((x) => ({ value: x.key, label: x.name, sub: x.price_monthly ? R0(x.price_monthly / 100) + ' / month' : 'Price agreed per agency' })) },
        { name: 'billing_cycle', label: 'Billed', type: 'select', options: [{ value: 'monthly', label: 'Monthly' }, { value: 'annual', label: 'Yearly' }], half: true }, { name: 'trial_days', label: 'Free trial', type: 'number', suffix: 'days', value: 14, min: 0, half: true },
        { name: 'custom_price', label: 'Own price', type: 'money', optional: true, half: true, hint: 'Per billing period, VAT included. Leave empty for the package’s price.' }])}</div></div>
      <div class="card" style="position:sticky;top:84px"><h2>What happens next</h2><ol class="steps" style="margin-top:14px"><li><span>The workspace opens at <b id="addr" style="overflow-wrap:anywhere"></b></span></li><li><span>The administrator gets an email to choose a password.</span></li><li><span>The trial starts, then the first invoice follows by itself.</span></li></ol><div class="form-foot"><button type="submit" class="btn primary block">Create workspace</button><span class="form-msg" role="alert"></span></div></div></div></form>`);
  const f = $('#f', root);
  let touched = !!(lead && lead.company);
  const addr = () => { $('#addr', root).textContent = (f.elements.slug.value || 'agency') + '.' + state.domain; };
  f.elements.name.addEventListener('input', () => { if (!touched) f.elements.slug.value = slug(f.elements.name.value); addr(); });
  f.elements.slug.addEventListener('input', () => { touched = true; addr(); });
  addr();
  bind(f, (v, btn) => { btn.lastChild.textContent = ' Setting up the workspace…'; return api('tenants', { method: 'POST', body: { ...v, lead_id: leadId ? Number(leadId) : null } }); }, (o) => { flash('Workspace ready'); go('#/agencies/' + o.tenant.id); });
}

// ---- one agency ---------------------------------------------------------------------------------------------------

const TABS = [['overview', 'Overview', 'dashboard'], ['billing', 'Billing', 'receipt'], ['people', 'People', 'team'], ['usage', 'Usage', 'meter'], ['notes', 'Notes', 'pen'], ['backups', 'Backups', 'database'], ['timeline', 'Timeline', 'audit'], ['manage', 'Manage', 'settings']];

export async function agency(root, id, tab = 'overview') {
  if (!TABS.some((x) => x[0] === tab)) tab = 'overview';
  let d = await api('tenants/' + id);
  const draw = () => {
    const t = d.tenant;
    crumbs(['Agencies', '#/agencies'], [t.name]);
    const closed = ['suspended', 'locked', 'cancelled'].includes(t.status);
    put(root, html`<div class="page-head"><div class="cell"><span class="avatar" style="width:54px;height:54px;font-size:18px">${initials(t.name)}</span><div><h1 tabindex="-1">${t.name}</h1><p class="row" style="gap:8px 12px;margin-top:6px">${tag(t.status)}${tag(t.health)}<a href="${t.url}" target="_blank" rel="noopener">${t.host} ${icon('external')}</a></p></div></div>
      <div class="row">${can('support') && ['trialing', 'active', 'past_due', 'suspended'].includes(t.status) ? html`<button class="btn" data-do="impersonate">${icon('key')} Support sign-in</button>` : ''}${can('support') && t.status === 'failed' ? html`<button class="btn primary" data-do="retry">${icon('refresh')} Finish set-up</button>` : ''}${can('support') && t.status === 'trialing' ? html`<button class="btn" data-do="trial">${icon('clock')} Extend trial</button>` : ''}${can('billing') && t.status !== 'failed' ? html`<button class="btn primary" data-do="plan">${icon('tag')} Change package</button>` : ''}${can('support') && closed ? html`<button class="btn primary" data-do="reactivate">${icon('check')} Open again</button>` : ''}</div></div>
      <div class="slot" id="slot"></div><nav class="tabs" aria-label="Sections">${TABS.map(([k, l]) => html`<a href="#/agencies/${id}/${k}" class="${k === tab ? 'on' : ''}" ${k === tab ? raw('aria-current="page"') : ''}>${l}${k === 'notes' && d.notes.length ? html`<span class="tag plain">${d.notes.length}</span>` : ''}</a>`)}</nav><div id="body"></div>`);
    VIEWS[tab]($('#body', root), ctx);
  };
  const ctx = {
    get d() { return d; }, id, slot: () => $('#slot', root),
    set: (next) => { d = next; draw(); if (next.message) flash(next.message); },
    act: (action, body = {}) => api('tenants/' + id + '/action', { method: 'POST', body: { action, ...body } }),
  };
  on(root, 'click', '[data-do]', (e, b) => ACTIONS[b.dataset.do](ctx, b));
  draw();
}

const reason = { name: 'reason', label: 'Reason', optional: true, hint: 'Kept on the timeline.' };
const ACTIONS = {
  impersonate: (c) => panel(c.slot(), { title: 'Sign in to help ' + c.d.tenant.name, intro: 'Opens their workspace as the first administrator in a new tab. The sign-in and your reason show in their audit trail.', list: [{ name: 'reason', label: 'Reason', required: true, placeholder: 'e.g. Help with commission set-up' }], submit: 'Sign in',
    onSubmit: async (v) => { const w = window.open('about:blank', '_blank'); try { const o = await api('tenants/' + c.id + '/impersonate', { method: 'POST', body: v }); if (w) { w.opener = null; w.location = o.url; } else location.href = o.url; } catch (e) { if (w) w.close(); throw e; } }, onDone: () => flash('Support sign-in opened') }),
  trial: (c) => panel(c.slot(), { title: 'Extend the trial', intro: 'Ends ' + day(c.d.tenant.trial_ends_at) + '. Any unpaid invoice is voided.', list: [{ name: 'days', label: 'Days to add', type: 'number', value: 7, min: 1, max: 365, required: true, half: true }, { ...reason, half: true }], submit: 'Extend trial', onSubmit: (v) => c.act('extend_trial', v), onDone: c.set }),
  retry: (c) => panel(c.slot(), { title: 'Finish the set-up', intro: 'Starts again from an empty database. It takes about a minute.', submit: 'Set up now', onSubmit: () => c.act('retry_setup'), onDone: c.set }),
  reactivate: (c) => panel(c.slot(), { title: 'Open ' + c.d.tenant.name + ' again', intro: 'People can sign in and save changes again. If an invoice is still unpaid it stays overdue.', list: [reason], submit: 'Open again', onSubmit: (v) => c.act('reactivate', v), onDone: c.set }),
  suspend: (c) => panel(c.slot(), { title: 'Make read-only', intro: 'People can still sign in and look, but nothing can be saved until you open it again or they pay.', list: [{ ...reason, optional: false, required: true }], submit: 'Make read-only', danger: true, onSubmit: (v) => c.act('suspend', v), onDone: c.set }),
  cancel: (c) => panel(c.slot(), { title: 'Cancel ' + c.d.tenant.name + ' now', intro: 'Nobody can sign in any more. Their data and backups stay, and you can open the workspace again.', list: [{ ...reason, optional: false, required: true }], typed: c.d.tenant.slug, submit: 'Cancel agency', danger: true, onSubmit: (v) => c.act('cancel', v), onDone: c.set }),
  cancel_at_end: (c) => panel(c.slot(), { title: 'End with the paid period', intro: 'Everything keeps working until ' + day(c.d.tenant.current_period_end) + ', then the workspace closes. No more invoices are made.', list: [reason], submit: 'End subscription', danger: true, onSubmit: (v) => c.act('cancel_at_end', v), onDone: c.set }),
  undo_cancel: async (c) => { const o = await run(() => c.act('undo_cancel')); if (o) c.set(o); },
  plan: (c) => {
    const t = c.d.tenant;
    panel(c.slot(), { title: 'Change package', intro: 'Now: ' + (t.plan ? t.plan.name : 'none') + ', ' + t.billing_cycle + ', ' + R(t.price) + ' per ' + (t.billing_cycle === 'annual' ? 'year' : 'month') + '.', submit: 'Change package',
      list: [{ name: 'plan', label: 'Package', type: 'picks', value: t.plan && t.plan.key, options: c.d.plans.map((p) => ({ value: p.key, label: p.name, sub: p.price_monthly ? R0(p.price_monthly) + ' / month · ' + R0(p.price_annual) + ' / year' : 'Price agreed per agency' })) },
        { name: 'cycle', label: 'Billed', type: 'select', value: t.billing_cycle, options: [{ value: 'monthly', label: 'Monthly' }, { value: 'annual', label: 'Yearly' }], half: true },
        { name: 'custom_price', label: 'Own price', type: 'money', value: t.custom_price ?? '', optional: true, half: true, hint: 'Per billing period, VAT included. Empty = the package’s price.' },
        { name: 'prorata', label: 'Charge or credit the difference now', type: 'check', hint: 'Off: the new price starts with the next invoice. On trial nothing is charged either way.' }],
      onSubmit: (v) => c.act('set_plan', v), onDone: c.set });
  },
  addons: (c) => panel(c.slot(), { title: 'Add-ons', intro: 'On top of what the package includes, charged with every invoice.', cls: 'three', submit: 'Save add-ons', list: Object.entries(ADDONS).map(([k, l]) => ({ name: k, label: l, type: 'number', min: 0, value: c.d.tenant.addons[k] || 0, third: true, hint: R0(c.d.addon_prices[k]) + ' each a month' })), onSubmit: (v) => c.act('set_addons', { addons: Object.fromEntries(Object.entries(v).map(([k, n]) => [k, n || 0])) }), onDone: c.set }),
  credit: (c) => panel(c.slot(), { title: 'Give credit', intro: 'Comes off the next invoices by itself. They have ' + R(c.d.tenant.credit) + '. Use a minus to take credit back.', submit: 'Save credit', list: [{ name: 'amount', label: 'Amount', type: 'money', required: true, half: true }, { name: 'reason', label: 'Reason', required: true, half: true }], onSubmit: (v) => c.act('credit', v), onDone: c.set }),
  invoice: (c) => {
    const line = () => html`<div class="fields three" data-line style="margin-top:12px;grid-template-columns:minmax(0,1fr) minmax(120px,180px) auto"><input class="inp" data-label placeholder="What for" aria-label="What for"><div class="addon"><span>R</span><input class="inp" data-amount type="number" step="0.01" placeholder="0.00" aria-label="Amount, VAT included"></div><button type="button" class="icon-btn" data-rm aria-label="Remove line">${icon('trash')}</button></div>`;
    panel(c.slot(), { title: 'New invoice', intro: 'Amounts include VAT. Use this for set-up, training or anything outside the package. Any credit is taken off.', submit: 'Create invoice', list: [{ name: 'description', label: 'Invoice for', required: true, placeholder: 'e.g. Data migration' }],
      extra: html`<div class="f" style="margin-top:16px"><span class="lab">Lines</span><div id="lines">${line()}</div><div class="err" data-err="lines"></div><button type="button" class="btn sm" id="addline" style="margin-top:12px">${icon('plus')} Add a line</button> <b id="total" style="margin-left:12px"></b></div><label class="check" style="margin-top:16px"><input type="checkbox" name="send" checked><span><b>Email it with a “Pay now” link</b><small>To ${c.d.tenant.email || 'the billing contact'}</small></span></label>`,
      setup: (f) => {
        const sum = () => { $('#total', f).textContent = 'Total ' + R($$('[data-amount]', f).reduce((s, i) => s + Number(i.value || 0), 0)); };
        $('#addline', f).onclick = () => { $('#lines', f).insertAdjacentHTML('beforeend', String(line())); };
        on(f, 'click', '[data-rm]', (e, b) => { if ($$('[data-line]', f).length > 1) b.closest('[data-line]').remove(); sum(); });
        f.addEventListener('input', sum); sum();
      },
      onSubmit: (v) => c.act('create_invoice', { description: v.description, send: v.send, lines: $$('[data-line]', c.slot()).map((l) => ({ label: $('[data-label]', l).value.trim(), amount: Number($('[data-amount]', l).value) })).filter((l) => l.label || l.amount) }), onDone: c.set });
  },
  forget_card: (c) => panel(c.slot(), { title: 'Remove the saved card', intro: 'Renewals can’t be charged automatically until they pay an invoice again.', submit: 'Remove card', danger: true, onSubmit: () => c.act('forget_card'), onDone: c.set }),
  edit: (c) => {
    const t = c.d.tenant;
    panel(c.slot(), { title: 'Agency details', submit: 'Save', list: [{ name: 'name', label: 'Agency name', value: t.name, required: true, half: true }, { name: 'email', label: 'Billing email', type: 'email', value: t.email, required: true, half: true }, { name: 'admin_name', label: 'Contact person', value: t.admin_name, half: true }, { name: 'mobile', label: 'Mobile', value: t.mobile, half: true },
      { name: 'ppra_number', label: 'PPRA firm number', value: t.ppra_number, half: true }, { name: 'province', label: 'Province', type: 'select', value: t.province, options: [{ value: '', label: '—' }, ...PROVINCES], half: true }, { name: 'vat_number', label: 'VAT number', value: t.vat_number, half: true }, { name: 'billing_address', label: 'Address on invoices', value: t.billing_address, half: true },
      { name: 'account_manager_id', label: 'Account manager', type: 'select', value: t.manager && t.manager.id, options: [{ value: '', label: 'Nobody' }, ...c.d.managers.map((m) => ({ value: m.id, label: m.name }))], half: true }, { name: 'tags', label: 'Labels', value: t.tags.join(', '), hint: 'Separate with commas, e.g. franchise, beta', half: true }],
      onSubmit: (v) => api('tenants/' + c.id, { method: 'PUT', body: { ...v, account_manager_id: v.account_manager_id ? Number(v.account_manager_id) : null, tags: String(v.tags || '').split(',').map((x) => x.trim()).filter(Boolean) } }), onDone: (o) => { c.set(o); flash('Saved'); } });
  },
};

const VIEWS = {
  overview(el, c) {
    const t = c.d.tenant, open = c.d.invoices.find((i) => i.status === 'open'), setUp = !!t.provisioned_at;
    put(el, html`${t.status === 'failed' ? html`<div class="callout bad" style="margin-bottom:18px">${icon('alert')}<span><b>The set-up did not finish.</b> ${(c.d.events.find((e) => e.type === 'failed') || {}).message || ''}</span></div>` : ''}
      ${open ? html`<div class="callout warn" style="margin-bottom:18px">${icon('wallet')}<span class="grow"><b>${open.number} of ${R(open.total)} is unpaid.</b> ${t.past_due_since ? 'Overdue since ' + day(t.past_due_since) + '. ' : ''}Read-only after ${c.d.dunning.suspend} days, locked after ${c.d.dunning.lock}, cancelled after ${c.d.dunning.cancel}.</span><a class="btn sm" href="#/agencies/${c.id}/billing">Open billing</a></div>` : ''}
      ${t.cancel_at_period_end ? html`<div class="callout warn" style="margin-bottom:18px">${icon('alert')}<span class="grow">Ends on ${day(t.current_period_end)}.</span>${can('support') ? html`<button class="btn sm" data-do="undo_cancel">Keep the subscription</button>` : ''}</div>` : ''}
      <div class="grid g4" style="margin-bottom:18px">${tile('tag', 'Package', t.plan ? t.plan.name : '—', html`${R0(t.price)} / ${t.billing_cycle === 'annual' ? 'year' : 'month'}${t.custom_price != null ? ' · own price' : ''}`)}${tile('trend-up', 'Worth a month', R0(t.monthly), Object.keys(t.addons).length ? 'with add-ons' : 'no add-ons')}${tile('calendar', t.status === 'trialing' ? 'Trial ends' : 'Paid until', t.status === 'trialing' ? day(t.trial_ends_at) : day(t.current_period_end), t.status === 'trialing' ? inDays(t.trial_ends_at) : t.card ? t.card_hint || 'Card saved' : 'No card saved')}${tile('clock', 'Last used', t.usage.last_login_at ? ago(t.usage.last_login_at) : '—', t.usage.users != null ? t.usage.active_30d + ' of ' + plural(t.usage.users, 'person').replace('persons', 'people') + ' in 30 days' : 'not measured yet')}</div>
      <div class="split"><div class="stack"><div class="card"><div class="card-head"><h2>Details</h2>${can('agencies') ? html`<button class="btn sm" data-do="edit">${icon('pen')} Edit</button>` : ''}</div><dl class="kv"><dt>Workspace</dt><dd><a href="${t.url}" target="_blank" rel="noopener">${t.host}</a></dd><dt>Contact</dt><dd>${t.admin_name || '—'}</dd><dt>Email</dt><dd>${t.email ? html`<a href="mailto:${t.email}">${t.email}</a>` : '—'}</dd><dt>Mobile</dt><dd>${t.mobile ? html`<a href="tel:${t.mobile}">${t.mobile}</a>` : '—'}</dd><dt>PPRA number</dt><dd>${t.ppra_number || '—'}</dd><dt>Province</dt><dd>${t.province || '—'}</dd><dt>VAT number</dt><dd>${t.vat_number || '—'}</dd><dt>Agents at sign-up</dt><dd>${t.agents || '—'}</dd><dt>Account manager</dt><dd>${t.manager ? t.manager.name : 'Nobody'}</dd><dt>Labels</dt><dd>${t.tags.length ? html`<div class="chips">${t.tags.map((x) => html`<span class="tag plain brand">${x}</span>`)}</div>` : '—'}</dd><dt>Joined</dt><dd>${dt(t.created_at)}</dd></dl></div>
        ${setUp ? html`<div class="card" id="live">${loading}</div>` : ''}</div>
      <div class="stack"><div class="card"><div class="card-head"><h2>Notes</h2><a class="small strong" href="#/agencies/${c.id}/notes">All notes</a></div>${c.d.notes.slice(0, 3).map((n) => html`<div class="note ${n.pinned ? 'pin' : ''}"><div class="pre">${n.body}</div><small class="muted">${n.by} · ${ago(n.at)}</small></div>`)}${c.d.notes.length ? '' : html`<p class="muted">No notes yet.</p>`}</div>
        <div class="card"><div class="card-head"><h2>Latest</h2><a class="small strong" href="#/agencies/${c.id}/timeline">Timeline</a></div>${timeline(c.d.events.slice(0, 7))}</div></div></div>`);
    if (setUp) live($('#live', el), c, true);
  },

  billing(el, c) {
    const t = c.d.tenant, b = can('billing');
    put(el, html`<div class="grid g4" style="margin-bottom:18px">${tile('tag', 'Package', t.plan ? t.plan.name : '—', t.billing_cycle === 'annual' ? 'billed yearly' : 'billed monthly')}${tile('wallet', 'Price', R0(t.price), t.custom_price != null ? 'own price' : 'package price')}${tile('card', 'Card', t.card ? 'Saved' : 'None', t.card ? t.card_hint || '' : 'saved when they pay')}${tile('receipt', 'Credit', R0(t.credit), 'off the next invoice')}</div>
      ${b ? html`<div class="row" style="margin-bottom:18px"><button class="btn" data-do="invoice">${icon('plus')} New invoice</button><button class="btn" data-do="credit">Give credit</button><button class="btn" data-do="addons">Add-ons</button>${t.card ? html`<button class="btn danger" data-do="forget_card">Remove card</button>` : ''}</div>` : ''}
      <div class="stack"><div class="card flush"><div class="card-head"><h2>Invoices</h2></div><div id="inv"></div></div><div class="card flush"><div class="card-head"><h2>Payments</h2></div><div id="pay"></div></div></div>`);
    table($('#inv', el), { rows: c.d.invoices, empty: { icon: 'receipt', title: 'No invoices yet', text: 'The first one is made when the trial ends.' }, columns: [
      { key: 'number', label: 'Invoice', render: (i) => html`<b>${i.number}</b><br><span class="muted small wrap">${i.description}</span>` }, { key: 'created_at', label: 'Date', render: (i) => day(i.created_at) }, { key: 'total', label: 'Total', cls: 'num', render: (i) => html`<b>${R(i.total)}</b>` }, { key: 'status', label: 'Status', render: (i) => html`${tag(i.status)} <span class="muted small">${i.paid_at ? day(i.paid_at) : ''}</span>` },
      { key: 'x', label: '', render: (i) => html`<div class="acts"><a class="btn sm ghost" href="/platform/api/invoices/${i.id}" target="_blank" rel="noopener">View</a>${b && i.status === 'open' ? html`<button class="btn sm" data-inv="paid" data-id="${i.id}">Mark paid</button><button class="btn sm" data-inv="send" data-id="${i.id}">Email</button>${t.card ? html`<button class="btn sm" data-inv="charge" data-id="${i.id}">Charge card</button>` : ''}<button class="btn sm danger" data-inv="void" data-id="${i.id}">Void</button>` : ''}</div>` }] });
    table($('#pay', el), { rows: c.d.payments, empty: { icon: 'payments', title: 'No payments yet' }, columns: [{ key: 'reference', label: 'Reference', render: (p) => html`<b class="mono">${p.reference}</b>` }, { key: 'method', label: 'Method', render: (p) => ({ checkout: 'PayFast', card: 'Saved card', eft: 'EFT', cash: 'Cash', other: 'Other' })[p.method] || p.method }, { key: 'created_at', label: 'When', render: (p) => dt(p.created_at) }, { key: 'amount', label: 'Amount', cls: 'num', render: (p) => html`<b>${R(p.amount)}</b>` }, { key: 'status', label: 'Status', render: (p) => tag(p.status) }, { key: 'message', label: 'Note', render: (p) => html`<span class="muted small wrap">${p.message || ''}</span>` }] });
    on(el, 'click', '[data-inv]', (e, btn) => { const inv = c.d.invoices.find((i) => i.id === +btn.dataset.id); invoiceAction(btn, btn.dataset.inv, inv, c.act, c.set, t.email); });
  },

  async people(el, c) {
    if (!c.d.tenant.provisioned_at) { put(el, html`<div class="card empty">${icon('team')}<b>Not set up yet</b></div>`); return; }
    put(el, html`<div class="card">${loading}</div>`);
    const show = (d) => {
      put(el, html`<div class="card flush"><div id="pp"></div></div>`);
      table($('#pp', el), { rows: d.data, csv: 'people-' + c.d.tenant.slug, columns: [
        { key: 'name', label: 'Person', sortable: true, render: (u) => html`<div class="cell"><span class="avatar light">${initials(u.name)}</span><span><b>${u.name}</b><small>${u.email}</small></span></div>` }, { key: 'role', label: 'Role', sortable: true, render: (u) => html`<span style="text-transform:capitalize">${u.role || '—'}</span>` }, { key: 'branch', label: 'Branch', render: (u) => u.branch || '—' },
        { key: 'status', label: 'Status', sortable: true, render: (u) => html`${tag(u.status === 'suspended' ? 'off' : u.status, u.status === 'suspended' ? 'No access' : '')} ${u.locked ? html`<span class="tag bad">Locked out</span>` : ''}` }, { key: 'two_factor', label: 'Two-factor', csv: (u) => (u.two_factor ? 'yes' : 'no'), render: (u) => (u.two_factor ? html`<span class="up">On</span>` : html`<span class="muted">Off</span>`) }, { key: 'last_login_at', label: 'Last sign-in', sortable: true, render: (u) => ago(u.last_login_at) },
        { key: 'x', label: '', render: (u) => (can('support') ? html`<div class="acts"><button class="btn sm" data-p="${u.id}">Help sign in</button></div>` : '') }] });
    };
    try { show(await api('tenants/' + c.id + '/people')); } catch (e) { put(el, html`<div class="callout bad">${icon('alert')}<span>${e.message}</span></div>`); return; }
    on(el, 'click', '[data-p]', async (e, b) => {
      const id = +b.dataset.p, u = (await api('tenants/' + c.id + '/people')).data.find((x) => x.id === id);
      const opts = [{ value: 'password_link', label: 'Send a password link', sub: 'To ' + u.email }, ...(u.locked ? [{ value: 'unlock', label: 'Unlock', sub: 'After too many wrong passwords' }] : []), ...(u.two_factor ? [{ value: 'reset_two_factor', label: 'Reset two-factor', sub: 'For a lost phone' }] : []), u.status === 'suspended' ? { value: 'restore', label: 'Give access back', sub: 'They can sign in again' } : { value: 'suspend', label: 'Stop access', sub: 'They can’t sign in' }];
      rowPanel(b, { title: 'Help ' + u.name, intro: 'What you do here shows in the agency’s own audit trail.', list: [{ name: 'do', label: 'What do they need?', type: 'picks', value: opts[0].value, options: opts }], submit: 'Do it', onSubmit: (v) => api('tenants/' + c.id + '/people/' + id, { method: 'POST', body: v }), onDone: (o) => { flash(o.message); show(o); } });
    });
  },

  usage(el, c) {
    if (!c.d.tenant.provisioned_at) { put(el, html`<div class="card empty">${icon('meter')}<b>Not set up yet</b></div>`); return; }
    put(el, html`<div id="u"><div class="card">${loading}</div></div>`);
    live($('#u', el), c, false);
  },

  notes(el, c) {
    put(el, html`<div class="split"><div class="card"><div class="card-head"><h2>Notes</h2></div><div id="nl"></div></div><form class="card" id="nf"><div class="card-head"><div><h2>Add a note</h2><p>Only our team sees these.</p></div></div>${fields([{ name: 'body', label: 'Note', type: 'textarea', rows: 5, required: true }], 'one')}<div class="form-foot"><button type="submit" class="btn primary">Add note</button><span class="form-msg"></span></div></form></div>`);
    const draw = () => put($('#nl', el), c.d.notes.length ? c.d.notes.map((n) => html`<div class="note ${n.pinned ? 'pin' : ''}" data-n="${n.id}"><div class="pre">${n.body}</div><div class="row between" style="margin-top:8px"><small class="muted">${n.by} · ${dt(n.at)}</small><span class="row"><button class="link small" data-pin="${n.pinned ? 0 : 1}">${n.pinned ? 'Unpin' : 'Pin'}</button><button class="link small" data-del style="color:var(--bad)">Delete</button></span></div><div class="slot tight"></div></div>`) : html`<p class="muted">No notes yet.</p>`);
    draw();
    const save = (o) => { c.d.notes = o.notes; draw(); };
    bind($('#nf', el), (v) => api('tenants/' + c.id + '/notes', { method: 'POST', body: v }), (o) => { $('#nf', el).reset(); save(o); flash('Note added'); });
    on(el, 'click', '[data-pin]', async (e, b) => { const o = await run(() => api('tenants/' + c.id + '/notes/' + b.closest('[data-n]').dataset.n, { method: 'PUT', body: { pinned: b.dataset.pin === '1' } })); if (o) save(o); });
    on(el, 'click', '[data-del]', (e, b) => { const n = b.closest('[data-n]'); panel($('.slot', n), { title: 'Delete this note?', submit: 'Delete', danger: true, onSubmit: () => api('tenants/' + c.id + '/notes/' + n.dataset.n, { method: 'DELETE' }), onDone: save }); });
  },

  async backups(el, c) {
    put(el, html`<div class="card">${loading}</div>`);
    const show = (d) => {
      put(el, html`<div class="card-head"><p class="muted">Made every night at 03:00 and kept for 30 days.</p>${can('support') && c.d.tenant.provisioned_at ? html`<button class="btn" id="bn">${icon('database')} Back up now</button>` : ''}</div><div class="card flush"><div id="bt"></div></div>`);
      table($('#bt', el), { rows: d.data, empty: { icon: 'database', title: 'No backups yet', text: 'The first one is made tonight.' }, columns: [{ key: 'file', label: 'Backup', render: (b) => html`<b>${b.at ? dt(b.at) : b.file}</b>` }, { key: 'size', label: 'Size', cls: 'num', render: (b) => size(b.size) }, { key: 'x', label: '', render: (b) => (can('system') ? html`<div class="acts"><a class="btn sm" href="/platform/api/tenants/${c.id}/backups/${b.file}">${icon('download')} Download</a></div>` : html`<span class="muted small">Owners can download</span>`) }] });
      const bn = $('#bn', el);
      if (bn) bn.onclick = async () => { bn.disabled = true; put(bn, html`<span class="spin sm"></span> Backing up…`); const o = await run(() => api('tenants/' + c.id + '/backups', { method: 'POST' }), 'Backup made'); if (o) show(o); else { bn.disabled = false; put(bn, 'Back up now'); } };
    };
    const d = await run(() => api('tenants/' + c.id + '/backups'));
    if (d) show(d); else put(el, html`<div class="callout bad">${icon('alert')}<span>The backups could not be listed.</span></div>`);
  },

  timeline(el, c) {
    put(el, html`<div class="card"><div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="tq" placeholder="Search the timeline" aria-label="Search the timeline"></div></div><div id="tl"></div></div>`);
    const draw = () => { const q = $('#tq', el).value.toLowerCase(); put($('#tl', el), timeline(c.d.events.filter((e) => !q || (e.type + ' ' + (e.message || '')).toLowerCase().includes(q)))); };
    $('#tq', el).oninput = draw;
    draw();
  },

  manage(el, c) {
    const t = c.d.tenant, s = can('support');
    const card = (title, text, btn) => html`<div class="card row between"><div class="grow"><h2>${title}</h2><p class="muted" style="margin-top:3px">${text}</p></div>${btn}</div>`;
    put(el, html`<div class="stack">${can('agencies') ? card('Details', 'Name, contacts, VAT number, account manager and labels.', html`<button class="btn" data-do="edit">Edit</button>`) : ''}${can('billing') ? card('Package and price', 'Move to another package, change the billing cycle or agree an own price.', html`<button class="btn" data-do="plan">Change</button>`) : ''}${can('billing') ? card('Add-ons', 'Extra users, storage and insight reports.', html`<button class="btn" data-do="addons">Change</button>`) : ''}${s && t.status !== 'cancelled' ? card('Trial', t.trial_ends_at ? 'Ends ' + day(t.trial_ends_at) + '.' : 'Not on trial.', html`<button class="btn" data-do="trial">Extend</button>`) : ''}
      ${s && ['suspended', 'locked', 'cancelled'].includes(t.status) ? card('Open again', 'People can sign in and work again.', html`<button class="btn primary" data-do="reactivate">Open again</button>`) : ''}
      ${s && ['trialing', 'active', 'past_due'].includes(t.status) ? card('Make read-only', 'People can look but not change anything.', html`<button class="btn danger" data-do="suspend">Make read-only</button>`) : ''}
      ${s && t.current_period_end && t.status === 'active' ? (t.cancel_at_period_end ? card('Subscription ends ' + day(t.current_period_end), 'You can still keep it going.', html`<button class="btn" data-do="undo_cancel">Keep it going</button>`) : card('End with the paid period', 'Closes on ' + day(t.current_period_end) + '.', html`<button class="btn danger" data-do="cancel_at_end">End subscription</button>`)) : ''}
      ${s && t.status !== 'cancelled' ? card('Cancel now', 'Closes the workspace at once. Data and backups stay.', html`<button class="btn danger" data-do="cancel">Cancel agency</button>`) : ''}
      ${!s && !can('billing') && !can('agencies') ? html`<div class="callout info">${icon('lock')}<span>Your role can look but not change agencies.</span></div>` : ''}</div>`);
  },
};

/** Invoice buttons, used here and on the Invoices and Collections pages (opens under the row). */
export function invoiceAction(btn, what, inv, act, done, email) {
  const o = (x) => rowPanel(btn, { onDone: done, ...x });
  if (what === 'paid') o({ title: 'Mark ' + inv.number + ' paid', intro: R(inv.total) + ' received outside PayFast. The workspace opens again at once and a receipt is emailed.', submit: 'Mark paid', cls: 'three', list: [{ name: 'method', label: 'How', type: 'select', options: [{ value: 'eft', label: 'EFT' }, { value: 'card', label: 'Card' }, { value: 'cash', label: 'Cash' }, { value: 'other', label: 'Other' }], third: true }, { name: 'paid_on', label: 'Date', type: 'date', value: today(), third: true }, { name: 'reference', label: 'Reference', optional: true, third: true }], onSubmit: (v) => act('mark_paid', { invoice_id: inv.id, ...v }) });
  if (what === 'send') o({ title: 'Email ' + inv.number, intro: 'Sends the invoice with a “Pay now” link to ' + (email || 'the billing contact') + '.', submit: 'Send email', onSubmit: () => act('send_invoice', { invoice_id: inv.id }) });
  if (what === 'charge') o({ title: 'Charge the saved card', intro: R(inv.total) + ' for ' + inv.number + ' is taken now through PayFast.', submit: 'Charge ' + R(inv.total), onSubmit: () => act('charge_card', { invoice_id: inv.id }) });
  if (what === 'void') o({ title: 'Void ' + inv.number, intro: 'The invoice no longer has to be paid. If it was the only unpaid one, the workspace opens again.', submit: 'Void invoice', danger: true, list: [{ ...reason, optional: false, required: true }], onSubmit: (v) => act('void_invoice', { invoice_id: inv.id, ...v }) });
}

function timeline(list) {
  const tone = (t) => (/fail|suspend|lock|cancel/.test(t) ? 'bad' : /paid|ready|reactivat/.test(t) ? 'ok' : /^console/.test(t) ? 'brand' : '');
  return list.length ? html`<div class="timeline">${list.map((e) => html`<div class="${tone(e.type)}"><b>${e.message || e.type.replace(/[._]/g, ' ')}</b><small>${dt(e.at)}</small></div>`)}</div>` : html`<p class="muted">Nothing here.</p>`;
}

async function live(el, c, small) {
  try {
    const l = await api('tenants/' + c.id + '/live');
    const limits = html`<div class="stack">${l.limits.map((x) => html`<div><div class="row between"><b>${x.label}</b><span>${n0(x.used)} <span class="muted">of ${x.limit == null ? 'unlimited' : n0(x.limit)}</span></span></div><div style="margin-top:7px">${meter(x.used, x.limit)}</div></div>`)}</div>`;
    if (small) { put(el, html`<div class="card-head"><div><h2>Using now</h2><p>Live from their workspace</p></div><a class="small strong" href="#/agencies/${c.id}/usage">More</a></div>${limits}`); return; }
    const a = l.activity;
    put(el, html`<div class="grid g4" style="margin-bottom:18px">${tile('team', 'People', n0(a.users), a.active_30d + ' active in 30 days')}${tile('listings', 'Listings', n0(a.listings))}${tile('deals', 'Deals', n0(a.deals))}${tile('leads', 'Leads', n0(a.leads))}</div><div class="split"><div class="card"><div class="card-head"><h2>Limits</h2>${can('billing') ? html`<button class="btn sm" data-do="addons">Add-ons</button>` : ''}</div>${limits}</div><div class="stack"><div class="card"><div class="card-head"><h2>Brand</h2></div><div class="row"><span style="width:40px;height:40px;border-radius:10px;background:${/^#[0-9a-f]{3,8}$/i.test(l.brand.primary || '') ? l.brand.primary : '#7a1528'};flex-shrink:0"></span><div><b>${l.brand.company || '—'}</b><div class="muted small">${l.brand.has_logo ? 'Own logo uploaded' : 'No logo uploaded yet'}</div></div></div></div><div class="card"><div class="card-head"><h2>Modules</h2></div><div class="chips">${l.modules.map((m) => html`<span class="tag plain ${m.on ? 'ok' : ''}">${m.on ? '✓ ' : ''}${m.label}</span>`)}</div></div></div></div>`);
  } catch (e) { put(el, html`<div class="callout bad">${icon('alert')}<span>Could not read the workspace: ${e.message}</span></div>`); }
}
