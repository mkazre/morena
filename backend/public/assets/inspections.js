// Shared helpers for the inspection pages: photo compression, chunked upload, signature pad, condition labels.
import { api, csrf } from './app.js';

export const CONDITION_TONE = { good: 'b-ok', fair: 'b-warn', poor: 'b-danger', damaged: 'b-danger', na: '' };
export const conditionLabel = (v, tpl) => (tpl?.conditions.find((c) => c.value === v)?.label ?? (v ? v : '—'));

/** Downsize a photo to ≤ maxPx on the long edge as JPEG (keeps uploads quick on mobile data). Videos untouched. */
export async function compress(file, maxPx = 2000, quality = 0.82) {
  if (!file.type.startsWith('image/') || /heic|heif/i.test(file.type)) return file;
  try {
    const bmp = await createImageBitmap(file);
    const scale = Math.min(1, maxPx / Math.max(bmp.width, bmp.height));
    if (scale === 1 && file.size < 1.5 * 1024 * 1024) return file;
    const c = document.createElement('canvas');
    c.width = Math.round(bmp.width * scale);
    c.height = Math.round(bmp.height * scale);
    c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
    const blob = await new Promise((r) => c.toBlob(r, 'image/jpeg', quality));
    return blob ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
  } catch {
    return file;
  }
}

const cookie = (name) => { const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)')); return m ? decodeURIComponent(m[1]) : null; };

/**
 * Upload one photo/video in chunks (the host caps a request at ~12 MB). onProgress(0..1).
 * meta: { room_key, item_key, caption }. Resolves with the stored media item.
 */
export async function upload(inspectionId, file, meta, chunkBytes, onProgress) {
  if (!cookie('XSRF-TOKEN')) await csrf();
  const f = await compress(file);
  const total = Math.max(1, Math.ceil(f.size / chunkBytes));
  const id = (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2)).replace(/[^A-Za-z0-9-]/g, '');
  for (let i = 0; i < total; i++) {
    const fd = new FormData();
    fd.append('upload_id', id);
    fd.append('index', String(i));
    fd.append('total', String(total));
    fd.append('filename', f.name || 'upload');
    fd.append('mime', f.type || 'application/octet-stream');
    for (const [k, v] of Object.entries(meta || {})) if (v) fd.append(k, v);
    fd.append('chunk', f.slice(i * chunkBytes, (i + 1) * chunkBytes), 'part' + i);
    const res = await fetch('/api/v1/inspections/' + inspectionId + '/media', {
      method: 'POST', body: fd, credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': cookie('XSRF-TOKEN') || '' },
    });
    const data = await res.json().catch(() => null);
    if (!res.ok) throw new Error((data && (data.message || (data.errors && Object.values(data.errors)[0][0]))) || 'Upload failed (' + res.status + ')');
    onProgress?.((i + 1) / total);
    if (data.status === 'done') return data.media;
  }
  throw new Error('Upload did not finish');
}

// Strokes per canvas id survive the page re-rendering (e.g. after another person's signature is saved).
const strokes = {};

/** Turn a <canvas> into a signature pad (finger, stylus or mouse). Returns { clear, isEmpty, toDataURL }. */
export function signaturePad(canvas) {
  if (canvas._pad) return canvas._pad;
  const id = canvas.id || 'pad';
  const lines = (strokes[id] ??= []);
  const ratio = Math.max(1, window.devicePixelRatio || 1);
  const resize = () => {
    const r = canvas.getBoundingClientRect();
    canvas.width = r.width * ratio;
    canvas.height = r.height * ratio;
    const g = canvas.getContext('2d');
    g.scale(ratio, ratio);
    g.lineWidth = 2.2; g.lineCap = 'round'; g.lineJoin = 'round'; g.strokeStyle = '#1c1a19';
  };
  resize();
  const g = canvas.getContext('2d');
  let drawing = false;
  const replay = () => {
    for (const line of lines) {
      g.beginPath();
      line.forEach(([x, y], i) => (i ? g.lineTo(x, y) : g.moveTo(x, y)));
      g.stroke();
    }
  };
  replay(); // a re-created canvas gets its earlier drawing back
  const pos = (e) => { const r = canvas.getBoundingClientRect(); return [e.clientX - r.left, e.clientY - r.top]; };
  canvas.style.touchAction = 'none';
  canvas.addEventListener('pointerdown', (e) => { drawing = true; canvas.setPointerCapture(e.pointerId); const p = pos(e); lines.push([p]); g.beginPath(); g.moveTo(...p); });
  canvas.addEventListener('pointermove', (e) => { if (!drawing) return; const p = pos(e); lines[lines.length - 1].push(p); g.lineTo(...p); g.stroke(); });
  const end = () => { drawing = false; };
  canvas.addEventListener('pointerup', end);
  canvas.addEventListener('pointercancel', end);
  canvas._pad = {
    clear: () => { g.clearRect(0, 0, canvas.width, canvas.height); lines.length = 0; },
    isEmpty: () => lines.length === 0,
    forget: () => { delete strokes[id]; },
    toDataURL: () => {
      // White background so the PNG prints cleanly.
      const out = document.createElement('canvas');
      out.width = canvas.width; out.height = canvas.height;
      const o = out.getContext('2d');
      o.fillStyle = '#fff'; o.fillRect(0, 0, out.width, out.height); o.drawImage(canvas, 0, 0);
      return out.toDataURL('image/png');
    },
  };
  return canvas._pad;
}

export async function save(id, body) {
  return api('/inspections/' + id, { method: 'PUT', body });
}
