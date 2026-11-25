// Sales leads (board, list, one lead) and messages (announcements inside workspaces, emails to agencies).
import { $, $$, R0, ago, api, bind, can, day, dt, fields, flash, go, head, html, icon, initials, iso, on, panel, plural, put, raw, run, state, table, tag, tile, today, n0 } from './core.js?v=3';
import { badge, crumbs } from './app.js?v=3';

const KIND = { contact: 'Contact form', demo: 'Demo request', newsletter: 'Newsletter', manual: 'Added by hand' };

export async function leads(root) {
  const d = await api('leads');
  crumbs(['Growth', '#/leads'], ['Sales leads']);
  let view = localStorage.getItem('console-leads') || 'board';
  const open = d.data.filter((l) => !['won', 'lost'].includes(l.status)), won = d.data.filter((l) => l.status === 'won').length, closed = won + d.data.filter((l) => l.status === 'lost').length;
  badge('leads', d.data.filter((l) => l.status === 'new').length);
  const due = open.filter((l) => l.follow_up_on && l.follow_up_on <= today());
  put(root, html`${head('Sales leads', 'Enquiries and demo requests from the website, and leads you add yourself.', can('leads') ? html`<a class="btn primary" href="#/leads/new">${icon('plus')} Add lead</a>` : '')}
    <div class="grid g4" style="margin-bottom:18px">${tile('leads', 'Open leads', n0(open.length))}${tile('calendar-check', 'Follow up today', n0(due.length), due.length ? 'or overdue' : 'nothing due')}${tile('wallet', 'Could be worth', R0(open.reduce((s, l) => s + (l.value || 0), 0)), 'a month')}${tile('target', 'Won', closed ? Math.round((won / closed) * 100) + '%' : '—', won + ' of ' + closed + ' decided')}</div>
    <div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="q" placeholder="Name, company or email" aria-label="Search leads"></div><select class="inp" id="who" aria-label="Assigned to"><option value="">Everyone’s</option><option value="${state.me.id}">Mine</option><option value="0">Nobody’s</option>${d.team.filter((t) => t.id !== state.me.id).map((t) => html`<option value="${t.id}">${t.name}</option>`)}</select><div class="seg" role="group" aria-label="View"><button type="button" data-v="board">Board</button><button type="button" data-v="list">List</button></div></div><div id="out"></div>`);
  const draw = () => {
    $$('[data-v]', root).forEach((b) => b.classList.toggle('on', b.dataset.v === view));
    const q = $('#q', root).value.trim().toLowerCase(), who = $('#who', root).value;
    const rows = d.data.filter((l) => (!q || [l.name, l.company, l.email].join(' ').toLowerCase().includes(q)) && (who === '' || (who === '0' ? !l.assigned_to : l.assigned_to === +who)));
    const out = $('#out', root);
    if (view === 'list') {
      put(out, html`<div class="card flush"><div id="tb"></div></div>`);
      table($('#tb', out), { rows, csv: 'leads', href: (l) => '#/leads/' + l.id, empty: { icon: 'leads', title: 'No leads', text: 'They arrive from the website’s contact and demo forms.' }, columns: [{ key: 'company', label: 'Lead', sortable: true, render: (l) => html`<b>${l.company || l.name || l.email}</b><br><span class="muted small">${l.name || ''} ${l.email}</span>` }, { key: 'kind', label: 'From', render: (l) => KIND[l.kind] || l.kind }, { key: 'status', label: 'Stage', sortable: true, render: (l) => tag(l.status, d.stages[l.status]) }, { key: 'assignee', label: 'Assigned to', sortable: true, render: (l) => l.assignee || '—' }, { key: 'follow_up_on', label: 'Follow up', sortable: true, render: (l) => (l.follow_up_on ? html`<span class="${l.follow_up_on <= today() && !['won', 'lost'].includes(l.status) ? 'down' : ''}">${day(l.follow_up_on)}</span>` : '—') }, { key: 'value', label: 'A month', cls: 'num', sort: (l) => l.value || 0, render: (l) => (l.value ? R0(l.value) : '—') }, { key: 'created_at', label: 'Received', sortable: true, csv: (l) => iso(l.created_at), render: (l) => day(l.created_at) }] });
      return;
    }
    put(out, html`<div class="board">${Object.entries(d.stages).map(([k, label]) => { const list = rows.filter((l) => l.status === k); return html`<section class="col" data-stage="${k}" aria-label="${label}"><header><span>${label}</span><span class="tag plain">${list.length}</span></header>${list.slice(0, 60).map((l) => html`<a class="deal" href="#/leads/${l.id}" draggable="${can('leads') ? 'true' : 'false'}" data-id="${l.id}"><b>${l.company || l.name || l.email}</b><small>${l.name && l.company ? l.name : l.email}</small><div class="row between" style="margin-top:9px"><span class="small">${l.value ? html`<b>${R0(l.value)}</b>` : html`<span class="muted">${KIND[l.kind] || ''}</span>`}</span>${l.assignee ? html`<span class="avatar light" style="width:26px;height:26px;font-size:10.5px" title="${l.assignee}">${initials(l.assignee)}</span>` : html`<span class="muted small">${ago(l.created_at)}</span>`}</div>${l.follow_up_on && !['won', 'lost'].includes(k) ? html`<div class="small ${l.follow_up_on <= today() ? 'down' : 'muted'}" style="margin-top:6px">${icon('calendar')} ${day(l.follow_up_on)}</div>` : ''}</a>`)}</section>`; })}</div>`);
  };
  on(root, 'click', '[data-v]', (e, b) => { view = b.dataset.v; localStorage.setItem('console-leads', view); draw(); });
  let drag = null;
  root.addEventListener('dragstart', (e) => { const c = e.target.closest && e.target.closest('.deal'); if (c) { drag = +c.dataset.id; e.dataTransfer.effectAllowed = 'move'; } });
  root.addEventListener('dragover', (e) => { const c = e.target.closest && e.target.closest('.col'); if (c && drag) { e.preventDefault(); $$('.col', root).forEach((x) => x.classList.toggle('over', x === c)); } });
  root.addEventListener('drop', async (e) => {
    const c = e.target.closest && e.target.closest('.col');
    $$('.col', root).forEach((x) => x.classList.remove('over'));
    if (!c || !drag) return;
    e.preventDefault();
    const l = d.data.find((x) => x.id === drag), was = l.status;
    drag = null;
    if (was === c.dataset.stage) return;
    l.status = c.dataset.stage; draw();
    if (!(await run(() => api('leads/' + l.id, { method: 'PUT', body: { status: l.status } }), 'Moved to ' + d.stages[l.status]))) { l.status = was; draw(); }
  });
  $('#q', root).oninput = draw; $('#who', root).oninput = draw;
  draw();
}

export async function leadNew(root) {
  const d = await api('leads');
  crumbs(['Sales leads', '#/leads'], ['Add lead']);
  put(root, html`${head('Add a lead', 'Someone you met, a referral or a phone call.')}<form class="card" id="f" style="max-width:820px">${fields([{ name: 'company', label: 'Agency', half: true }, { name: 'name', label: 'Contact person', required: true, half: true }, { name: 'email', label: 'Email', type: 'email', required: true, half: true }, { name: 'phone', label: 'Phone', half: true }, { name: 'value', label: 'Could be worth', type: 'money', suffix: 'a month', half: true }, { name: 'source', label: 'Where from', placeholder: 'e.g. Referral, conference', half: true }, { name: 'assigned_to', label: 'Assigned to', type: 'select', value: state.me.id, options: [{ value: '', label: 'Nobody' }, ...d.team.map((t) => ({ value: t.id, label: t.name }))], half: true }, { name: 'follow_up_on', label: 'Follow up on', type: 'date', half: true }, { name: 'message', label: 'What do they need?', type: 'textarea' }])}<div class="form-foot"><button type="submit" class="btn primary">Add lead</button><a class="btn ghost" href="#/leads">Cancel</a><span class="form-msg"></span></div></form>`);
  bind($('#f', root), (v) => api('leads', { method: 'POST', body: { ...v, assigned_to: v.assigned_to ? Number(v.assigned_to) : null } }), (o) => { flash('Lead added'); go('#/leads/' + o.lead.id); });
}

export async function lead(root, id) {
  let d = await api('leads/' + id);
  const draw = () => {
    const l = d.lead, edit = can('leads');
    crumbs(['Sales leads', '#/leads'], [l.company || l.name || l.email]);
    const extra = Object.entries(l.data || {});
    put(root, html`<div class="page-head"><div class="cell"><span class="avatar" style="width:54px;height:54px;font-size:18px">${initials(l.company || l.name || l.email)}</span><div><h1 tabindex="-1">${l.company || l.name || l.email}</h1><p class="row" style="gap:10px">${tag(l.status, d.stages[l.status])}<span>${KIND[l.kind] || l.kind} · ${ago(l.created_at)}</span></p></div></div><div class="row">${l.phone ? html`<a class="btn" href="tel:${l.phone}">${icon('phone')} Call</a>` : ''}<a class="btn" href="mailto:${l.email}">${icon('mail')} Email</a>${d.tenant ? html`<a class="btn primary" href="#/agencies/${d.tenant.id}">${icon('building')} Open ${d.tenant.name}</a>` : can('agencies') ? html`<a class="btn primary" href="#/new-agency?lead=${l.id}">${icon('plus')} Create workspace</a>` : ''}</div></div>
      <div class="slot" id="slot"></div>${edit ? html`<div class="seg" role="group" aria-label="Stage" style="margin-bottom:18px">${Object.entries(d.stages).map(([k, s]) => html`<button type="button" data-stage="${k}" class="${k === l.status ? 'on' : ''}" aria-pressed="${k === l.status ? 'true' : 'false'}">${s}</button>`)}</div>` : ''}
      <div class="split"><div class="stack">${l.message ? html`<div class="card"><div class="card-head"><h2>Their message</h2></div><p class="pre">${l.message}</p></div>` : ''}<div class="card"><div class="card-head"><h2>History</h2></div>${edit ? html`<form id="nf" style="margin-bottom:22px">${fields([{ name: 'body', label: 'What happened?', type: 'textarea', rows: 3, required: true }], 'one')}<div class="form-foot" style="margin-top:12px"><select class="inp" name="kind" aria-label="Kind" style="width:auto"><option value="note">Note</option><option value="call">Call</option><option value="email">Email</option><option value="meeting">Meeting</option></select><button type="submit" class="btn primary">Add</button><span class="form-msg"></span></div></form>` : ''}<div class="timeline">${d.notes.map((n) => html`<div class="${n.kind === 'system' ? '' : 'brand'}"><b class="pre">${n.body}</b><small>${n.kind === 'system' ? '' : n.kind[0].toUpperCase() + n.kind.slice(1) + ' · '}${n.by} · ${dt(n.at)}</small></div>`)}<div><b>Received (${KIND[l.kind] || l.kind})</b><small>${dt(l.created_at)}</small></div></div></div></div>
      <div class="stack"><div class="card"><div class="card-head"><h2>Details</h2>${edit ? html`<button class="btn sm" id="ed">${icon('pen')} Edit</button>` : ''}</div><dl class="kv"><dt>Contact</dt><dd>${l.name || '—'}</dd><dt>Email</dt><dd><a href="mailto:${l.email}">${l.email}</a></dd><dt>Phone</dt><dd>${l.phone || '—'}</dd><dt>Worth a month</dt><dd>${l.value ? R0(l.value) : '—'}</dd><dt>Where from</dt><dd>${l.source}</dd><dt>Assigned to</dt><dd>${l.assignee || 'Nobody'}</dd><dt>Follow up</dt><dd>${l.follow_up_on ? day(l.follow_up_on) : '—'}</dd>${extra.map(([k, v]) => html`<dt style="text-transform:capitalize">${k}</dt><dd>${v}</dd>`)}${l.lost_reason ? html`<dt>Why lost</dt><dd>${l.lost_reason}</dd>` : ''}</dl></div>${edit ? html`<button class="btn danger" id="del">${icon('trash')} Delete lead</button>` : ''}</div></div>`);
    const nf = $('#nf', root);
    if (nf) bind(nf, (v) => api('leads/' + id + '/notes', { method: 'POST', body: v }), set);
    const ed = $('#ed', root), del = $('#del', root);
    if (ed) ed.onclick = () => panel($('#slot', root), { title: 'Lead details', list: [{ name: 'company', label: 'Agency', value: l.company, half: true }, { name: 'name', label: 'Contact person', value: l.name, half: true }, { name: 'email', label: 'Email', type: 'email', value: l.email, required: true, half: true }, { name: 'phone', label: 'Phone', value: l.phone, half: true }, { name: 'value', label: 'Could be worth', type: 'money', suffix: 'a month', value: l.value ?? '', half: true }, { name: 'source', label: 'Where from', value: l.source, half: true }, { name: 'assigned_to', label: 'Assigned to', type: 'select', value: l.assigned_to, options: [{ value: '', label: 'Nobody' }, ...d.team.map((t) => ({ value: t.id, label: t.name }))], half: true }, { name: 'follow_up_on', label: 'Follow up on', type: 'date', value: l.follow_up_on || '', half: true }], onSubmit: (v) => api('leads/' + id, { method: 'PUT', body: { ...v, assigned_to: v.assigned_to ? Number(v.assigned_to) : null } }), onDone: (o) => { set(o); flash('Saved'); } });
    if (del) del.onclick = () => panel($('#slot', root), { title: 'Delete this lead', intro: 'The lead and its history are removed for good.', submit: 'Delete lead', danger: true, onSubmit: () => api('leads/' + id, { method: 'DELETE' }), onDone: () => { flash('Deleted'); go('#/leads'); } });
  };
  const set = (o) => { d = o; draw(); };
  on(root, 'click', '[data-stage]', async (e, b) => {
    const s = b.dataset.stage;
    if (s === d.lead.status) return;
    if (s === 'lost') { panel($('#slot', root), { title: 'Mark as lost', list: [{ name: 'lost_reason', label: 'Why?', required: true, placeholder: 'e.g. Chose another system, too expensive' }], submit: 'Mark lost', onSubmit: (v) => api('leads/' + id, { method: 'PUT', body: { status: 'lost', ...v } }), onDone: set }); return; }
    const o = await run(() => api('leads/' + id, { method: 'PUT', body: { status: s } }), 'Moved to ' + d.stages[s]);
    if (o) set(o);
  });
  draw();
}

// ---- messages ---------------------------------------------------------------------------------------------------------

const STATUS_WORD = { trialing: 'On trial', active: 'Paying', past_due: 'Overdue', suspended: 'Read-only' };
const TONES = { info: 'News', success: 'Good news', warning: 'Warning' };

export async function messages(root, tab = 'announcements') {
  let d = await api('messages');
  const audience = (a) => [{ name: 'a_plans', label: 'Packages', type: 'chips', value: (a && a.plans) || [], options: d.plans.map((p) => ({ value: p.key, label: p.name })), hint: 'None chosen = all packages', half: true }, { name: 'a_statuses', label: 'Agencies that are', type: 'chips', value: (a && a.statuses) || [], options: d.statuses.map((s) => ({ value: s, label: STATUS_WORD[s] })), hint: 'None chosen = all open workspaces', half: true }];
  const body = (v) => { const o = { ...v, audience: { plans: v.a_plans || [], statuses: v.a_statuses || [] } }; delete o.a_plans; delete o.a_statuses; return o; };
  const reach = (form) => { const out = document.createElement('p'); out.className = 'callout info'; out.style.marginTop = '16px'; $('.form-foot', form).before(out); let n = 0, t; const ask = () => { clearTimeout(t); t = setTimeout(async () => { const m = ++n; const g = (k) => $$(`[name=${k}]:checked`, form).map((x) => x.value).join(','); const r = await run(() => api('messages/reach?plans=' + g('a_plans') + '&statuses=' + g('a_statuses'))); if (r && m === n) out.textContent = 'Reaches ' + plural(r.reach, 'agency').replace('agencys', 'agencies') + '.'; }, 250); }; form.addEventListener('change', (e) => { if (/^a_/.test(e.target.name)) ask(); }); ask(); };
  const local = (v) => { if (!v) return ''; const x = new Date(v); return new Date(x - x.getTimezoneOffset() * 6e4).toISOString().slice(0, 16); };
  const utc = (v) => (v ? new Date(v).toISOString() : null);
  const edit = (a) => panel($('#slot', root), { title: a ? 'Edit announcement' : 'New announcement', intro: 'Shows at the top of the workspace for everyone in the agencies you choose, until they close it or it ends.', submit: a ? 'Save' : 'Publish', setup: reach,
    list: [{ name: 'title', label: 'Title', value: a && a.title, required: true, half: true }, { name: 'tone', label: 'Kind', type: 'select', value: (a && a.tone) || 'info', options: Object.entries(TONES).map(([value, label]) => ({ value, label })), half: true }, { name: 'body', label: 'Message', type: 'textarea', rows: 3, value: a && a.body }, { name: 'link_url', label: 'Link', value: a && a.link_url, placeholder: 'https://…', optional: true, half: true }, { name: 'link_text', label: 'Link text', value: a && a.link_text, placeholder: 'Read more', optional: true, half: true }, { name: 'starts_at', label: 'From', type: 'datetime', value: local(a && a.starts_at), hint: 'Empty = now', half: true }, { name: 'ends_at', label: 'Until', type: 'datetime', value: local(a && a.ends_at), hint: 'Empty = until you stop it', half: true }, ...audience(a && a.audience), { name: 'is_active', label: 'Show it', type: 'switch', value: a ? a.is_active : true }],
    onSubmit: (v) => api('announcements' + (a ? '/' + a.id : ''), { method: a ? 'PUT' : 'POST', body: { ...body(v), starts_at: utc(v.starts_at), ends_at: utc(v.ends_at) } }), onDone: (o) => { set(o); flash('Saved'); } });
  const compose = () => {
    const close = panel($('#slot', root), { title: 'Email agencies', intro: 'Goes to the billing contact of every agency you choose, in our brand.', submit: 'Send to agencies', setup: (f) => { reach(f); $('.form-foot', f).insertAdjacentHTML('afterbegin', '<button type="button" class="btn" id="test">Send me a test</button>'); $('#test', f).onclick = async (e) => { const b = e.currentTarget; b.disabled = true; const v = Object.fromEntries(['subject', 'body', 'link_url', 'link_text'].map((k) => [k, f.elements[k].value.trim() || null])); await run(() => api('broadcasts', { method: 'POST', body: { ...v, test: true } }), (o) => o.message); b.disabled = false; }; },
      list: [{ name: 'subject', label: 'Subject', required: true }, { name: 'body', label: 'Message', type: 'textarea', rows: 8, required: true, hint: 'A blank line starts a new paragraph.' }, { name: 'link_url', label: 'Button link', placeholder: 'https://…', optional: true, half: true }, { name: 'link_text', label: 'Button text', placeholder: 'Read more', optional: true, half: true }, ...audience(null), { name: '_sure', label: 'Yes, send this email', type: 'check' }],
      onSubmit: (v) => { if (!v._sure) throw Object.assign(new Error(''), { errors: { _sure: ['Tick this to send.'] } }); const b = body(v); delete b._sure; return api('broadcasts', { method: 'POST', body: b }); }, onDone: (o) => { set(o); flash(o.message); } });
    return close;
  };
  const set = (o) => { d = { ...d, ...o }; draw(); };
  const draw = () => {
    crumbs(['Growth', '#/leads'], ['Messages']);
    const c = can('comms');
    put(root, html`${head('Messages', 'Tell agencies what’s new: inside their workspace or by email.', c ? html`<button class="btn" id="mail">${icon('mail')} Email agencies</button><button class="btn primary" id="ann">${icon('plus')} Announcement</button>` : '')}<div class="slot" id="slot"></div><nav class="tabs"><a href="#/messages/announcements" class="${tab === 'announcements' ? 'on' : ''}">Announcements</a><a href="#/messages/emails" class="${tab === 'emails' ? 'on' : ''}">Emails sent</a></nav><div class="card flush"><div id="tb"></div></div>`);
    if (tab === 'emails') table($('#tb', root), { rows: d.broadcasts, empty: { icon: 'mail', title: 'No emails sent yet' }, columns: [{ key: 'subject', label: 'Email', render: (b) => html`<b>${b.subject}</b><br><span class="muted small wrap">${b.body.slice(0, 120)}${b.body.length > 120 ? '…' : ''}</span>` }, { key: 'recipients', label: 'Agencies', cls: 'num', render: (b) => n0(b.recipients) }, { key: 'by', label: 'Sent by', render: (b) => b.by || '—' }, { key: 'at', label: 'When', render: (b) => dt(b.at) }] });
    else table($('#tb', root), { rows: d.announcements, empty: { icon: 'bell', title: 'No announcements yet', text: 'Publish one to show it at the top of agencies’ workspaces.' }, columns: [{ key: 'title', label: 'Announcement', render: (a) => html`<b>${a.title}</b><br><span class="muted small wrap">${(a.body || '').slice(0, 110)}</span>` }, { key: 'state', label: 'State', render: (a) => tag(a.state) }, { key: 'tone', label: 'Kind', render: (a) => TONES[a.tone] }, { key: 'reach', label: 'Agencies', cls: 'num', render: (a) => n0(a.reach) }, { key: 'ends_at', label: 'Until', render: (a) => (a.ends_at ? dt(a.ends_at) : 'You stop it') }, { key: 'x', label: '', render: (a) => (c ? html`<div class="acts"><button class="btn sm" data-e="${a.id}">Edit</button><button class="btn sm danger" data-d="${a.id}">Delete</button></div>` : '') }] });
    if (c) { $('#ann', root).onclick = () => edit(null); $('#mail', root).onclick = compose; }
  };
  on(root, 'click', '[data-e]', (e, b) => edit(d.announcements.find((a) => a.id === +b.dataset.e)));
  on(root, 'click', '[data-d]', (e, b) => { const a = d.announcements.find((x) => x.id === +b.dataset.d); panel($('#slot', root), { title: 'Delete “' + a.title + '”', intro: 'It disappears from workspaces at once.', submit: 'Delete', danger: true, onSubmit: () => api('announcements/' + a.id, { method: 'DELETE' }), onDone: (o) => { set(o); flash('Deleted'); } }); });
  draw();
}
