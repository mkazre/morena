// The text editor for posts, help articles and vacancies, and the picture library. Everything happens in the page;
// what is written is cleaned again on the server before it is shown to anyone.
import { $, $$, api, flash, html, icon, on, put, raw, run, size } from './core.js?v=3';

/** Pictures are made smaller before they are sent (phones take 5 MB photos; a page needs far less). */
async function shrink(file, max = 1800) {
  if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return file;
  try {
    const img = await createImageBitmap(file);
    const k = Math.min(1, max / Math.max(img.width, img.height));
    if (k === 1 && file.size < 500000) return file;
    const c = document.createElement('canvas');
    c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
    const blob = await new Promise((r) => c.toBlob(r, 'image/webp', 0.86));
    if (!blob || blob.type !== 'image/webp' || blob.size > file.size) return file;
    return new File([blob], file.name.replace(/\.\w+$/, '') + '.webp', { type: 'image/webp' });
  } catch (e) { return file; }
}

export async function upload(file, alt) {
  const body = new FormData();
  body.append('file', await shrink(file));
  if (alt) body.append('alt', alt);
  return api('site/media', { method: 'POST', body });
}

/** Choose a picture from the library or add one; opens in the slot. */
export async function pictures(slot, pick, title = 'Choose a picture') {
  const d = await run(() => api('site/media'));
  if (!d) return;
  let list = d.data, gone = null, note = '';
  const close = () => { put(slot, ''); };
  const draw = () => {
    put(slot, html`<section class="panel" aria-label="${title}"><header><div><h2>${title}</h2><p>Add a picture, or use one you added before.</p></div><button type="button" class="icon-btn" data-x aria-label="Close">${icon('x')}</button></header>
      <div class="row" style="margin-bottom:14px"><label class="btn primary">${icon('upload')} Add a picture<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden data-add></label><input class="inp" data-alt placeholder="What does it show? (for people who can’t see it)" aria-label="Description" style="flex:1;min-width:min(100%,240px);width:auto"></div>
      ${note ? html`<p class="callout bad" role="alert" style="margin-bottom:14px">${note}</p>` : ''}
      ${list.length ? html`<div class="pics">${list.map((m) => html`<figure><button type="button" data-use="${m.id}" title="Use ${m.alt || m.name}"><img src="${m.url}" alt="${m.alt || m.name}" loading="lazy"></button><figcaption><span>${m.width} × ${m.height} · ${size(m.size)}</span>${gone === m.id ? html`<span class="row" style="gap:6px"><button type="button" class="btn sm danger" data-sure="${m.id}">Delete</button><button type="button" class="btn sm ghost" data-keep>Keep</button></span>` : html`<button type="button" class="icon-btn" data-del="${m.id}" aria-label="Delete picture">${icon('trash')}</button>`}</figcaption></figure>`)}</div>` : html`<div class="empty">${icon('image')}<b>No pictures yet</b>Add the first one.</div>`}</section>`);
  };
  slot.onclick = async (e) => {
    const t = (s) => e.target.closest(s);
    if (t('[data-x]')) return close();
    if (t('[data-use]')) { const m = list.find((x) => x.id === +t('[data-use]').dataset.use); close(); pick(m); return; }
    if (t('[data-del]')) { gone = +t('[data-del]').dataset.del; note = ''; draw(); }
    if (t('[data-keep]')) { gone = null; draw(); }
    if (t('[data-sure]')) { try { list = (await api('site/media/' + t('[data-sure]').dataset.sure, { method: 'DELETE' })).data; note = ''; } catch (err) { note = err.message; } gone = null; draw(); }
  };
  slot.onchange = async (e) => {
    if (!e.target.matches('[data-add]') || !e.target.files[0]) return;
    const file = e.target.files[0], alt = $('[data-alt]', slot).value.trim();
    put(e.target.parentNode, html`<span class="spin sm"></span> Adding…`);
    try { const m = await upload(file, alt); close(); pick(m); } catch (err) { note = (err.errors.file && err.errors.file[0]) || err.message; draw(); }
  };
  slot.onkeydown = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
  draw();
  slot.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

// ---- pasted text: keep the structure, drop the looks ------------------------------------------------------------
const KEEP = { P: 1, H2: 1, H3: 1, H4: 1, STRONG: 1, EM: 1, U: 1, S: 1, UL: 1, OL: 1, LI: 1, BLOCKQUOTE: 1, A: 1, BR: 1, TABLE: 1, THEAD: 1, TBODY: 1, TR: 1, TH: 1, TD: 1, CODE: 1, PRE: 1, HR: 1 };
const AS = { B: 'STRONG', I: 'EM', H1: 'H2', H5: 'H4', H6: 'H4', DIV: 'P', DEL: 'S', STRIKE: 'S' };
function tidy(text) {
  const doc = new DOMParser().parseFromString(text, 'text/html');
  const walk = (n) => [...n.childNodes].map((c) => {
    if (c.nodeType === 3) return c.nodeValue.replace(/[&<>]/g, (x) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[x]));
    if (c.nodeType !== 1 || /^(SCRIPT|STYLE|META|LINK|TITLE|HEAD|SVG|IFRAME|OBJECT|BUTTON|INPUT)$/i.test(c.nodeName)) return '';
    const tag = AS[c.nodeName] || c.nodeName, inner = walk(c);
    if (!KEEP[tag]) return inner;
    if (tag === 'BR' || tag === 'HR') return '<' + tag.toLowerCase() + '>';
    if (tag === 'P' && /<(p|h\d|ul|ol|table|blockquote)\b/.test(inner)) return inner;
    if (tag === 'A') { const h = c.getAttribute('href') || ''; return /^(https?:|mailto:|tel:|\/)/i.test(h) ? '<a href="' + h.replace(/"/g, '&quot;') + '">' + inner + '</a>' : inner; }
    return inner.trim() || tag === 'TD' ? '<' + tag.toLowerCase() + '>' + inner + '</' + tag.toLowerCase() + '>' : '';
  }).join('');
  return walk(doc.body);
}

const TOOLS = [['bold', html`<b>B</b>`, 'Bold (Ctrl+B)'], ['italic', html`<i>I</i>`, 'Italic (Ctrl+I)'], ['underline', html`<u>U</u>`, 'Underline (Ctrl+U)'], ['|'],
  ['insertUnorderedList', raw('<svg viewBox="0 0 20 20"><path d="M8 5h9M8 10h9M8 15h9"/><circle cx="3.5" cy="5" r="1.2"/><circle cx="3.5" cy="10" r="1.2"/><circle cx="3.5" cy="15" r="1.2"/></svg>'), 'Bullet list'],
  ['insertOrderedList', raw('<svg viewBox="0 0 20 20"><path d="M8 5h9M8 10h9M8 15h9"/><text x="1" y="7.5">1</text><text x="1" y="17.5">2</text></svg>'), 'Numbered list'],
  ['quote', html`<b>“</b>`, 'Quote'], ['|'], ['link', icon('link'), 'Link (Ctrl+K)'], ['picture', icon('image'), 'Picture'], ['video', icon('video'), 'Video'],
  ['insertHorizontalRule', html`<b>—</b>`, 'Line'], ['|'], ['undo', html`<b>↶</b>`, 'Undo (Ctrl+Z)'], ['redo', html`<b>↷</b>`, 'Redo (Ctrl+Y)'], ['clear', html`<b>T<sub>×</sub></b>`, 'Remove formatting'], ['source', html`<b>&lt;/&gt;</b>`, 'HTML']];

/** editor(element, {value, placeholder, onInput}) → {html(), set(html), words()} */
export function editor(el, { value = '', placeholder = 'Write here…', label = 'Text', onInput = () => {} } = {}) {
  put(el, html`<div class="ed"><div class="ed-bar" role="toolbar" aria-label="Formatting"><select class="inp" data-block aria-label="Paragraph style"><option value="p">Text</option><option value="h2">Heading</option><option value="h3">Small heading</option></select>${TOOLS.map(([k, l, t]) => (k === '|' ? html`<span class="ed-sep"></span>` : html`<button type="button" data-tool="${k}" title="${t}" aria-label="${t}">${l}</button>`))}</div>
    <div class="ed-ask hide"></div><div class="slot tight" data-pics></div><div class="ed-text prose" contenteditable="true" role="textbox" aria-multiline="true" aria-label="${label}" data-ph="${placeholder}"></div><textarea class="inp ed-src hide" aria-label="HTML" spellcheck="false"></textarea><div class="ed-foot"><span data-count></span></div></div>`);
  const box = $('.ed-text', el), src = $('.ed-src', el), ask = $('.ed-ask', el), slot = $('[data-pics]', el), block = $('[data-block]', el);
  let range = null, showing = false, ready = false;
  const cmd = (c, v) => document.execCommand(c, false, v);
  const inside = (n) => n && (n === box || box.contains(n));
  const keep = () => { const s = getSelection(); if (s.rangeCount && inside(s.anchorNode)) range = s.getRangeAt(0).cloneRange(); };
  const back = () => { box.focus(); if (range && inside(range.startContainer)) { const s = getSelection(); s.removeAllRanges(); s.addRange(range); } else { const r = document.createRange(); r.selectNodeContents(box); r.collapse(false); const s = getSelection(); s.removeAllRanges(); s.addRange(r); } };
  const up = (tag) => { let n = getSelection().anchorNode; while (n && n !== box) { if (n.nodeName === tag) return n; n = n.parentNode; } return null; };
  const out = () => (showing ? src.value : box.innerHTML).trim();
  const words = () => (out().replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').trim().match(/\S+/g) || []).length;
  const changed = () => { const n = words(); $('[data-count]', el).textContent = n + (n === 1 ? ' word' : ' words') + (n ? ' · ' + Math.max(1, Math.ceil(n / 200)) + ' min read' : ''); box.classList.toggle('none', !box.textContent.trim() && !box.querySelector('img,iframe,hr')); if (ready) onInput(); };
  const set = (h) => { box.innerHTML = h || '<p><br></p>'; src.value = h || ''; range = null; changed(); };
  const state = () => {
    if (!inside(getSelection().anchorNode)) return;
    $$('[data-tool]', el).forEach((b) => { const k = b.dataset.tool; let onn = false; try { onn = /^(bold|italic|underline|insert(Un)?[oO]rderedList)$/.test(k) && document.queryCommandState(k); } catch (e) { /* not supported */ } if (k === 'link') onn = !!up('A'); if (k === 'quote') onn = !!up('BLOCKQUOTE'); b.classList.toggle('on', onn); });
    block.value = up('H2') ? 'h2' : up('H3') ? 'h3' : 'p';
  };
  const question = (label, v, button, done, remove) => {
    put(ask, html`<label>${label}<input class="inp" value="${v}" data-v></label><button type="button" class="btn sm primary" data-ok>${button}</button>${remove ? html`<button type="button" class="btn sm" data-rm>Remove</button>` : ''}<button type="button" class="btn sm ghost" data-no>Cancel</button><span class="form-msg" role="alert"></span>`);
    ask.classList.remove('hide');
    const input = $('[data-v]', ask), shut = () => { ask.classList.add('hide'); put(ask, ''); back(); };
    const ok = () => { const problem = done(input.value.trim(), shut); if (problem) { $('.form-msg', ask).textContent = problem; input.focus(); } };
    $('[data-ok]', ask).onclick = ok; $('[data-no]', ask).onclick = shut;
    if (remove) $('[data-rm]', ask).onclick = () => { shut(); remove(); };
    input.onkeydown = (e) => { if (e.key === 'Enter') { e.preventDefault(); ok(); } if (e.key === 'Escape') { e.stopPropagation(); shut(); } };
    input.focus(); input.select();
  };
  const esc = (v) => v.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const link = () => {
    keep();
    const a = up('A');
    if (a) { const r = document.createRange(); r.selectNodeContents(a); range = r; }
    question('Link to', a ? a.getAttribute('href') : '', a ? 'Change' : 'Add link', (v, shut) => {
      const h = /^(https?:\/\/|mailto:|tel:|\/|#)/i.test(v) ? v : /^[^\s@]+@[^\s@]+\.\w+$/.test(v) ? 'mailto:' + v : /^[\w-]+(\.[\w-]+)+/.test(v) ? 'https://' + v : '';
      if (!h) return 'Enter an address such as https://example.co.za or /pricing';
      shut();
      if (getSelection().isCollapsed) cmd('insertHTML', '<a href="' + esc(h) + '">' + esc(v) + '</a>'); else cmd('createLink', h);
      changed();
    }, a ? () => { cmd('unlink'); changed(); } : null);
  };
  const video = () => {
    keep();
    question('YouTube or Vimeo link', '', 'Add video', (v, shut) => {
      const y = v.match(/(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/)|youtu\.be\/)([\w-]{6,})/), m = v.match(/vimeo\.com\/(?:video\/)?(\d+)/);
      if (!y && !m) return 'Paste the link of a YouTube or Vimeo video.';
      shut();
      cmd('insertHTML', '<iframe src="' + (y ? 'https://www.youtube-nocookie.com/embed/' + y[1] : 'https://player.vimeo.com/video/' + m[1]) + '" title="Video"></iframe><p><br></p>');
      changed();
    });
  };
  const insert = (m) => { back(); cmd('insertHTML', '<img src="' + esc(m.url) + '" alt="' + esc(m.alt || '') + '"><p><br></p>'); changed(); };
  const act = {
    link, video, picture: () => { keep(); pictures(slot, insert); },
    quote: () => { back(); cmd('formatBlock', up('BLOCKQUOTE') ? 'p' : 'blockquote'); },
    clear: () => { back(); cmd('removeFormat'); cmd('formatBlock', 'p'); },
    source: () => { if (showing) { box.innerHTML = src.value || '<p><br></p>'; } else src.value = box.innerHTML.replace(/(<\/(?:p|h\d|ul|ol|li|blockquote|table|tr)>|<hr>)/g, '$1\n').trim(); showing = !showing; box.classList.toggle('hide', showing); src.classList.toggle('hide', !showing); $$('[data-tool]', el).forEach((b) => { if (b.dataset.tool !== 'source') b.disabled = showing; }); block.disabled = showing; changed(); },
  };
  on(el, 'mousedown', '[data-tool]', (e) => e.preventDefault()); // the selection stays where it is
  on(el, 'click', '[data-tool]', (e, b) => { const k = b.dataset.tool; if (act[k]) act[k](); else { if (!inside(getSelection().anchorNode)) back(); cmd(k); } changed(); state(); });
  block.onmousedown = keep;
  block.onchange = () => { const v = block.value; back(); cmd('formatBlock', v); changed(); };
  box.addEventListener('keyup', state); box.addEventListener('mouseup', () => setTimeout(state)); box.addEventListener('blur', keep); box.addEventListener('input', changed); src.addEventListener('input', changed);
  box.addEventListener('focus', () => { try { cmd('defaultParagraphSeparator', 'p'); cmd('styleWithCSS', false); } catch (e) { /* old browsers */ } });
  box.addEventListener('keydown', (e) => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); link(); } });
  const files = async (list) => { for (const f of list) { const m = await run(() => upload(f)); if (m) insert(m); } };
  box.addEventListener('paste', (e) => {
    const c = e.clipboardData, pics = [...c.files].filter((f) => f.type.startsWith('image/'));
    const h = c.getData('text/html');
    if (pics.length && !h) { e.preventDefault(); keep(); files(pics); return; }
    if (h) { e.preventDefault(); cmd('insertHTML', tidy(h)); changed(); }
  });
  box.addEventListener('drop', (e) => { const pics = [...e.dataTransfer.files].filter((f) => f.type.startsWith('image/')); if (pics.length) { e.preventDefault(); files(pics); } });
  box.addEventListener('click', (e) => { if (e.target.nodeName === 'A') e.preventDefault(); });
  set(value);
  ready = true;
  return { html: out, set, words, text: () => out().replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/\s+/g, ' ').trim(), focus: () => box.focus(), fail: (m) => { flash(m, true); box.focus(); } };
}
