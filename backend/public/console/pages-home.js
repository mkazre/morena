// Dashboard and your own account.
import { $, R0, ago, api, bind, chart, day, dt, fields, hbars, head, html, icon, inDays, n0, plural, put, short, skyline, state, tag, tile, can, flash } from './core.js?v=3';
import { badge, crumbs, reload } from './app.js?v=3';

const tone = (t) => (/fail|suspend|lock|cancel|mismatch/.test(t) ? 'bad' : /paid|ready|reactivat|signup|created/.test(t) ? 'ok' : 'brand');

export async function dashboard(root) {
  const d = await api('dashboard');
  crumbs(['Dashboard']);
  badge('leads', d.new_leads);
  badge('careers', d.new_applications);
  badge('collections', (d.counts.past_due || 0) + (d.counts.suspended || 0) + (d.counts.locked || 0));
  const hour = new Date().getHours();
  const diff = d.signups_30d - d.signups_prev_30d;
  const open = (d.counts.trialing || 0) + (d.counts.active || 0) + (d.counts.past_due || 0) + (d.counts.suspended || 0);
  put(root, html`<section class="hero">${skyline}<div class="row between" style="position:relative;align-items:flex-start"><div><h1 tabindex="-1">Good ${hour < 12 ? 'morning' : hour < 18 ? 'afternoon' : 'evening'}, ${state.me.name.split(' ')[0]}</h1><p>${new Date().toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</p></div>
      <div class="row">${can('agencies') ? html`<a class="btn gold" href="#/new-agency">${icon('plus')} New agency</a>` : ''}<a class="btn" href="#/agencies">All agencies</a></div></div>
      <div class="hero-nums"><div><small>Monthly recurring</small><b>${R0(d.mrr)}</b></div><div><small>Yearly recurring</small><b>${R0(d.arr)}</b></div><div><small>Paying agencies</small><b>${n0(d.paying)}</b></div><div><small>On trial</small><b>${n0(d.counts.trialing || 0)}</b></div></div></section>
    <div class="grid g4" style="margin-bottom:18px">${tile('trend-up', 'New agencies', n0(d.signups_30d), html`last 30 days · <span class="${diff >= 0 ? 'up' : 'down'}">${diff >= 0 ? '+' : ''}${diff}</span> vs before`)}${tile('wallet', 'Average per agency', R0(d.arpu), 'a month')}${tile('target', 'Trials that stay', d.conversion == null ? '—' : d.conversion + '%', 'of trials ended in 90 days')}${tile('receipt', 'Waiting to be paid', R0(d.open_invoices.total), html`<a href="#/invoices?status=open">${plural(d.open_invoices.count, 'invoice')}</a> · churn ${d.churn}%`)}</div>
    <div class="split"><div class="stack">
      <div class="card"><div class="card-head"><div><h2>Revenue received</h2><p>Paid invoices per month, VAT included</p></div></div><div id="rev"></div></div>
      <div class="card"><div class="card-head"><div><h2>Agencies on the platform</h2><p>Total at the end of each month</p></div><b>${plural(open, 'open workspace')}</b></div><div id="gro"></div></div>
      <div class="grid g2"><div class="card"><div class="card-head"><div><h2>Recurring revenue by package</h2><p>Per month</p></div></div>${hbars(d.by_plan.map((p) => ({ label: p.name, value: p.mrr, note: '· ' + p.agencies })), short)}</div>
        <div class="card"><div class="card-head"><h2>Agencies by status</h2></div>${Object.keys(d.counts).length ? html`<div class="list">${Object.entries(d.counts).map(([s, n]) => html`<a href="#/agencies?status=${s}">${tag(s)}<span class="grow"></span><b>${n0(n)}</b></a>`)}</div>` : html`<p class="muted">No agencies yet.</p>`}</div></div></div>
    <div class="stack"><div class="card"><div class="card-head"><h2>Needs attention</h2></div>${d.attention.length ? html`<div class="list">${d.attention.map((a) => html`<a href="${a.href}"><span class="dot ${a.tone}">${icon(a.icon)}</span><span class="grow t">${a.text}</span>${icon('chevron-right')}</a>`)}</div>` : html`<div class="callout ok">${icon('check-circle')}<span>All clear. Nothing needs you right now.</span></div>`}</div>
      <div class="card"><div class="card-head"><h2>Trials ending this week</h2></div>${d.trials_ending.length ? html`<div class="list">${d.trials_ending.map((t) => html`<a href="#/agencies/${t.id}"><span class="grow"><b class="t">${t.name}</b><br><small class="muted">${day(t.trial_ends_at)}${t.card ? ' · card saved' : ''}</small></span><span class="tag ${t.card ? 'ok' : 'warn'}">${inDays(t.trial_ends_at)}</span></a>`)}</div>` : html`<p class="muted">None.</p>`}</div>
      <div class="card"><div class="card-head"><h2>Latest activity</h2><a class="small strong" href="#/activity">See all</a></div><div class="timeline">${d.activity.map((e) => html`<div class="${tone(e.type)}"><b>${e.tenant ? html`<a href="#/agencies/${e.tenant.id}">${e.tenant.name}</a>` : ''}</b> ${e.message || e.type}<small title="${dt(e.at)}">${ago(e.at)}</small></div>`)}</div>${d.activity.length ? '' : html`<p class="muted">Nothing yet.</p>`}</div></div></div>`);
  chart($('#rev', root), d.revenue.map((m) => ({ label: m.month, value: m.total })), { kind: 'bar', fmt: R0, axis: short, label: 'Revenue received per month' });
  chart($('#gro', root), d.growth.map((m) => ({ label: m.month, value: m.total, note: m.new + ' new' })), { kind: 'line', fmt: n0, label: 'Agencies at the end of each month' });
}

export async function account(root) {
  const me = state.me;
  crumbs(['Your account']);
  put(root, html`${head('Your account', 'Your details, password and two-factor sign-in.')}<div class="grid g2"><div class="stack">
    <form class="card" id="a1"><div class="card-head"><h2>Your details</h2></div>${fields([{ name: 'name', label: 'Name', value: me.name, required: true }, { name: 'email', label: 'Email', type: 'email', value: me.email, required: true }])}<div class="form-foot"><button type="submit" class="btn primary">Save</button><span class="form-msg"></span></div></form>
    <form class="card" id="a2"><div class="card-head"><div><h2>Password</h2><p>At least 12 characters, with letters and numbers.</p></div></div>${fields([{ name: 'current_password', label: 'Current password', type: 'password', required: true, auto: 'current-password' }, { name: 'password', label: 'New password', type: 'password', required: true, auto: 'new-password' }, { name: 'password_confirmation', label: 'New password again', type: 'password', required: true, auto: 'new-password' }])}<div class="form-foot"><button type="submit" class="btn primary">Change password</button><span class="form-msg"></span></div></form></div>
    <div class="stack"><div class="card"><div class="card-head"><h2>Access</h2></div><dl class="kv"><dt>Role</dt><dd style="text-transform:capitalize">${me.role}</dd><dt>Last sign-in</dt><dd>${dt(me.last_login_at)}</dd><dt>You can change</dt><dd><div class="chips">${me.can.map((c) => html`<span class="tag plain brand">${({ agencies: 'Agencies', support: 'Support', billing: 'Billing', plans: 'Packages', leads: 'Leads', comms: 'Messages', system: 'System', staff: 'Team', settings: 'Settings' })[c] || c}</span>`)}</div></dd></dl></div>
    <form class="card" id="a3"><div class="card-head"><div><h2>Two-factor sign-in</h2><p>New phone? Reset it here, then set up the new one when you sign in.</p></div><span class="tag ok">On</span></div>${fields([{ name: 'current_password', label: 'Current password', type: 'password', required: true, auto: 'current-password' }])}<div class="form-foot"><button type="submit" class="btn danger">Reset and sign out</button><span class="form-msg"></span></div></form></div></div>`);
  bind($('#a1', root), (v) => api('me', { method: 'PUT', body: v }), (o) => { state.me = o.user; flash('Saved'); reload(); });
  bind($('#a2', root), (v) => api('me/password', { method: 'PUT', body: v }), () => { flash('Password changed'); $('#a2', root).reset(); });
  bind($('#a3', root), (v) => api('me/reset-two-factor', { method: 'POST', body: v }), () => location.reload());
}
