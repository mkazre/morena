// System health, jobs, backups, activity log, team and settings.
import { $, $$, ago, api, bind, can, copy, dt, field, fields, flash, head, html, icon, initials, n0, on, panel, plural, put, raw, run, state, table, tag, tile } from './core.js?v=3';
import { crumbs, reload } from './app.js?v=3';

const TABS = [['health', 'Health'], ['jobs', 'Jobs'], ['backups', 'Backups']];

export async function system(root, tab = 'health') {
  if (!TABS.some((t) => t[0] === tab)) tab = 'health';
  crumbs(['Platform', '#/system'], ['System']);
  put(root, html`${head('System', 'Is everything running as it should?')}<div class="slot" id="slot"></div><nav class="tabs">${TABS.map(([k, l]) => html`<a href="#/system/${k}" class="${k === tab ? 'on' : ''}">${l}</a>`)}</nav><div id="body"></div>`);
  await ({ health, jobs, backups })[tab]($('#body', root), root);
}

async function health(el, root) {
  const d = await api('health');
  const bad = d.checks.filter((c) => c.level === 'fail').length, warn = d.checks.filter((c) => c.level === 'warn').length;
  const groups = [...new Set(d.checks.map((c) => c.group))];
  put(el, html`<div class="callout ${bad ? 'bad' : warn ? 'warn' : 'ok'}" style="margin-bottom:18px">${icon(bad ? 'alert' : 'check-circle')}<span class="grow"><b>${bad ? plural(bad, 'problem') + ' to fix' : warn ? 'Running, with ' + plural(warn, 'thing') + ' to look at' : 'All systems are working'}</b><br>${d.heartbeat == null ? 'The scheduler has not run yet.' : 'The scheduler last ran ' + (d.heartbeat < 1 ? 'less than a minute' : plural(d.heartbeat, 'minute')) + ' ago.'}</span><button class="btn sm" id="again">${icon('refresh')} Check again</button></div>
    <div class="split"><div class="masonry">${groups.map((g) => html`<div class="card"><div class="card-head"><h2>${g}</h2></div><div class="list">${d.checks.filter((c) => c.group === g).map((c) => html`<div><span class="dot ${c.level}">${icon(c.level === 'ok' ? 'check' : 'alert')}</span><span class="grow" style="overflow-wrap:anywhere"><span class="sr">${c.level === 'ok' ? 'OK: ' : c.level === 'warn' ? 'Warning: ' : 'Problem: '}</span>${c.message}</span></div>`)}</div></div>`)}</div>
    <div class="stack"><div class="card"><div class="card-head"><h2>This server</h2></div><dl class="kv">${Object.entries(d.facts).map(([k, v]) => html`<dt>${k}</dt><dd>${v}</dd>`)}</dl></div>${can('system') ? html`<div class="card"><div class="card-head"><div><h2>Run now</h2><p>These also run by themselves.</p></div></div><div class="stack">${d.tasks.map((t) => html`<div><div class="row between"><b>${t.label}</b><button class="btn sm" data-task="${t.key}">Run</button></div><p class="muted small" style="margin-top:3px">${t.about}</p><pre class="mono small hide" style="white-space:pre-wrap;background:var(--sand);border-radius:10px;padding:12px;margin:10px 0 0;max-height:220px;overflow:auto"></pre></div>`)}</div></div>` : ''}</div></div>`);
  $('#again', el).onclick = reload;
  on(el, 'click', '[data-task]', async (e, b) => { const keep = b.innerHTML; b.disabled = true; b.innerHTML = '<span class="spin sm"></span>'; const o = await run(() => api('tasks', { method: 'POST', body: { task: b.dataset.task } }), 'Finished'); b.disabled = false; b.innerHTML = keep; if (o) { const pre = $('pre', b.closest('.stack > div')); pre.textContent = o.output; pre.classList.remove('hide'); } });
}

async function jobs(el, root) {
  const draw = (d) => {
    put(el, html`<div class="grid g3" style="margin-bottom:18px">${tile('clock', 'Waiting', n0(d.pending), d.oldest ? 'oldest ' + ago(d.oldest) : 'nothing waiting')}${tile('alert', 'Failed', n0(d.failed.length))}${tile('refresh', 'Runs', 'Every minute', 'by the cron job')}</div>${d.failed.length && can('system') ? html`<div class="row" style="margin-bottom:14px"><button class="btn" data-all="retry">${icon('refresh')} Try all again</button><button class="btn danger" data-all="delete">Delete all</button></div>` : ''}<div class="card flush"><div id="tb"></div></div>`);
    table($('#tb', el), { rows: d.failed, empty: { icon: 'check-circle', title: 'No failed jobs', text: 'Emails, notifications and webhooks all went through.' }, columns: [{ key: 'name', label: 'Job', render: (j) => html`<b>${j.name}</b>` }, { key: 'tenant', label: 'Agency', render: (j) => (j.tenant ? html`<a href="#/agencies/${j.tenant.id}">${j.tenant.name}</a>` : 'Platform') }, { key: 'error', label: 'What went wrong', render: (j) => html`<span class="small wrap" style="overflow-wrap:anywhere">${j.error}</span>` }, { key: 'at', label: 'When', render: (j) => html`<span class="nowrap">${dt(j.at)}</span>` }, { key: 'x', label: '', render: (j) => (can('system') ? html`<div class="acts"><button class="btn sm" data-j="retry" data-u="${j.uuid}">Try again</button><button class="btn sm danger" data-j="delete" data-u="${j.uuid}">Delete</button></div>` : '') }] });
  };
  draw(await api('jobs'));
  const send = (what, uuid) => api('jobs', { method: 'POST', body: { do: what, uuid } });
  on(el, 'click', '[data-j]', async (e, b) => { const o = await run(() => send(b.dataset.j, b.dataset.u), b.dataset.j === 'retry' ? 'It will run within a minute' : 'Deleted'); if (o) draw(o); });
  on(el, 'click', '[data-all]', (e, b) => { const del = b.dataset.all === 'delete'; panel($('#slot', root), { title: del ? 'Delete all failed jobs' : 'Try all failed jobs again', submit: del ? 'Delete all' : 'Try again', danger: del, onSubmit: () => send(b.dataset.all, 'all'), onDone: draw }); });
}

async function backups(el) {
  const d = await api('backups');
  const stale = d.data.filter((b) => b.stale || b.failed);
  put(el, html`${d.disk === 'local' ? html`<div class="callout warn" style="margin-bottom:18px">${icon('alert')}<span><b>Backups are on the same server.</b> Set BACKUP_DRIVER=bunny with its own storage zone, so they survive if the server is lost.</span></div>` : ''}<div class="grid g3" style="margin-bottom:18px">${tile('database', 'Agencies', n0(d.data.length))}${tile('check-circle', 'Backed up', n0(d.data.length - stale.length), 'in the last 36 hours')}${tile('alert', 'Need a look', n0(stale.length))}</div><div class="card flush"><div id="tb"></div></div>`);
  table($('#tb', el), { rows: d.data, href: (b) => '#/agencies/' + b.id + '/backups', sort: 'at', dir: 1, empty: { icon: 'database', title: 'No agencies yet' }, columns: [{ key: 'name', label: 'Agency', sortable: true, render: (b) => html`<b>${b.name}</b>` }, { key: 'at', label: 'Latest backup', sort: (b) => b.at || '', render: (b) => (b.at ? html`${dt(b.at)} <span class="muted small">${ago(b.at)}</span>` : 'None') }, { key: 'state', label: 'State', render: (b) => (b.failed ? html`<span class="tag bad">Last one failed</span>` : b.stale ? html`<span class="tag warn">Too old</span>` : html`<span class="tag ok">Good</span>`) }] });
}

export async function activity(root) {
  const d = await api('audit');
  crumbs(['Platform', '#/system'], ['Activity log']);
  put(root, html`${head('Activity log', 'Everything our team did in this console. It can’t be changed or deleted.')}<div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="q" placeholder="Search the log" aria-label="Search the log"></div><select class="inp" id="u" aria-label="Person"><option value="">Everyone</option>${d.team.map((t) => html`<option>${t.name}</option>`)}</select></div><div class="card flush"><div id="tb"></div></div>`);
  const draw = () => { const q = $('#q', root).value.trim().toLowerCase(), u = $('#u', root).value; table($('#tb', root), { rows: d.data.filter((r) => (!u || r.by === u) && (!q || [r.label, r.event, r.by, r.tenant && r.tenant.name].join(' ').toLowerCase().includes(q))), per: 50, csv: 'activity', empty: { icon: 'audit', title: 'Nothing found' }, columns: [{ key: 'label', label: 'What', render: (r) => html`<b>${r.label}</b>` }, { key: 'tenant', label: 'Agency', csv: (r) => (r.tenant ? r.tenant.name : ''), render: (r) => (r.tenant ? html`<a href="#/agencies/${r.tenant.id}/timeline">${r.tenant.name || 'Agency'}</a>` : html`<span class="muted">—</span>`) }, { key: 'by', label: 'Who', sortable: true }, { key: 'ip', label: 'From', render: (r) => html`<span class="muted small">${r.ip || ''}</span>` }, { key: 'at', label: 'When', sortable: true, render: (r) => html`<span class="nowrap">${dt(r.at)}</span>` }] }); };
  $('#q', root).oninput = draw; $('#u', root).oninput = draw;
  draw();
}

// ---- team -------------------------------------------------------------------------------------------------------------

const ROLE = { owner: 'Everything, including settings, team and backups', support: 'Agencies, support sign-in, leads and messages', finance: 'Invoices, payments and packages of agencies', sales: 'Leads and new agencies', website: 'Blog, help centre, careers and applications, status page' };

export async function team(root) {
  const d = await api('users');
  crumbs(['Platform', '#/system'], ['Team']);
  const staff = can('staff');
  put(root, html`${head('Team', 'Who can sign in to this console and what they may change. Two-factor is always required.', staff ? html`<button class="btn primary" id="add">${icon('plus')} Add someone</button>` : '')}<div class="slot" id="slot"></div><div class="split"><div class="card flush"><div id="tb"></div></div><div class="card"><div class="card-head"><h2>Roles</h2></div><div class="list">${Object.entries(ROLE).map(([k, t]) => html`<div><span class="dot brand">${icon('shield')}</span><span><b style="text-transform:capitalize">${k}</b><br><span class="muted small">${t}</span></span></div>`)}</div></div></div>`);
  table($('#tb', root), { rows: d.data, columns: [{ key: 'name', label: 'Person', sortable: true, render: (u) => html`<div class="cell"><span class="avatar light">${initials(u.name)}</span><span><b>${u.name}${u.id === state.me.id ? ' (you)' : ''}</b><small>${u.email}</small></span></div>` }, { key: 'role', label: 'Role', sortable: true, render: (u) => html`<span style="text-transform:capitalize">${u.role}</span>` }, { key: 'state', label: 'Access', render: (u) => (u.is_active ? (u.two_factor ? html`<span class="tag ok">Active</span>` : html`<span class="tag warn">Two-factor not set up</span>`) : html`<span class="tag">No access</span>`) }, { key: 'last_login_at', label: 'Last sign-in', sortable: true, render: (u) => html`${ago(u.last_login_at)}${u.last_login_ip ? html`<br><span class="muted small">${u.last_login_ip}</span>` : ''}` }, { key: 'x', label: '', render: (u) => (staff ? html`<div class="acts"><button class="btn sm" data-u="${u.id}">Manage</button></div>` : '') }] });
  const roles = Object.entries(ROLE).map(([value, sub]) => ({ value, label: value[0].toUpperCase() + value.slice(1), sub }));
  /** Shown once, in the page. */
  const secret = (who, pw) => { const s = $('#slot', root); put(s, html`<section class="panel"><header><div><h2>Temporary password for ${who}</h2><p>Give it to them safely. It is shown only now. They set up two-factor when they first sign in, then change it under Your account.</p></div></header><div class="row"><code class="mono" id="pw" style="font-size:19px;font-weight:700;background:var(--sand);padding:12px 18px;border-radius:10px;overflow-wrap:anywhere">${pw}</code><button class="btn" id="cp">${icon('copy')} Copy</button><button class="btn ghost" id="ok">Done</button></div></section>`); $('#cp', s).onclick = () => copy(pw, $('#pw', s)); $('#ok', s).onclick = reload; s.scrollIntoView({ block: 'nearest' }); };
  if (staff) $('#add', root).onclick = () => panel($('#slot', root), { title: 'Add someone to the team', submit: 'Add', list: [{ name: 'name', label: 'Name', required: true, half: true }, { name: 'email', label: 'Email', type: 'email', required: true, half: true }, { name: 'role', label: 'Role', type: 'picks', value: 'support', options: roles }], onSubmit: async (v) => ({ v, o: await api('users', { method: 'POST', body: v }) }), onDone: ({ v, o }) => secret(v.name, o.temporary_password) });
  on(root, 'click', '[data-u]', (e, b) => {
    const u = d.data.find((x) => x.id === +b.dataset.u), self = u.id === state.me.id;
    panel($('#slot', root), { title: u.name, intro: u.email, submit: 'Save', list: [{ name: 'name', label: 'Name', value: u.name, required: true, half: true }, ...(self ? [] : [{ name: 'is_active', label: 'Can sign in', type: 'switch', value: u.is_active, half: true }, { name: 'role', label: 'Role', type: 'picks', value: u.role, options: roles }]), ...(self ? [] : [{ name: 'reset_password', label: 'Give a new temporary password', type: 'check' }, { name: 'reset_two_factor', label: 'Reset two-factor', type: 'check', hint: 'For a lost or new phone. They set it up again when they sign in.' }])],
      onSubmit: (v) => { const body = { ...v }; ['reset_password', 'reset_two_factor'].forEach((k) => { if (!body[k]) delete body[k]; }); ['name', 'role', 'is_active'].forEach((k) => { if (body[k] === u[k]) delete body[k]; }); return api('users/' + u.id, { method: 'PUT', body }); }, onDone: (o) => { if (o.temporary_password) secret(u.name, o.temporary_password); else { flash('Saved'); reload(); } } });
  });
}

// ---- settings ------------------------------------------------------------------------------------------------------------

const GROUPS = { brand: ['Product and support', 'How agencies and visitors see and reach us.'], signup: ['Sign-ups', 'New agencies from the website.'], invoice: ['Our details on invoices', 'Printed on every tax invoice.'], dunning: ['Overdue invoices', 'What happens, counted in days after the invoice was due.'] };

export async function settings(root) {
  const d = await api('settings');
  crumbs(['Platform', '#/system'], ['Settings']);
  const edit = can('settings');
  const f = (x) => ({ name: x.key, label: x.label, hint: x.hint, half: x.type !== 'bool', type: x.type === 'bool' ? 'switch' : x.type === 'days' ? 'text' : x.type, value: Array.isArray(x.value) ? x.value.join(', ') : x.value ?? '', min: x.type === 'number' ? 0 : null });
  put(root, html`${head('Settings', 'Changes work at once, on the website and for every agency.')}${edit ? '' : html`<div class="callout info" style="margin-bottom:18px">${icon('lock')}<span>Only owners can change these.</span></div>`}<div class="split"><form id="f"><div class="stack">${Object.entries(GROUPS).map(([g, [t, s]]) => html`<div class="card"><div class="card-head"><div><h2>${t}</h2><p>${s}</p></div></div><fieldset style="border:0;padding:0;margin:0" ${edit ? '' : raw('disabled')}>${fields(d.fields.filter((x) => x.group === g).map(f))}</fieldset></div>`)}${edit ? html`<div class="card"><div class="form-foot" style="margin:0"><button type="submit" class="btn primary">Save settings</button><span class="form-msg" role="alert"></span></div></div>` : ''}</div></form>
    <div class="stack"><div class="card"><div class="card-head"><h2>PayFast</h2>${d.payfast.ready ? (d.payfast.sandbox ? html`<span class="tag warn">Sandbox</span>` : html`<span class="tag ok">Live</span>`) : html`<span class="tag bad">Not set up</span>`}</div><dl class="kv"><dt>Merchant</dt><dd>${d.payfast.merchant_id || '—'}</dd><dt>Real payments</dt><dd>${d.payfast.sandbox ? 'No, test mode' : 'Yes'}</dd></dl><p class="muted small" style="margin-top:12px">Keys and passwords are kept in the server’s .env file, never here.</p></div><div class="card"><div class="card-head"><h2>Addresses</h2></div><dl class="kv"><dt>Website</dt><dd>${d.domain}</dd><dt>Workspaces</dt><dd>agency.${d.domain}</dd><dt>Emails come from</dt><dd>${d.mail_from || '—'}</dd></dl></div></div></div>`);
  if (edit) bind($('#f', root), (v) => {
    const body = { ...v };
    for (const x of d.fields.filter((y) => y.type === 'days')) body[x.key] = String(body[x.key] || '').split(/[^0-9]+/).filter(Boolean).map(Number);
    return api('settings', { method: 'PUT', body });
  }, () => { flash('Settings saved'); reload(); });
}
