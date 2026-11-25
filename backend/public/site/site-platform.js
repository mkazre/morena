// Morena CRM website ↔ platform. Loaded on every page right after support.js.
//  - window.MCRM: API helpers the page scripts use (plans, workspace address check, sign-up, sign-in).
//  - Plain forms (Contact, Book a demo, Forgot workspace, newsletter) are handled here by delegation, so they work
//    however late the page renders: <form data-api="contact|demo|newsletter|forgot-workspace|find-workspace"> with
//    [data-field] inputs, [data-error="field"] slots and one [data-form-message].
(function () {
  'use strict';
  const API = '/api/public/';

  async function api(path, opts) {
    opts = opts || {};
    let res;
    try {
      res = await fetch(API + path, { method: opts.method || 'GET', credentials: 'same-origin',
        headers: opts.form ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json' }, body: opts.form || (opts.body ? JSON.stringify(opts.body) : undefined) });
    } catch (e) {
      const err = new Error('No connection — check your internet and try again.'); err.errors = {}; throw err;
    }
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      const err = new Error(res.status === 429 ? 'Too many attempts — please wait a few minutes and try again.' : (data.message || 'Something went wrong — please try again.'));
      err.errors = data.errors || {}; err.status = res.status; throw err;
    }
    return data;
  }

  let plansPromise = null;
  const R = (n) => 'R' + Number(n).toLocaleString('en-ZA', { maximumFractionDigits: 0 }).replace(/,/g, ' ');

  window.MCRM = {
    api,
    R,
    /** Public plans from the platform (cached per page). */
    plans: () => (plansPromise ||= api('plans')),
    /** "Rivonia Properties" → "rivonia-properties" */
    slugify: (v) => String(v || '').toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40),
    domain: () => location.host.replace(/^www\./, '').replace(/:\d+$/, '') === 'localhost' ? 'localhost' : location.host.replace(/^www\./, ''),
    /** "/blog/my-post" → "my-post" (null anywhere else, e.g. the page opened without a post) */
    slug: (section) => { const m = location.pathname.match(/^\/([a-z-]+)\/([a-z0-9-]+)\/?$/); return m && m[1] === section ? m[2] : null; },
    /** Content from the console; ?preview=1 is passed on, so our people can look before publishing. */
    content: (path) => api(path + (new URLSearchParams(location.search).has('preview') ? '?preview=1' : '')),
    /** Puts the text written in the console (made safe on the server) in the page, once. */
    fill: (id, html) => { const el = document.getElementById(id); if (el && el.dataset.filled !== '1') { el.innerHTML = html || ''; el.dataset.filled = '1'; } },
    date: (v) => (v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : ''),
    param: (k) => new URLSearchParams(location.search).get(k),
    /** % saved by paying annually, from the first plan with prices. */
    annualSaving: (plans) => { const p = plans.find((x) => x.price_monthly > 0); return p ? Math.round((1 - p.price_annual / (p.price_monthly * 12)) * 100) : 0; },
  };

  // A link without a page yet (href="#") stays where it is: with <base href> a bare "#" would open /site/.
  document.addEventListener('click', (e) => {
    const a = e.target.closest && e.target.closest('a[href="#"]');
    if (!a) return;
    e.preventDefault();
    // "Chat to us on WhatsApp": the number (or email) set in the console.
    if (a.dataset.support) {
      window.MCRM.plans().then((d) => {
        const s = d.support || {};
        const n = String(s.whatsapp || '').replace(/\D/g, '');
        location.href = n ? 'https://wa.me/' + n : 'mailto:' + (s.email || '');
      }).catch(() => {});
    }
  });

  // ---- plain forms ---------------------------------------------------------------------------
  const ROUTES = { contact: 'contact', demo: 'demo', newsletter: 'newsletter', 'forgot-workspace': 'find-workspace', 'find-workspace': 'find-workspace' };

  function values(form) {
    const out = {};
    form.querySelectorAll('[data-field]').forEach((el) => {
      const k = el.getAttribute('data-field');
      if (el.type === 'checkbox') out[k] = el.checked;
      else if (el.type === 'radio') { if (el.checked) out[k] = el.value; }
      else if (el.value !== undefined && el.value !== '') out[k] = el.value.trim();
    });
    const hp = form.querySelector('[name="website"]');
    if (hp && hp.value) out.website = hp.value;
    return out;
  }

  document.addEventListener('submit', async (e) => {
    const form = e.target.closest && e.target.closest('form[data-api]');
    if (!form || !ROUTES[form.getAttribute('data-api')] || form.hasAttribute('data-handled-by-page')) return;
    e.preventDefault();
    const msg = form.querySelector('[data-form-message]');
    form.querySelectorAll('[data-error]').forEach((x) => { x.textContent = ''; });
    form.querySelectorAll('[aria-invalid]').forEach((x) => x.removeAttribute('aria-invalid'));
    const btn = form.querySelector('button[type="submit"]');
    const label = btn && btn.textContent;
    if (btn) { btn.disabled = true; btn.textContent = 'Sending…'; }
    const v = values(form);
    const kind = form.getAttribute('data-api');
    try {
      const out = await api(ROUTES[kind], { method: 'POST', body: kind.includes('workspace') ? { email: v.email } : v });
      if (msg) { msg.textContent = out.message; msg.style.color = '#2f7d5a'; msg.setAttribute('role', 'status'); }
      form.querySelectorAll('input:not([type=hidden]), textarea').forEach((x) => { if (x.type === 'checkbox') x.checked = false; else x.value = ''; });
    } catch (err) {
      let first = null;
      Object.entries(err.errors || {}).forEach(([k, m]) => {
        const slot = form.querySelector('[data-error="' + k + '"]');
        if (slot) slot.textContent = m[0];
        const input = form.querySelector('[data-field="' + k + '"]');
        if (input) { input.setAttribute('aria-invalid', 'true'); first = first || input; }
      });
      if (msg) { msg.textContent = Object.keys(err.errors || {}).length ? 'Please check the highlighted fields.' : err.message; msg.style.color = '#b42318'; msg.setAttribute('role', 'alert'); }
      if (first) first.focus();
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = label; }
    }
  }, true);
})();
