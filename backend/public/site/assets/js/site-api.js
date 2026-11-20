// Website ↔ platform wiring. Works on any page that follows deploy/site-contract.md (the Claude Design hand-off):
// forms (data-api), workspace address check, pricing from live plans, the 3-step sign-up wizard with the live
// "setting up your workspace" screen, workspace finder, contact/demo/newsletter. No framework; safe to load on every page.
(() => {
  const API = '/api/public/';
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
  const params = new URLSearchParams(location.search);
  const rand = (n) => 'R ' + Number(n).toLocaleString('en-ZA', { maximumFractionDigits: 0 });
  const LIMIT_ALIASES = { 'limits.insight_credits': 'limits.insight_reports' };

  async function call(path, { method = 'GET', body } = {}) {
    const res = await fetch(API + path, { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: body ? JSON.stringify(body) : undefined });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) { const err = new Error(data.message || 'Something went wrong — please try again.'); err.errors = data.errors || {}; err.status = res.status; throw err; }
    return data;
  }

  // ---- form helpers ------------------------------------------------------------------------------
  function values(form) {
    const out = {};
    $$('[data-field]', form).forEach((el) => {
      const k = el.dataset.field;
      if (el.type === 'checkbox') out[k] = el.checked;
      else if (el.type === 'radio') { if (el.checked) out[k] = el.value; }
      else out[k] = el.value.trim();
    });
    const hp = form.querySelector('[name="website"]'); // honeypot (hidden field) if the design has one
    if (hp && hp.value) out.website = hp.value;
    return out;
  }
  function clearErrors(form) {
    $$('[data-error]', form).forEach((e) => { e.textContent = ''; e.hidden = true; });
    $$('[aria-invalid]', form).forEach((e) => e.removeAttribute('aria-invalid'));
    const m = $('[data-form-message]', form); if (m) { m.textContent = ''; m.dataset.state = ''; }
  }
  function showErrors(form, err) {
    let first = null;
    Object.entries(err.errors || {}).forEach(([k, msgs]) => {
      const slot = $(`[data-error="${k}"]`, form); const input = $(`[data-field="${k}"]`, form);
      if (slot) { slot.textContent = msgs[0]; slot.hidden = false; }
      if (input) { input.setAttribute('aria-invalid', 'true'); first ??= input; }
    });
    message(form, Object.keys(err.errors || {}).length ? 'Please check the highlighted fields.' : err.message, 'error');
    return first;
  }
  function message(form, text, state = 'ok') {
    const m = $('[data-form-message]', form);
    if (m) { m.textContent = text; m.dataset.state = state; m.setAttribute('role', state === 'error' ? 'alert' : 'status'); }
  }
  function busy(form, on) {
    $$('button[type="submit"], [data-submit]', form).forEach((b) => { b.disabled = on; b.setAttribute('aria-busy', on ? 'true' : 'false'); });
  }

  // ---- workspace address (slug) --------------------------------------------------------------
  function slugify(v) { return v.toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40); }
  function wireSlug(form) {
    const input = $('[data-slug-check]', form); if (!input) return;
    const status = $('[data-slug-status]', form); const preview = $('[data-slug-preview]', form);
    const company = $('[data-field="company_name"]', form);
    let touched = !!input.value; let timer; let seq = 0;
    const set = (state, text) => { if (status) { status.dataset.state = state; status.textContent = text; } input.dataset.state = state; };
    const check = () => {
      const slug = slugify(input.value);
      if (preview) preview.textContent = (slug || 'youragency') + '.' + (preview.dataset.domain || location.host.replace(/^www\./, ''));
      if (!slug) return set('invalid', '');
      set('checking', 'Checking…');
      const mine = ++seq;
      clearTimeout(timer);
      timer = setTimeout(async () => {
        try {
          const r = await call('slug-available?slug=' + encodeURIComponent(slug));
          if (mine !== seq) return;
          if (preview) preview.textContent = r.preview;
          r.available ? set('available', 'Available') : set(r.reason && r.reason.includes('Use 3') ? 'invalid' : 'taken', r.reason || 'Taken');
        } catch { set('invalid', ''); }
      }, 350);
    };
    input.addEventListener('input', () => { touched = true; input.value = slugify(input.value); check(); });
    company && company.addEventListener('input', () => { if (!touched) { input.value = slugify(company.value); check(); } });
    if (input.value) check();
  }

  // ---- pricing ----------------------------------------------------------------------------------
  function get(obj, path) { return path.split('.').reduce((o, k) => (o == null ? o : o[k]), obj); }
  function fill(node, plan, cycle) {
    $$('[data-bind]', node).concat(node.matches && node.matches('[data-bind]') ? [node] : []).forEach((el) => {
      const key = LIMIT_ALIASES[el.dataset.bind] || el.dataset.bind;
      let v = key === 'price' ? (cycle === 'annual' ? plan.price_annual : plan.price_monthly) : get(plan, key);
      if (key === 'modules') { el.innerHTML = ''; (plan.modules || []).forEach((m) => { const li = document.createElement('li'); li.textContent = m.label; el.appendChild(li); }); return; }
      if (key.startsWith('price')) v = v ? rand(v) : 'Talk to us';
      else if (key.startsWith('limits.')) v = v == null ? 'Unlimited' : Number(v).toLocaleString('en-ZA');
      el.textContent = v ?? '';
    });
    $$('[data-plan-cta]', node).forEach((a) => {
      const url = '/site/signup.html?plan=' + encodeURIComponent(plan.key) + '&cycle=' + cycle;
      if (a.tagName === 'A') a.href = url; else a.onclick = () => (location.href = url);
    });
    if (plan.featured) node.dataset.featured = 'true';
  }
  async function wirePlans() {
    const boxes = $$('[data-plans]'); if (!boxes.length) return;
    let data; try { data = await call('plans'); } catch { return; } // static fallback stays
    const render = (cycle) => boxes.forEach((box) => {
      const card = $('template[data-plan-card]', box); const row = $('template[data-plan-row]', box);
      $$('[data-plan-rendered]', box).forEach((n) => n.remove());
      const list = $('[data-plan-list]', box) || box;
      if (card) data.plans.forEach((p) => { const n = card.content.firstElementChild.cloneNode(true); n.dataset.planRendered = ''; fill(n, p, cycle); list.appendChild(n); });
      if (row) { // comparison table: one row per module and per limit, one cell per plan
        const body = $('[data-plan-rows]', box) || list;
        const rows = [...Object.entries({ users: 'Users', branches: 'Branches', listings: 'Active listings', storage_gb: 'Storage (GB)', insight_reports: 'Insight reports a month' })
          .map(([k, label]) => ({ label, cell: (p) => (p.limits[k] == null ? 'Unlimited' : Number(p.limits[k]).toLocaleString('en-ZA')) })),
          ...data.modules.map((m) => ({ label: m.label, cell: (p) => (p.modules.some((x) => x.key === m.key) ? '✓' : '—') }))];
        rows.forEach((r) => { const n = row.content.firstElementChild.cloneNode(true); n.dataset.planRendered = '';
          const l = $('[data-bind="label"]', n); if (l) l.textContent = r.label;
          const cells = $('[data-plan-cells]', n) || n;
          data.plans.forEach((p) => { const c = document.createElement(n.tagName === 'TR' ? 'td' : 'span'); c.textContent = r.cell(p); cells.appendChild(c); });
          body.appendChild(n); });
      }
      $$('[data-plans-fallback]', box).forEach((f) => (f.hidden = true));
      box.dataset.cycle = cycle;
    });
    const toggles = $$('[data-billing-toggle], [data-cycle-option]');
    let cycle = params.get('cycle') === 'annual' ? 'annual' : 'monthly';
    toggles.forEach((t) => t.addEventListener(t.type === 'checkbox' ? 'change' : 'click', () => {
      cycle = t.type === 'checkbox' ? (t.checked ? 'annual' : 'monthly') : t.dataset.cycleOption || (cycle === 'annual' ? 'monthly' : 'annual');
      toggles.forEach((x) => { if (x.type === 'checkbox') x.checked = cycle === 'annual'; else x.setAttribute('aria-pressed', String((x.dataset.cycleOption || '') === cycle)); });
      render(cycle);
    }));
    render(cycle);
  }

  // ---- sign-up wizard ---------------------------------------------------------------------------
  const STEP_MAP = { database: 'workspace', tables: 'books', reference: 'books', brand: 'brand', admin: 'brand', ready: 'ready' };
  function wireWizard(form) {
    const steps = $$('[data-step]', form); if (!steps.length) return;
    let at = 0;
    const show = (i) => { at = i; steps.forEach((s, j) => { s.hidden = j !== i; s.setAttribute('aria-hidden', String(j !== i)); });
      $$('[data-step-indicator]').forEach((d) => (d.dataset.state = +d.dataset.stepIndicator - 1 < i ? 'done' : +d.dataset.stepIndicator - 1 === i ? 'active' : ''));
      const f = $('input, select, textarea', steps[i]); f && f.focus({ preventScroll: true }); };
    const valid = (i) => { let ok = true; $$('[required]', steps[i]).forEach((el) => { if (!el.checkValidity()) { ok = false; el.setAttribute('aria-invalid', 'true'); } });
      const slug = $('[data-slug-check]', steps[i]); if (slug && ['taken', 'invalid'].includes(slug.dataset.state)) ok = false;
      if (!ok) { const first = $('[aria-invalid="true"]', steps[i]); first && first.reportValidity && first.reportValidity(); } return ok; };
    $$('[data-next]', form).forEach((b) => b.addEventListener('click', (e) => { e.preventDefault(); if (valid(at)) show(Math.min(at + 1, steps.length - 1)); }));
    $$('[data-back]', form).forEach((b) => b.addEventListener('click', (e) => { e.preventDefault(); show(Math.max(at - 1, 0)); }));
    // Plan from the pricing page link.
    const plan = params.get('plan'); const cyc = params.get('cycle');
    if (plan) $$(`[data-field="plan"]`, form).forEach((el) => { if (el.type === 'radio') el.checked = el.value === plan; else el.value = plan; });
    if (cyc) $$(`[data-field="billing_cycle"]`, form).forEach((el) => { if (el.type === 'radio') el.checked = el.value === cyc; else if (el.type === 'checkbox') el.checked = cyc === 'annual'; else el.value = cyc; });
    form.wizardGoTo = (field) => { const i = steps.findIndex((s) => $(`[data-field="${field}"]`, s)); if (i >= 0) show(i); };
    show(0);
  }
  function strength(input) {
    const meter = $('[data-password-strength]'); if (!input || !meter) return;
    input.addEventListener('input', () => { const v = input.value; let s = 0;
      if (v.length >= 10) s++; if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++; if (/\d/.test(v)) s++; if (/[^A-Za-z0-9]/.test(v) || v.length >= 14) s++;
      meter.dataset.score = String(s); meter.textContent = ['Too short', 'Weak', 'Fair', 'Good', 'Strong'][s]; });
  }
  async function provisioning(id) {
    const screen = $('[data-provisioning]'); if (screen) { screen.hidden = false; $$('[data-step]').forEach((s) => (s.hidden = true)); const f = $('form[data-api="signup"]'); if (f && !f.contains(screen)) f.hidden = true; }
    for (let i = 0; i < 120; i++) {
      let st; try { st = await call('signup/' + id); } catch { await new Promise((r) => setTimeout(r, 2000)); continue; }
      const done = new Set(st.steps.filter((x) => x.done).map((x) => STEP_MAP[x.key]));
      const order = ['workspace', 'books', 'brand', 'ready'];
      const active = order.find((k) => !done.has(k));
      $$('[data-provision-step]').forEach((el) => (el.dataset.state = done.has(el.dataset.provisionStep) && !(el.dataset.provisionStep === 'brand' && !st.steps.find((x) => x.key === 'admin').done) ? 'done' : el.dataset.provisionStep === active ? 'active' : ''));
      if (st.status === 'ready') { setTimeout(() => (location.href = st.url), 1200); return; }
      if (st.status === 'failed') { const m = $('[data-provisioning] [data-form-message]') || $('[data-form-message]'); if (m) { m.textContent = st.message; m.dataset.state = 'error'; } return; }
      await new Promise((r) => setTimeout(r, 1500));
    }
  }

  // ---- forms ------------------------------------------------------------------------------------
  const HANDLERS = {
    signup: async (form, v) => { const out = await call('signup', { method: 'POST', body: { ...v, billing_cycle: v.billing_cycle === true ? 'annual' : v.billing_cycle === false ? 'monthly' : v.billing_cycle || 'monthly' } });
      if (out.id) await provisioning(out.id); },
    contact: async (form, v) => { const out = await call('contact', { method: 'POST', body: v }); form.reset(); message(form, out.message); },
    demo: async (form, v) => { const out = await call('demo', { method: 'POST', body: v }); form.reset(); message(form, out.message); },
    newsletter: async (form, v) => { const out = await call('newsletter', { method: 'POST', body: v }); form.reset(); message(form, out.message); },
    'find-workspace': async (form, v) => { const out = await call('find-workspace', { method: 'POST', body: { email: v.email } }); message(form, out.message); },
    'forgot-workspace': async (form, v) => { const out = await call('find-workspace', { method: 'POST', body: { email: v.email } }); message(form, out.message); },
    // "Enter your workspace address": straight to the agency's sign-in page.
    'go-workspace': async (form, v) => { const out = await call('workspace/' + encodeURIComponent(slugify(v.slug || ''))); location.href = out.url + 'auth/Login.html'; },
  };
  function wireForm(form) {
    const kind = form.dataset.api; const handler = HANDLERS[kind]; if (!handler) return;
    form.noValidate = kind === 'signup'; // the wizard validates step by step
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearErrors(form);
      busy(form, true);
      try { await handler(form, values(form)); } catch (err) {
        const first = showErrors(form, err);
        if (first && form.wizardGoTo) form.wizardGoTo(first.dataset.field);
        first && first.focus();
      } finally { busy(form, false); }
    });
    wireSlug(form);
    wireWizard(form);
    strength($('[data-field="password"]', form));
  }

  function start() {
    $$('form[data-api]').forEach(wireForm);
    wirePlans();
    // Theme toggle (light / dark), remembered on this device.
    const saved = (() => { try { return localStorage.getItem('site-theme'); } catch { return null; } })();
    if (saved) document.documentElement.dataset.theme = saved;
    $$('[data-theme-toggle]').forEach((b) => b.addEventListener('click', () => {
      const dark = (document.documentElement.dataset.theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')) !== 'dark';
      document.documentElement.dataset.theme = dark ? 'dark' : 'light';
      try { localStorage.setItem('site-theme', dark ? 'dark' : 'light'); } catch { /* private mode */ }
    }));
  }
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();
