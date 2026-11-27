// In-page file viewer (records hub): read a document in the page without downloading it.
// PDFs are drawn page by page with PDF.js (Mozilla, Apache-2.0, kept in vendor/pdfjs), so they look the same on
// phones, which otherwise download PDFs. Word and Excel files come back from the server as a plain page; pictures,
// videos and text files are shown as they are.
//   show(element, { url, kind: 'pdf'|'image'|'video'|'text'|'page'|'none', name })
let lib;
async function pdfjs() {
  if (!lib) {
    lib = await import('./vendor/pdfjs/pdf.min.js');
    lib.GlobalWorkerOptions.workerSrc = new URL('./vendor/pdfjs/pdf.worker.min.js', import.meta.url).href;
  }
  return lib;
}

const FIRST = 25; // pages drawn straight away; the rest on request

function msg(el, text) {
  el.innerHTML = '';
  const d = document.createElement('div');
  d.className = 'fv-msg';
  d.textContent = text;
  el.appendChild(d);
}

async function fetchText(url) {
  const r = await fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
  if (!r.ok) throw new Error(r.status === 415 ? 'This kind of file cannot be shown in the browser.' : r.status === 404 || r.status === 403 ? 'You do not have access to this file.' : 'The file could not be opened (' + r.status + ').');
  return r.text();
}

export function clear(el) {
  if (!el) return;
  el._t = (el._t || 0) + 1;
  if (el._pdf) { el._pdf.destroy(); el._pdf = null; }
  el.innerHTML = '';
}

export async function show(el, { url, kind, name = 'Document' }) {
  if (!el) return;
  clear(el);
  const token = el._t;
  const alive = () => el._t === token && el.isConnected;
  msg(el, 'Opening ' + name + '…');
  try {
    if (kind === 'pdf') {
      const { getDocument } = await pdfjs();
      const task = getDocument({ url, isEvalSupported: false });
      el._pdf = task;
      const pdf = await task.promise;
      if (!alive()) return;
      el.innerHTML = '';
      const width = Math.max(260, Math.min(el.clientWidth - 24, 900));
      const draw = async (from, to) => {
        for (let n = from; n <= to; n++) {
          const page = await pdf.getPage(n);
          if (!alive()) return;
          const scale = width / page.getViewport({ scale: 1 }).width;
          const ratio = Math.min(window.devicePixelRatio || 1, 2);
          const vp = page.getViewport({ scale: scale * ratio });
          const c = document.createElement('canvas');
          c.width = Math.floor(vp.width);
          c.height = Math.floor(vp.height);
          c.className = 'fv-page';
          c.style.width = width + 'px';
          c.setAttribute('role', 'img');
          c.setAttribute('aria-label', name + ', page ' + n + ' of ' + pdf.numPages);
          el.appendChild(c);
          await page.render({ canvasContext: c.getContext('2d'), viewport: vp }).promise;
        }
      };
      await draw(1, Math.min(FIRST, pdf.numPages));
      if (alive() && pdf.numPages > FIRST) {
        const b = document.createElement('button');
        b.className = 'btn btn-sm';
        b.textContent = 'Show the other ' + (pdf.numPages - FIRST) + ' pages';
        b.onclick = async () => { b.disabled = true; b.textContent = 'Loading…'; await draw(FIRST + 1, pdf.numPages); b.remove(); };
        el.appendChild(b);
      }
      return;
    }
    if (kind === 'image') {
      el.innerHTML = '';
      const img = document.createElement('img');
      img.className = 'fv-img';
      img.alt = name;
      img.onerror = () => alive() && msg(el, 'The picture could not be opened.');
      img.src = url;
      el.appendChild(img);
      return;
    }
    if (kind === 'video') {
      el.innerHTML = '';
      const v = document.createElement('video');
      v.className = 'fv-img';
      v.controls = true;
      v.playsInline = true;
      v.preload = 'metadata';
      v.setAttribute('controlsList', 'nodownload');
      v.src = url;
      el.appendChild(v);
      return;
    }
    if (kind === 'text') {
      const t = await fetchText(url);
      if (!alive()) return;
      el.innerHTML = '';
      const pre = document.createElement('pre');
      pre.className = 'fv-text';
      pre.textContent = t;
      el.appendChild(pre);
      return;
    }
    if (kind === 'page') {
      const html = await fetchText(url);
      if (!alive()) return;
      el.innerHTML = '';
      const f = document.createElement('iframe');
      f.className = 'fv-frame';
      f.title = name;
      f.setAttribute('sandbox', ''); // no scripts, no forms, no links out
      f.srcdoc = html;
      el.appendChild(f);
      return;
    }
    msg(el, 'This kind of file (for example older .doc or PowerPoint files) cannot be shown in the browser. Ask an administrator for a PDF copy.');
  } catch (e) {
    if (alive()) msg(el, (e && e.message) || 'The file could not be opened.');
  }
}
