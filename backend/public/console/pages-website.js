// The website: blog and help centre (same pages, two areas), careers with applications, and the status page.
import { $, $$, ago, api, bind, can, day, dt, fields, flash, go, head, html, icon, initials, iso, n0, on, panel, plural, put, raw, rowPanel, run, state, table, tag, tile } from './core.js?v=3';
import { badge, crumbs } from './app.js?v=3';
import { editor, pictures } from './editor.js?v=3';

const AREA = {
  blog: { name: 'Blog', one: 'post', about: 'Posts on the website’s blog. What you publish is live at once.', cat: 'Category', cats: 'Categories', url: '/blog', add: 'New post', icon: 'library' },
  help: { name: 'Help centre', one: 'article', about: 'Guides agencies find in the help centre, grouped by topic.', cat: 'Topic', cats: 'Topics', url: '/help-centre', add: 'New article', icon: 'documents' },
};
const local = (v) => { if (!v) return ''; const x = new Date(v); return new Date(x - x.getTimezoneOffset() * 6e4).toISOString().slice(0, 16); };
const utc = (v) => (v ? new Date(v).toISOString() : null);
const slugify = (v) => String(v || '').toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 150);
const site = (path, preview) => location.origin + path + (preview ? '?preview=1' : '');
const updown = (id) => html`<button class="icon-btn" data-up="${id}" aria-label="Move up" title="Move up">↑</button><button class="icon-btn" data-down="${id}" aria-label="Move down" title="Move down">↓</button>`;

// ---- unsaved work is kept in this browser, and offered again ---------------------------------------------------------
const drafts = {
  get: (k) => { try { return JSON.parse(localStorage.getItem('console-draft-' + k) || 'null'); } catch (e) { return null; } },
  put: (k, v) => { try { localStorage.setItem('console-draft-' + k, JSON.stringify({ ...v, _at: new Date().toISOString() })); } catch (e) { /* full or blocked */ } },
  drop: (k) => { try { localStorage.removeItem('console-draft-' + k); } catch (e) { /* blocked */ } },
};
/** Keeps a form (and its editor) while it is being changed; offers what was left behind. */
function keeper(root, key, form, ed, savedAt, apply) {
  let timer, dirty = false;
  const read = () => { const o = { body: ed.html() }; for (const el of form.elements) if (el.name) o[el.name] = el.type === 'checkbox' ? el.checked : el.value; return o; };
  const touch = () => { if (!root.isConnected) return; dirty = true; clearTimeout(timer); timer = setTimeout(() => { if (dirty) drafts.put(key, read()); }, 1200); };
  form.addEventListener('input', touch);
  const old = drafts.get(key);
  if (old && (!savedAt || old._at > new Date(savedAt).toISOString())) {
    const bar = $('#kept', root);
    put(bar, html`<div class="callout warn" style="margin-bottom:18px;align-items:center"><span class="grow">You have changes here from ${dt(old._at)} that were not saved.</span><button type="button" class="btn sm" data-back>Bring them back</button><button type="button" class="btn sm ghost" data-drop>Discard</button></div>`);
    $('[data-back]', bar).onclick = () => { apply(old); put(bar, ''); flash('Your changes are back'); };
    $('[data-drop]', bar).onclick = () => { drafts.drop(key); put(bar, ''); };
  }
  return { touch, done: () => { dirty = false; clearTimeout(timer); drafts.drop(key); } };
}

// ==== blog and help centre ============================================================================================

export const blog = (root, id) => area(root, 'blog', id);
export const help = (root, id) => area(root, 'help', id);

function area(root, key, id) {
  if (id === 'new' || /^\d+$/.test(id || '')) return article(root, key, id);
  if (id === 'pictures') return library(root, key);
  return id === 'categories' ? categories(root, key) : articles(root, key);
}
const tabs = (key, now) => html`<nav class="tabs"><a href="#/${key}" class="${now === 'list' ? 'on' : ''}">${key === 'blog' ? 'Posts' : 'Articles'}</a><a href="#/${key}/categories" class="${now === 'cats' ? 'on' : ''}">${AREA[key].cats}</a><a href="#/${key}/pictures" class="${now === 'pics' ? 'on' : ''}">Pictures</a></nav>`;

async function articles(root, key) {
  const A = AREA[key], edit = can('website');
  let d = await api('site/' + key);
  crumbs(['Website', '#/' + key], [A.name]);
  const draw = () => {
    const live = d.data.filter((a) => a.state === 'published'), n = (s) => d.data.filter((a) => a.state === s).length;
    const yes = d.data.reduce((s, a) => s + a.helpful, 0), all = yes + d.data.reduce((s, a) => s + a.unhelpful, 0);
    put(root, html`${head(A.name, A.about, html`<a class="btn" href="${A.url}" target="_blank" rel="noopener">${icon('external')} View on the website</a>${edit ? html`<a class="btn primary" href="#/${key}/new">${icon('plus')} ${A.add}</a>` : ''}`)}${tabs(key, 'list')}
      <div class="grid g4" style="margin-bottom:18px">${tile('eye', 'On the website', n0(live.length))}${tile('pen', 'Drafts', n0(n('draft')))}${key === 'blog' ? tile('calendar', 'Scheduled', n0(n('scheduled'))) : tile('check-circle', 'Found helpful', all ? Math.round((yes / all) * 100) + '%' : '—', all ? plural(all, 'answer') : 'no answers yet')}${tile('trend-up', 'Views', n0(d.data.reduce((s, a) => s + a.views, 0)), 'one per visitor a day')}</div>
      <div class="slot" id="slot"></div><div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="q" placeholder="Search ${A.one}s" aria-label="Search"></div><select class="inp" id="st" aria-label="State"><option value="">All states</option><option value="published">Published</option><option value="draft">Drafts</option><option value="scheduled">Scheduled</option></select><select class="inp" id="ct" aria-label="${A.cat}"><option value="">${key === 'blog' ? 'All categories' : 'All topics'}</option>${d.categories.map((c) => html`<option value="${c.id}">${c.name}</option>`)}</select></div><div class="card flush"><div id="tb"></div></div>`);
    const list = () => {
      const q = $('#q', root).value.trim().toLowerCase(), st = $('#st', root).value, ct = $('#ct', root).value;
      const rows = d.data.filter((a) => (!q || (a.title + ' ' + (a.excerpt || '')).toLowerCase().includes(q)) && (!st || a.state === st) && (!ct || String(a.category_id) === ct));
      const order = key === 'help' && ct && !q && !st;
      table($('#tb', root), { rows, per: 30, csv: key, href: (a) => '#/' + key + '/' + a.id, empty: { icon: A.icon, title: d.data.length ? 'Nothing matches' : 'Nothing written yet' }, columns: [
        { key: 'title', label: A.one[0].toUpperCase() + A.one.slice(1), sortable: true, render: (a) => html`<div class="cell">${key === 'blog' ? html`<span class="thumb">${a.cover ? html`<img src="${a.cover}" alt="" loading="lazy">` : ''}</span>` : ''}<div><b class="wrap">${a.title}</b>${a.featured ? html` <span class="tag brand">Featured</span>` : ''}<span class="muted small wrap">${a.words ? plural(a.words, 'word') : 'No text yet'}${a.author && key === 'blog' ? ' · ' + a.author : ''}</span></div></div>` },
        { key: 'category', label: A.cat, sortable: true, render: (a) => a.category || '—' }, { key: 'state', label: 'State', sortable: true, render: (a) => tag(a.state) },
        key === 'blog' ? { key: 'published_at', label: 'Date', sortable: true, csv: (a) => iso(a.published_at), render: (a) => (a.state === 'draft' ? '—' : day(a.published_at)) } : { key: 'helpful', label: 'Helpful', cls: 'num', sort: (a) => a.helpful, csv: (a) => a.helpful + '/' + (a.helpful + a.unhelpful), render: (a) => (a.helpful + a.unhelpful ? a.helpful + ' of ' + (a.helpful + a.unhelpful) : '—') },
        { key: 'views', label: 'Views', cls: 'num', sort: (a) => a.views, render: (a) => n0(a.views) },
        { key: 'x', label: '', render: (a) => html`<div class="acts">${order && edit ? updown(a.id) : ''}${a.state === 'published' ? html`<a class="btn sm" href="${a.path}" target="_blank" rel="noopener">View</a>` : html`<a class="btn sm" href="${a.path}?preview=1" target="_blank" rel="noopener">Preview</a>`}${edit ? html`<a class="btn sm" href="#/${key}/${a.id}">Edit</a><button class="btn sm ghost" data-more="${a.id}">More</button>` : ''}</div>` }] });
    };
    for (const i of ['q', 'st', 'ct']) $('#' + i, root).oninput = list;
    list();
  };
  const set = (o, msg) => { const keep = ['q', 'st', 'ct'].map((i) => $('#' + i, root).value); d = o; draw(); ['q', 'st', 'ct'].forEach((i, k) => { $('#' + i, root).value = keep[k]; }); $('#q', root).oninput(); if (msg) flash(msg); };
  const act = async (id, action, msg) => { const o = await run(() => api('site/' + key + '/' + id + '/action', { method: 'POST', body: { action } })); if (o) { set(o, msg); return o; } };
  on(root, 'click', '[data-up]', (e, b) => act(b.dataset.up, 'up'));
  on(root, 'click', '[data-down]', (e, b) => act(b.dataset.down, 'down'));
  on(root, 'click', '[data-more]', (e, b) => {
    const a = d.data.find((x) => x.id === +b.dataset.more);
    const close = rowPanel(b, { title: a.title, intro: a.state === 'published' ? 'On the website since ' + day(a.published_at) + '.' : a.state === 'scheduled' ? 'Goes live on ' + dt(a.published_at) + '.' : 'Not on the website.', submit: 'Delete for good', danger: true, extra: html`<div class="row" style="margin-bottom:4px">${a.state === 'draft' ? html`<button type="button" class="btn primary" data-do="publish">Publish now</button>` : html`<button type="button" class="btn" data-do="unpublish">Take off the website</button>`}<button type="button" class="btn" data-do="duplicate">${icon('copy')} Make a copy</button></div><p class="muted small" style="margin-top:14px">Deleting removes the ${A.one} and its address for good.</p>`,
      onSubmit: () => api('site/' + key + '/' + a.id, { method: 'DELETE' }), onDone: (o) => set(o, 'Deleted'),
      setup: (f) => on(f, 'click', '[data-do]', async (ev, x) => { const k = x.dataset.do; const o = await act(a.id, k, { publish: 'Published', unpublish: 'Taken off the website', duplicate: 'Copied as a draft' }[k]); if (o && k === 'duplicate') go('#/' + key + '/' + o.id); }) });
    return close;
  });
  draw();
}

async function article(root, key, id) {
  const A = AREA[key], fresh = id === 'new', edit = can('website');
  const d = fresh ? { article: { title: '', slug: '', body: '', state: 'draft', author: state.me.name, category_id: null }, categories: (await api('site/' + key)).categories } : await api('site/' + key + '/' + id);
  let a = d.article, cover = a.cover ? { id: a.cover_id, url: a.cover } : null;
  const draftKey = key + '-' + id;
  crumbs([A.name, '#/' + key], [fresh ? A.add : a.title]);
  put(root, html`<form id="f" class="edit" novalidate><div class="page-head"><div><h1 tabindex="-1">${fresh ? A.add : 'Edit ' + A.one}</h1><p class="row" style="gap:10px" id="st"></p></div><div class="row" id="acts"></div></div><div id="kept"></div><div class="slot" id="slot"></div>
    <div class="split"><div class="stack"><div class="card"><div class="f full" data-field="title"><label for="ti">Title<span class="req"></span></label><input class="inp big" id="ti" name="title" maxlength="160" value="${a.title}" placeholder="What is it about?" ${fresh ? raw('autofocus') : ''}><div class="err" data-err="title"></div></div><div class="f full" style="margin-top:14px"><span class="lab">Text</span><div id="ed"></div><div class="err" data-err="body"></div></div></div></div>
    <div class="stack"><div class="card"><div class="card-head"><h2>Publish</h2></div>${fields([
      { name: 'category_id', label: A.cat, type: 'select', value: a.category_id, required: key === 'help', options: [{ value: '', label: key === 'help' ? 'Choose a topic' : 'None' }, ...d.categories.map((c) => ({ value: c.id, label: c.name }))] },
      { name: 'published_at', label: 'Date', type: 'datetime', value: local(a.published_at), hint: 'Empty = the moment you publish. A date in the future schedules it.' },
      ...(key === 'blog' ? [{ name: 'author', label: 'Author', value: a.author }, { name: 'featured', label: 'Feature at the top of the blog', type: 'switch', value: a.featured }] : [])], 'one')}</div>
      ${key === 'blog' ? html`<div class="card"><div class="card-head"><h2>Cover picture</h2></div><div id="cover"></div></div>` : ''}
      <div class="card"><div class="card-head"><h2>Summary and search engines</h2></div>${fields([{ name: 'excerpt', label: 'Summary', type: 'textarea', rows: 3, value: a.excerpt, hint: 'One or two sentences, shown in lists.' }, { name: 'slug', label: 'Address', value: a.slug, prefix: A.url + '/', hint: 'Old addresses keep working.' }, { name: 'seo_title', label: 'Title in Google', value: a.seo_title, optional: true }, { name: 'seo_description', label: 'Description in Google', type: 'textarea', rows: 3, value: a.seo_description, optional: true }], 'one')}<div class="serp" aria-label="How it looks in Google"><small></small><b></b><p></p></div></div>
      ${fresh || !edit ? '' : html`<button type="button" class="btn danger" id="del">${icon('trash')} Delete ${A.one}</button>`}</div></div><div class="edit-foot"><span class="form-msg" role="alert"></span></div></form>`);
  const form = $('#f', root);
  let typed = !fresh && !!a.slug, keep = null;
  const ed = editor($('#ed', root), { value: a.body || '', placeholder: 'Start writing. Paste from Word or Google Docs works too.', label: 'Text', onInput: () => { if (keep) keep.touch(); serp(); } });
  function serp() {
    const f = form.elements, box = $('.serp', root);
    const max = (s, n) => (s.length > n ? s.slice(0, n - 1).trimEnd() + '…' : s);
    $('small', box).textContent = location.host + A.url + '/' + (f.slug.value || slugify(f.title.value) || '…');
    $('b', box).textContent = max(f.seo_title.value || f.title.value || 'Title', 60) + ' — ' + state.product;
    $('p', box).textContent = max(f.seo_description.value || f.excerpt.value || ed.text() || 'The summary shows here.', 155);
  }
  const drawCover = () => {
    const box = $('#cover', root);
    if (!box) return;
    put(box, html`${cover ? html`<img class="cover" src="${cover.url}" alt="">` : html`<div class="cover none">${icon('image')}<span>No picture. The brand colours are used.</span></div>`}<div class="row" style="margin-top:12px"><button type="button" class="btn sm" data-pick>${cover ? 'Change' : 'Choose a picture'}</button>${cover ? html`<button type="button" class="btn sm ghost" data-off>Remove</button>` : ''}</div><div class="slot tight" style="margin-top:12px"></div>`);
    $('[data-pick]', box).onclick = () => pictures($('.slot', box), (m) => { cover = m; drawCover(); keep.touch(); }, 'Cover picture');
    if (cover) $('[data-off]', box).onclick = () => { cover = null; drawCover(); keep.touch(); };
  };
  const actions = () => {
    put($('#st', root), html`${tag(a.state)}${a.state === 'scheduled' ? html`<span>Goes live ${dt(a.published_at)}</span>` : ''}${a.updated_at ? html`<span>Saved ${ago(a.updated_at)}${a.updated_by ? ' by ' + a.updated_by : ''}</span>` : ''}${a.views ? html`<span>${plural(a.views, 'view')}</span>` : ''}`);
    const later = form.elements.published_at.value && new Date(form.elements.published_at.value) > new Date();
    put($('#acts', root), edit ? html`${a.id ? html`<a class="btn" href="${site(a.path, a.state !== 'published')}" target="_blank" rel="noopener">${icon('eye')} ${a.state === 'published' ? 'View' : 'Preview'}</a>` : ''}${a.state === 'draft' ? html`<button type="submit" class="btn" value="draft">Save draft</button><button type="submit" class="btn primary" value="published">${later ? 'Schedule' : 'Publish'}</button>` : html`<button type="submit" class="btn" value="draft">Take off the website</button><button type="submit" class="btn primary" value="published">${later ? 'Save schedule' : 'Save changes'}</button>`}` : '');
  };
  form.elements.title.addEventListener('input', () => { if (!typed) form.elements.slug.value = slugify(form.elements.title.value); });
  form.elements.slug.addEventListener('input', () => { typed = !!form.elements.slug.value; });
  form.elements.published_at.addEventListener('input', actions);
  form.addEventListener('input', serp);
  form.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input')) e.preventDefault(); });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = e.submitter, status = (btn && btn.value) || 'draft', f = form.elements, msg = $('.edit-foot .form-msg', form);
    $$('[data-err]', form).forEach((x) => { x.textContent = ''; }); $$('[aria-invalid]', form).forEach((x) => x.removeAttribute('aria-invalid')); msg.textContent = '';
    const was = btn.innerHTML; btn.disabled = true; put(btn, html`<span class="spin sm"></span> ${btn.textContent}`);
    const v = (n) => (f[n] ? f[n].value.trim() || null : null);
    const body = { title: v('title'), slug: v('slug'), excerpt: v('excerpt'), body: ed.html(), category_id: v('category_id') ? Number(v('category_id')) : null, cover_id: cover ? cover.id : null, author: v('author') || a.author || null, status, published_at: utc(v('published_at')), featured: f.featured ? f.featured.checked : false, seo_title: v('seo_title'), seo_description: v('seo_description') };
    try {
      const o = await api('site/' + key + (a.id ? '/' + a.id : ''), { method: a.id ? 'PUT' : 'POST', body });
      const before = a.state;
      keep.done();
      a = o.article;
      flash(a.state === before ? 'Saved' : a.state === 'published' ? 'Published' : a.state === 'scheduled' ? 'Scheduled for ' + dt(a.published_at) : fresh ? 'Draft saved' : 'Taken off the website');
      if (fresh) { go('#/' + key + '/' + a.id); return; }
      f.slug.value = a.slug; f.published_at.value = local(a.published_at); typed = true;
      crumbs([A.name, '#/' + key], [a.title]); actions(); serp();
    } catch (err) {
      btn.disabled = false; btn.innerHTML = was;
      let placed = false;
      for (const [k, m] of Object.entries(err.errors || {})) { const s = $('[data-err="' + k + '"]', form); if (s) { s.textContent = m[0]; placed = true; if (f[k] && f[k].setAttribute) f[k].setAttribute('aria-invalid', 'true'); } }
      const bad = $('[aria-invalid]', form);
      if (bad) bad.focus(); else if (err.errors && err.errors.body) ed.focus();
      msg.textContent = placed ? '' : err.message;
      if (placed) flash('Please check the marked fields.', true); else flash(err.message, true);
    }
  });
  keep = keeper(root, draftKey, form, ed, a.updated_at, (o) => { for (const el of form.elements) if (el.name && el.name in o) { if (el.type === 'checkbox') el.checked = o[el.name]; else el.value = o[el.name]; } ed.set(o.body); serp(); actions(); });
  const del = $('#del', root);
  if (del) del.onclick = () => { panel($('#slot', root), { title: 'Delete “' + a.title + '”', intro: 'It is removed from the website and can’t be brought back. To hide it for now, take it off the website instead.', submit: 'Delete for good', danger: true, onSubmit: () => api('site/' + key + '/' + a.id, { method: 'DELETE' }), onDone: () => { keep.done(); flash('Deleted'); go('#/' + key); } }); };
  drawCover(); actions(); serp();
}

async function categories(root, key) {
  const A = AREA[key], edit = can('website');
  let d = await api('site/' + key);
  crumbs([A.name, '#/' + key], [A.cats]);
  const list = (c) => [{ name: 'name', label: 'Name', value: c && c.name, required: true, half: true }, { name: 'description', label: 'Description', value: c && c.description, half: true, optional: true }];
  const set = (o, m) => { d = o; draw(); if (m) flash(m); };
  const draw = () => {
    put(root, html`${head(A.name, A.about, edit ? html`<button class="btn primary" id="add">${icon('plus')} Add ${A.cat.toLowerCase()}</button>` : '')}${tabs(key, 'cats')}<div class="slot" id="slot"></div><div class="card flush"><div id="tb"></div></div>`);
    table($('#tb', root), { rows: d.categories, per: 100, empty: { icon: 'tag', title: 'None yet' }, columns: [{ key: 'name', label: A.cat, render: (c) => html`<b>${c.name}</b><br><span class="muted small wrap">${c.description || ''}</span>` }, { key: 'articles_count', label: 'All', cls: 'num', render: (c) => n0(c.articles_count) }, { key: 'live_count', label: 'On the website', cls: 'num', render: (c) => n0(c.live_count) }, { key: 'x', label: '', render: (c) => (edit ? html`<div class="acts">${updown(c.id)}<button class="btn sm" data-edit="${c.id}">Edit</button><button class="btn sm danger" data-del="${c.id}">Delete</button></div>` : '') }] });
    if (edit) $('#add', root).onclick = () => panel($('#slot', root), { title: 'Add ' + A.cat.toLowerCase(), submit: 'Add', list: list(null), onSubmit: (v) => api('site/' + key + '/categories', { method: 'POST', body: v }), onDone: (o) => set(o, 'Added') });
  };
  const move = async (id, action) => { const o = await run(() => api('site/' + key + '/categories/' + id + '/action', { method: 'POST', body: { action } })); if (o) set(o); };
  on(root, 'click', '[data-up]', (e, b) => move(b.dataset.up, 'up'));
  on(root, 'click', '[data-down]', (e, b) => move(b.dataset.down, 'down'));
  on(root, 'click', '[data-edit]', (e, b) => { const c = d.categories.find((x) => x.id === +b.dataset.edit); rowPanel(b, { title: 'Edit ' + A.cat.toLowerCase(), list: list(c), onSubmit: (v) => api('site/' + key + '/categories/' + c.id, { method: 'PUT', body: v }), onDone: (o) => set(o, 'Saved') }); });
  on(root, 'click', '[data-del]', (e, b) => { const c = d.categories.find((x) => x.id === +b.dataset.del), others = d.categories.filter((x) => x.id !== c.id); rowPanel(b, { title: 'Delete “' + c.name + '”', intro: c.articles_count ? 'Its ' + plural(c.articles_count, A.one) + ' will move.' : 'It has no ' + A.one + 's.', danger: true, submit: 'Delete', list: c.articles_count ? [{ name: 'move_to', label: 'Move them to', type: 'select', required: true, half: true, value: others[0] && others[0].id, options: others.map((x) => ({ value: x.id, label: x.name })) }] : [], onSubmit: (v) => api('site/' + key + '/categories/' + c.id, { method: 'DELETE', body: { move_to: v.move_to ? Number(v.move_to) : null } }), onDone: (o) => set(o, 'Deleted') }); });
  draw();
}

async function library(root, key) {
  const A = AREA[key];
  crumbs([A.name, '#/' + key], ['Pictures']);
  put(root, html`${head(A.name, 'Every picture used on the website. Add one here or while you write.')}${tabs(key, 'pics')}<div class="slot" id="slot"></div><div class="card"><div class="row between"><p class="muted">Open the library to add, check or delete pictures. Choosing one copies its address.</p><button class="btn primary" id="open">${icon('image')} Open the library</button></div></div>`);
  const open = () => pictures($('#slot', root), async (m) => { try { await navigator.clipboard.writeText(m.url); flash('Address copied: ' + m.url); } catch (e) { flash(m.url); } open(); }, 'Pictures');
  $('#open', root).onclick = open;
  await open();
}

// ==== careers ===========================================================================================================

export function careers(root, id, tab) {
  if (id === 'new' || /^\d+$/.test(id || '')) return vacancy(root, id);
  if (id === 'applications') return tab ? application(root, tab) : applications(root);
  return vacancies(root);
}
const JOB = { open: ['live', 'Open'], closed: ['ended', 'Closed'], draft: ['draft', 'Draft'] };
const jobTag = (s) => tag(...JOB[s]);
const careerTabs = (now, n) => html`<nav class="tabs"><a href="#/careers" class="${now === 'jobs' ? 'on' : ''}">Positions</a>${can('applicants') ? html`<a href="#/careers/applications" class="${now === 'apps' ? 'on' : ''}">Applications ${n ? html`<span class="tag info">${n} new</span>` : ''}</a>` : ''}</nav>`;

async function vacancies(root) {
  const edit = can('website');
  let d = await api('site/careers');
  crumbs(['Website', '#/careers'], ['Careers']);
  const set = (o, m) => { d = o; draw(); if (m) flash(m); };
  const draw = () => {
    badge('careers', can('applicants') ? d.new : 0);
    const open = d.jobs.filter((j) => j.state === 'open').length;
    put(root, html`${head('Careers', 'Positions on the careers page. People apply on the website and land under Applications.', html`<a class="btn" href="/careers" target="_blank" rel="noopener">${icon('external')} View on the website</a>${edit ? html`<a class="btn primary" href="#/careers/new">${icon('plus')} New position</a>` : ''}`)}${careerTabs('jobs', d.new)}
      <div class="grid g4" style="margin-bottom:18px">${tile('certifications', 'Open positions', n0(open))}${tile('inbox', 'Applications', n0(d.jobs.reduce((s, j) => s + j.applications, 0)))}${tile('bell', 'New', n0(d.new), 'not looked at yet')}${tile('eye', 'Views', n0(d.jobs.reduce((s, j) => s + j.views, 0)))}</div><div class="slot" id="slot"></div><div class="card flush"><div id="tb"></div></div>`);
    table($('#tb', root), { rows: d.jobs, per: 100, href: (j) => '#/careers/' + j.id, empty: { icon: 'certifications', title: 'No positions yet' }, columns: [{ key: 'title', label: 'Position', render: (j) => html`<b class="wrap">${j.title}</b><br><span class="muted small wrap">${[j.location, j.department, j.type].filter(Boolean).join(' · ')}</span>` }, { key: 'state', label: 'State', render: (j) => jobTag(j.state) }, { key: 'closes_on', label: 'Closes', render: (j) => (j.closes_on ? day(j.closes_on) : 'No date') }, { key: 'applications', label: 'Applications', cls: 'num', render: (j) => html`${n0(j.applications)}${j.new ? html` <span class="tag info">${j.new} new</span>` : ''}` }, { key: 'views', label: 'Views', cls: 'num', render: (j) => n0(j.views) },
      { key: 'x', label: '', render: (j) => html`<div class="acts">${edit ? updown(j.id) : ''}<a class="btn sm" href="${j.path}${j.state === 'open' ? '' : '?preview=1'}" target="_blank" rel="noopener">${j.state === 'open' ? 'View' : 'Preview'}</a>${edit ? html`<a class="btn sm" href="#/careers/${j.id}">Edit</a><button class="btn sm ghost" data-more="${j.id}">More</button>` : ''}</div>` }] });
  };
  const act = async (id, action, msg) => { const o = await run(() => api('site/careers/' + id + '/action', { method: 'POST', body: { action } })); if (o) { set(o, msg); return o; } };
  on(root, 'click', '[data-up]', (e, b) => act(b.dataset.up, 'up'));
  on(root, 'click', '[data-down]', (e, b) => act(b.dataset.down, 'down'));
  on(root, 'click', '[data-more]', (e, b) => {
    const j = d.jobs.find((x) => x.id === +b.dataset.more);
    rowPanel(b, { title: j.title, submit: 'Delete for good', danger: true, extra: html`<div class="row">${j.state === 'open' ? html`<button type="button" class="btn" data-do="close">Close the position</button>` : html`<button type="button" class="btn primary" data-do="open">Open the position</button>`}<button type="button" class="btn" data-do="duplicate">${icon('copy')} Make a copy</button></div><p class="muted small" style="margin-top:14px">Deleting removes the position from the website. Applications already received stay.</p>`,
      onSubmit: () => api('site/careers/' + j.id, { method: 'DELETE' }), onDone: (o) => set(o, 'Deleted'), setup: (f) => on(f, 'click', '[data-do]', async (ev, x) => { const k = x.dataset.do, o = await act(j.id, k, { open: 'Opened', close: 'Closed', duplicate: 'Copied as a draft' }[k]); if (o && k === 'duplicate') go('#/careers/' + o.id); }) });
  });
  draw();
}

async function vacancy(root, id) {
  const fresh = id === 'new', edit = can('website');
  const d = fresh ? { job: { title: '', state: 'draft', status: 'draft', type: 'Full-time', location: '' }, types: (await api('site/careers')).types } : await api('site/careers/' + id);
  let j = d.job;
  crumbs(['Careers', '#/careers'], [fresh ? 'New position' : j.title]);
  put(root, html`<form id="f" class="edit" novalidate><div class="page-head"><div><h1 tabindex="-1">${fresh ? 'New position' : 'Edit position'}</h1><p class="row" style="gap:10px" id="st"></p></div><div class="row" id="acts"></div></div><div id="kept"></div><div class="slot" id="slot"></div>
    <div class="split"><div class="stack"><div class="card"><div class="f full"><label for="ti">Title</label><input class="inp big" id="ti" name="title" maxlength="160" value="${j.title}" placeholder="e.g. Customer Success Manager" ${fresh ? raw('autofocus') : ''}><div class="err" data-err="title"></div></div><div class="f full" style="margin-top:14px"><span class="lab">Description</span><div id="ed"></div><div class="err" data-err="body"></div></div></div></div>
    <div class="stack"><div class="card"><div class="card-head"><h2>Details</h2></div>${fields([{ name: 'location', label: 'Where', value: j.location, placeholder: 'e.g. Johannesburg, or Remote' }, { name: 'department', label: 'Team', value: j.department }, { name: 'type', label: 'Kind', type: 'select', value: j.type, options: [{ value: '', label: 'Not shown' }, ...d.types] }, { name: 'pay', label: 'Pay', value: j.pay, optional: true, placeholder: 'e.g. R35 000 to R45 000 a month' }, { name: 'closes_on', label: 'Apply by', type: 'date', value: j.closes_on || '', hint: 'The position closes by itself after this day.', optional: true }, { name: 'summary', label: 'Summary', type: 'textarea', rows: 3, value: j.summary, hint: 'Shown in Google and when the link is shared.' }, { name: 'slug', label: 'Address', value: j.slug, prefix: '/careers/' }], 'one')}</div>${fresh || !edit ? '' : html`<button type="button" class="btn danger" id="del">${icon('trash')} Delete position</button>`}</div></div><div class="edit-foot"><span class="form-msg" role="alert"></span></div></form>`);
  const form = $('#f', root);
  let keep = null, typed = !fresh;
  const ed = editor($('#ed', root), { value: j.body || '', placeholder: 'What will they do, and who are you looking for?', label: 'Description', onInput: () => keep && keep.touch() });
  const actions = () => {
    put($('#st', root), html`${jobTag(j.state)}${j.updated_at ? html`<span>Saved ${ago(j.updated_at)}</span>` : ''}${j.applications ? html`<a href="#/careers/applications">${plural(j.applications, 'application')}</a>` : ''}`);
    put($('#acts', root), edit ? html`${j.id ? html`<a class="btn" href="${site(j.path, j.state !== 'open')}" target="_blank" rel="noopener">${icon('eye')} ${j.state === 'open' ? 'View' : 'Preview'}</a>` : ''}${j.state === 'open' ? html`<button type="submit" class="btn" value="closed">Close position</button><button type="submit" class="btn primary" value="open">Save changes</button>` : html`<button type="submit" class="btn" value="${j.status === 'closed' || j.state === 'closed' ? 'closed' : 'draft'}">${j.state === 'closed' ? 'Save' : 'Save draft'}</button><button type="submit" class="btn primary" value="open">Open position</button>`}` : '');
  };
  form.elements.title.addEventListener('input', () => { if (!typed) form.elements.slug.value = slugify(form.elements.title.value); });
  form.elements.slug.addEventListener('input', () => { typed = !!form.elements.slug.value; });
  form.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input')) e.preventDefault(); });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = e.submitter, f = form.elements, v = (n) => f[n].value.trim() || null;
    $$('[data-err]', form).forEach((x) => { x.textContent = ''; }); $$('[aria-invalid]', form).forEach((x) => x.removeAttribute('aria-invalid'));
    const was = btn.innerHTML; btn.disabled = true; put(btn, html`<span class="spin sm"></span> ${btn.textContent}`);
    try {
      const o = await api('site/careers' + (j.id ? '/' + j.id : ''), { method: j.id ? 'PUT' : 'POST', body: { title: v('title'), slug: v('slug'), location: v('location'), department: v('department'), type: v('type'), pay: v('pay'), closes_on: v('closes_on'), summary: v('summary'), body: ed.html(), status: btn.value || 'draft' } });
      const before = j.state;
      keep.done(); j = o.job;
      flash(before === j.state ? 'Saved' : j.state === 'open' ? 'The position is open' : j.state === 'closed' ? 'The position is closed' : 'Saved');
      if (fresh) { go('#/careers/' + j.id); return; }
      f.slug.value = j.slug; crumbs(['Careers', '#/careers'], [j.title]); actions();
    } catch (err) {
      btn.disabled = false; btn.innerHTML = was;
      for (const [k, m] of Object.entries(err.errors || {})) { const s = $('[data-err="' + k + '"]', form); if (s) s.textContent = m[0]; if (f[k] && f[k].setAttribute) f[k].setAttribute('aria-invalid', 'true'); }
      const bad = $('[aria-invalid]', form); if (bad) bad.focus();
      flash(err.message, true);
    }
  });
  keep = keeper(root, 'careers-' + id, form, ed, j.updated_at, (o) => { for (const el of form.elements) if (el.name && el.name in o) el.value = o[el.name]; ed.set(o.body); });
  const del = $('#del', root);
  if (del) del.onclick = () => panel($('#slot', root), { title: 'Delete “' + j.title + '”', intro: 'It is removed from the website. Applications already received stay.', submit: 'Delete for good', danger: true, onSubmit: () => api('site/careers/' + j.id, { method: 'DELETE' }), onDone: () => { keep.done(); flash('Deleted'); go('#/careers'); } });
  actions();
}

const STAGE = { new: 'info', shortlist: 'brand', interview: 'warn', offer: 'warn', hired: 'ok', declined: '' };
const stageTag = (s, words) => html`<span class="tag ${STAGE[s] || ''}">${words[s]}</span>`;

async function applications(root) {
  const d = await api('site/applications');
  const fresh = d.data.filter((a) => a.stage === 'new').length;
  crumbs(['Careers', '#/careers'], ['Applications']);
  badge('careers', fresh);
  put(root, html`${head('Careers', 'People who applied on the website. Their information is deleted by itself 12 months after the last change, unless they were hired.')}${careerTabs('apps', fresh)}<div class="bar-row"><div class="q">${icon('search')}<input class="inp" id="q" placeholder="Name or email" aria-label="Search applications"></div><select class="inp" id="jb" aria-label="Position"><option value="">All positions</option>${[...new Set(d.data.map((a) => a.job_title))].map((t) => html`<option>${t}</option>`)}</select><select class="inp" id="sg" aria-label="Stage"><option value="">All stages</option>${Object.entries(d.stages).map(([k, l]) => html`<option value="${k}">${l}</option>`)}</select></div><div class="card flush"><div id="tb"></div></div>`);
  const list = () => {
    const q = $('#q', root).value.trim().toLowerCase(), jb = $('#jb', root).value, sg = $('#sg', root).value;
    table($('#tb', root), { rows: d.data.filter((a) => (!q || (a.name + ' ' + a.email).toLowerCase().includes(q)) && (!jb || a.job_title === jb) && (!sg || a.stage === sg)), csv: 'applications', href: (a) => '#/careers/applications/' + a.id, empty: { icon: 'inbox', title: d.data.length ? 'Nothing matches' : 'No applications yet' }, columns: [{ key: 'name', label: 'Person', sortable: true, render: (a) => html`<div class="cell"><span class="avatar light">${initials(a.name)}</span><div><b>${a.name}</b><span class="muted small">${a.email}</span></div></div>` }, { key: 'job_title', label: 'Position', sortable: true }, { key: 'stage', label: 'Stage', sortable: true, render: (a) => stageTag(a.stage, d.stages) }, { key: 'phone', label: 'Phone', render: (a) => a.phone || '—' }, { key: 'at', label: 'Received', sortable: true, csv: (a) => iso(a.at), render: (a) => day(a.at) }] });
  };
  for (const i of ['q', 'jb', 'sg']) $('#' + i, root).oninput = list;
  list();
}

async function application(root, id) {
  let d = await api('site/applications/' + id);
  const set = (o, m) => { d = o; draw(); if (m) flash(m); };
  const send = (body) => api('site/applications/' + id, { method: 'PUT', body });
  const draw = () => {
    const a = d.application;
    crumbs(['Careers', '#/careers'], ['Applications', '#/careers/applications'], [a.name]);
    put(root, html`<div class="page-head"><div class="cell"><span class="avatar" style="width:54px;height:54px;font-size:18px">${initials(a.name)}</span><div><h1 tabindex="-1">${a.name}</h1><p class="row" style="gap:10px">${stageTag(a.stage, d.stages)}<span>${a.job_title} · ${ago(a.at)}</span></p></div></div><div class="row">${a.cv ? html`<a class="btn" href="/platform/api/site/applications/${a.id}/cv">${icon('download')} CV</a>` : ''}<button class="btn primary" id="mail">${icon('mail')} Email</button></div></div><div class="slot" id="slot"></div>
      <div class="seg" role="group" aria-label="Stage" style="margin-bottom:18px">${Object.entries(d.stages).map(([k, l]) => html`<button type="button" data-stage="${k}" class="${k === a.stage ? 'on' : ''}" aria-pressed="${k === a.stage ? 'true' : 'false'}">${l}</button>`)}</div>
      <div class="split"><div class="stack">${a.message ? html`<div class="card"><div class="card-head"><h2>Why they applied</h2></div><p class="pre">${a.message}</p></div>` : ''}<div class="card"><div class="card-head"><h2>History</h2></div><form id="nf" style="margin-bottom:22px">${fields([{ name: 'note', label: 'Note', type: 'textarea', rows: 3, required: true }], 'one')}<div class="form-foot" style="margin-top:12px"><button type="submit" class="btn primary">Add note</button><span class="form-msg"></span></div></form><div class="timeline">${d.notes.map((n) => html`<div class="${n.kind === 'system' ? '' : 'brand'}"><b class="pre">${n.body}</b><small>${n.kind === 'email' ? 'Email sent · ' : ''}${n.by} · ${dt(n.at)}</small></div>`)}<div><b>Applied on the website</b><small>${dt(a.at)}</small></div></div></div></div>
      <div class="stack"><div class="card"><div class="card-head"><h2>Details</h2></div><dl class="kv"><dt>Position</dt><dd>${a.job_title}</dd><dt>Email</dt><dd><a href="mailto:${a.email}">${a.email}</a></dd><dt>Phone</dt><dd>${a.phone ? html`<a href="tel:${a.phone}">${a.phone}</a>` : '—'}</dd>${a.link ? html`<dt>Link</dt><dd><a href="${a.link}" target="_blank" rel="noopener noreferrer nofollow">${a.link}</a></dd>` : ''}<dt>CV</dt><dd>${a.cv || '—'}</dd><dt>Kept until</dt><dd>${a.kept_until ? day(a.kept_until) : 'Hired: kept'}</dd></dl></div><button class="btn danger" id="del">${icon('trash')} Delete application</button></div></div>`);
    bind($('#nf', root), (v) => send(v), (o) => set(o));
    $('#mail', root).onclick = () => panel($('#slot', root), { title: 'Email ' + a.name, intro: 'Sent to ' + a.email + ' in our brand. It is added to the history.', submit: 'Send', list: [{ name: 'subject', label: 'Subject', value: 'Your application: ' + a.job_title, required: true }, { name: 'email', label: 'Message', type: 'textarea', rows: 7, required: true }], onSubmit: send, onDone: (o) => set(o, 'Email sent') });
    $('#del', root).onclick = () => panel($('#slot', root), { title: 'Delete this application', intro: 'The details, the CV and the notes are removed for good.', submit: 'Delete for good', danger: true, onSubmit: () => api('site/applications/' + id, { method: 'DELETE' }), onDone: () => { flash('Deleted'); go('#/careers/applications'); } });
  };
  on(root, 'click', '[data-stage]', async (e, b) => { if (b.dataset.stage === d.application.stage) return; const o = await run(() => send({ stage: b.dataset.stage })); if (o) set(o, 'Moved to ' + d.stages[b.dataset.stage]); });
  draw();
}

// ==== status page =========================================================================================================

export async function status(root) {
  const edit = can('website');
  let d = await api('site/status');
  crumbs(['Website', '#/status'], ['Status page']);
  const set = (o, m) => { d = o; draw(); if (m) flash(m); };
  const level = (s) => html`<span class="lv ${s}">${d.levels[s]}</span>`;
  const names = (ids) => d.components.filter((c) => ids.includes(c.id)).map((c) => c.name).join(', ');
  const levels = Object.entries(d.levels).map(([value, label]) => ({ value, label }));
  const steps = (kind, only) => Object.entries(d.steps[kind]).filter(([k]) => !only || only.includes(k)).map(([value, label]) => ({ value, label }));
  const parts = (v) => ({ name: 'components', label: 'What it affects', type: 'chips', value: v || [], options: d.components.map((c) => ({ value: c.id, label: c.name })) });
  const dates = (v, kind) => ({ ...v, components: (v.components || []).map(Number), ...(kind === 'maintenance' ? { starts_at: utc(v.starts_at), ends_at: utc(v.ends_at) } : 'starts_at' in v ? { starts_at: utc(v.starts_at) } : {}) });
  const add = (kind) => panel($('#slot', root), kind === 'incident'
    ? { title: 'Report an incident', intro: 'Shows on the status page at once.', submit: 'Publish', list: [{ name: 'title', label: 'What is happening?', required: true, placeholder: 'e.g. Slow sign-in' }, { name: 'impact', label: 'Impact', type: 'select', value: 'minor', options: Object.entries(d.impacts).map(([value, label]) => ({ value, label })), half: true }, { name: 'status', label: 'Where are we?', type: 'select', value: 'investigating', options: steps('incident', ['investigating', 'identified', 'monitoring']), half: true }, parts(), { name: 'level', label: 'Mark them as', type: 'select', value: 'degraded', options: levels.filter((l) => l.value !== 'operational'), half: true }, { name: 'body', label: 'First update', type: 'textarea', rows: 4, required: true, placeholder: 'What people notice, and what we are doing about it.' }], onSubmit: (v) => api('site/status/incidents', { method: 'POST', body: { kind, ...dates(v, kind) } }), onDone: (o) => set(o, 'Published') }
    : { title: 'Plan maintenance', intro: 'Agencies see it on the status page beforehand.', submit: 'Publish', list: [{ name: 'title', label: 'What will we do?', required: true, placeholder: 'e.g. Database upgrade' }, { name: 'starts_at', label: 'Starts', type: 'datetime', required: true, half: true }, { name: 'ends_at', label: 'Ends', type: 'datetime', half: true, optional: true }, parts(), { name: 'body', label: 'What to expect', type: 'textarea', rows: 4, required: true }], onSubmit: (v) => api('site/status/incidents', { method: 'POST', body: { kind, status: 'scheduled', ...dates(v, kind) } }), onDone: (o) => set(o, 'Published') });
  const card = (i) => html`<article class="card inc ${i.resolved_at ? 'done' : i.kind === 'maintenance' ? 'maintenance' : i.impact}" data-inc="${i.id}"><div class="card-head"><div><h3>${i.title}</h3><p>${i.kind === 'maintenance' ? 'Maintenance · ' + dt(i.starts_at) + (i.ends_at ? ' to ' + dt(i.ends_at) : '') : i.impact_label + ' incident · ' + dt(i.starts_at)}${i.resolved_at ? ' · closed ' + dt(i.resolved_at) : ''}${i.components.length ? html` · ${names(i.components)}` : ''}</p></div><div class="row"><span class="tag ${i.resolved_at ? 'ok' : i.kind === 'maintenance' ? 'info' : 'warn'}">${i.status_label}</span>${edit ? html`${i.resolved_at ? '' : html`<button class="btn sm primary" data-post>Post update</button>`}<button class="btn sm" data-chg>Edit</button><button class="btn sm danger" data-rm>Delete</button>` : ''}</div></div><div class="slot"></div><div class="timeline">${i.updates.map((u) => html`<div class="brand"><b>${u.label}</b><span class="pre" style="display:block">${u.body}</span><small>${u.by ? u.by + ' · ' : ''}${dt(u.at)}${edit ? html` · <button type="button" class="link" data-fix="${u.id}">Edit</button>${i.updates.length > 1 ? html` · <button type="button" class="link" data-cut="${u.id}">Delete</button>` : ''}` : ''}</small></div>`)}</div></article>`;
  const draw = () => {
    const open = d.incidents.filter((i) => !i.resolved_at), past = d.incidents.filter((i) => i.resolved_at), bad = d.components.filter((c) => c.status !== 'operational').length;
    put(root, html`${head('Status page', 'Tells agencies how the platform is doing. You decide what it shows.', html`<a class="btn" href="/status" target="_blank" rel="noopener">${icon('external')} View on the website</a>${edit ? html`<button class="btn" id="mnt">${icon('calendar')} Plan maintenance</button><button class="btn primary" id="inc">${icon('alert')} Report an incident</button>` : ''}`)}<div class="slot" id="slot"></div>
      <div class="card flush" style="margin-bottom:18px"><div class="card-head" style="padding:20px 22px 0"><div><h2>Parts of the platform</h2><p>${bad ? plural(bad, 'part') + ' not fully working' : 'Everything is operational'}</p></div>${edit ? html`<button class="btn sm" id="addc">${icon('plus')} Add part</button>` : ''}</div><div id="tb"></div></div>
      <h2 style="margin:8px 0 12px">Now and planned</h2>${open.length ? html`<div class="stack">${open.map(card)}</div>` : html`<div class="card empty">${icon('check-circle')}<b>Nothing going on</b>No open incidents and no planned maintenance.</div>`}
      ${past.length ? html`<h2 style="margin:26px 0 12px">Earlier</h2><div class="stack">${past.map(card)}</div>` : ''}`);
    table($('#tb', root), { rows: d.components, per: 100, empty: { icon: 'meter', title: 'No parts yet' }, columns: [{ key: 'name', label: 'Part', render: (c) => html`<b>${c.name}</b><br><span class="muted small wrap">${c.description || ''}</span>` }, { key: 'status', label: 'State', render: (c) => (edit ? html`<select class="inp lv-pick ${c.status}" data-level="${c.id}" aria-label="State of ${c.name}">${levels.map((l) => html`<option value="${l.value}" ${l.value === c.status ? raw('selected') : ''}>${l.label}</option>`)}</select>` : level(c.status)) }, { key: 'x', label: '', render: (c) => (edit ? html`<div class="acts">${updown(c.id)}<button class="btn sm" data-ce="${c.id}">Edit</button><button class="btn sm danger" data-cd="${c.id}">Delete</button></div>` : '') }] });
    if (edit) {
      $('#inc', root).onclick = () => add('incident'); $('#mnt', root).onclick = () => add('maintenance');
      $('#addc', root).onclick = () => panel($('#slot', root), { title: 'Add a part', submit: 'Add', list: [{ name: 'name', label: 'Name', required: true, half: true }, { name: 'description', label: 'Description', optional: true, half: true }], onSubmit: (v) => api('site/status/components', { method: 'POST', body: v }), onDone: (o) => set(o, 'Added') });
    }
  };
  on(root, 'change', '[data-level]', async (e, s) => { const o = await run(() => api('site/status/components/' + s.dataset.level, { method: 'PUT', body: { status: s.value } })); if (o) set(o, 'Saved'); else draw(); });
  const move = async (id, action) => { const o = await run(() => api('site/status/components/' + id + '/action', { method: 'POST', body: { action } })); if (o) set(o); };
  on(root, 'click', '[data-up]', (e, b) => move(b.dataset.up, 'up'));
  on(root, 'click', '[data-down]', (e, b) => move(b.dataset.down, 'down'));
  on(root, 'click', '[data-ce]', (e, b) => { const c = d.components.find((x) => x.id === +b.dataset.ce); rowPanel(b, { title: c.name, list: [{ name: 'name', label: 'Name', value: c.name, required: true, half: true }, { name: 'description', label: 'Description', value: c.description, optional: true, half: true }], onSubmit: (v) => api('site/status/components/' + c.id, { method: 'PUT', body: v }), onDone: (o) => set(o, 'Saved') }); });
  on(root, 'click', '[data-cd]', (e, b) => { const c = d.components.find((x) => x.id === +b.dataset.cd); rowPanel(b, { title: 'Delete “' + c.name + '”', intro: 'It disappears from the status page.', danger: true, submit: 'Delete', onSubmit: () => api('site/status/components/' + c.id, { method: 'DELETE' }), onDone: (o) => set(o, 'Deleted') }); });
  const of = (b) => { const el = b.closest('[data-inc]'); return [d.incidents.find((i) => i.id === +el.dataset.inc), $('.slot', el)]; };
  on(root, 'click', '[data-post]', (e, b) => { const [i, slot] = of(b), keys = Object.keys(d.steps[i.kind]), next = keys[Math.min(keys.length - 1, keys.indexOf(i.status) + 1)]; panel(slot, { title: 'Post an update', intro: 'Closing it puts the parts it affects back to operational.', submit: 'Publish', list: [{ name: 'status', label: 'Where are we?', type: 'select', value: next, options: steps(i.kind), half: true }, ...(i.components.length ? [{ name: 'level', label: 'Mark the parts as', type: 'select', value: '', options: [{ value: '', label: 'Leave as they are' }, ...levels], half: true }] : []), { name: 'body', label: 'What is new?', type: 'textarea', rows: 4, required: true }], onSubmit: (v) => api('site/status/incidents/' + i.id + '/updates', { method: 'POST', body: v }), onDone: (o) => set(o, 'Published') }); });
  on(root, 'click', '[data-chg]', (e, b) => { const [i, slot] = of(b); panel(slot, { title: 'Edit', list: [{ name: 'title', label: 'Title', value: i.title, required: true }, ...(i.kind === 'incident' ? [{ name: 'impact', label: 'Impact', type: 'select', value: i.impact, options: Object.entries(d.impacts).map(([value, label]) => ({ value, label })), half: true }, { name: 'starts_at', label: 'Started', type: 'datetime', value: local(i.starts_at), half: true }] : [{ name: 'starts_at', label: 'Starts', type: 'datetime', value: local(i.starts_at), required: true, half: true }, { name: 'ends_at', label: 'Ends', type: 'datetime', value: local(i.ends_at), half: true }]), parts(i.components)], onSubmit: (v) => api('site/status/incidents/' + i.id, { method: 'PUT', body: dates(v, i.kind) }), onDone: (o) => set(o, 'Saved') }); });
  on(root, 'click', '[data-rm]', (e, b) => { const [i, slot] = of(b); panel(slot, { title: 'Delete “' + i.title + '”', intro: 'It and its updates disappear from the status page for good.', danger: true, submit: 'Delete', onSubmit: () => api('site/status/incidents/' + i.id, { method: 'DELETE' }), onDone: (o) => set(o, 'Deleted') }); });
  on(root, 'click', '[data-fix]', (e, b) => { const [i, slot] = of(b), u = i.updates.find((x) => x.id === +b.dataset.fix); panel(slot, { title: 'Edit this update', list: [{ name: 'body', label: u.label, type: 'textarea', rows: 4, value: u.body, required: true }], onSubmit: (v) => api('site/status/incidents/' + i.id + '/updates/' + u.id, { method: 'PUT', body: v }), onDone: (o) => set(o, 'Saved') }); });
  on(root, 'click', '[data-cut]', (e, b) => { const [i, slot] = of(b); panel(slot, { title: 'Delete this update', danger: true, submit: 'Delete', onSubmit: () => api('site/status/incidents/' + i.id + '/updates/' + b.dataset.cut, { method: 'DELETE' }), onDone: (o) => set(o, 'Deleted') }); });
  draw();
}
