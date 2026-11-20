// Property Insights — shared map + formatting helpers for the insights pages.
// Maps: MapLibre GL (BSD) with free OpenStreetMap-based tiles; loaded on demand.

/** The agency's brand colour as a real value (maps and SVG attributes can't use CSS variables). */
const brand = () => getComputedStyle(document.documentElement).getPropertyValue('--maroon').trim() || '#7a1528';

const MAPLIBRE = 'https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl';
let loading;

export function loadMapLib() {
  if (window.maplibregl) return Promise.resolve(window.maplibregl);
  return (loading ??= new Promise((res, rej) => {
    const css = document.createElement('link');
    css.rel = 'stylesheet';
    css.href = MAPLIBRE + '.css';
    document.head.appendChild(css);
    const s = document.createElement('script');
    s.src = MAPLIBRE + '.js';
    s.onload = () => res(window.maplibregl);
    s.onerror = () => { loading = null; rej(new Error('map library')); };
    document.head.appendChild(s);
  }));
}

export const short = (n) => (n == null || isNaN(n) ? '—' : n >= 1e6 ? 'R' + (n / 1e6).toFixed(2) + 'm' : 'R' + Math.round(n / 1e3) + 'k');
export const rand = (n) => (n == null || isNaN(n) ? '—' : 'R ' + Math.round(n).toLocaleString('en-ZA').replace(/,/g, ' '));
export const pct = (n) => (n == null || isNaN(n) ? '—' : (n > 0 ? '+' : '') + Number(n).toFixed(1) + '%');
export const TYPES = { house: 'Freestanding house', sectional_title: 'Sectional title', townhouse: 'Townhouse', vacant_land: 'Vacant land', commercial: 'Commercial' };

/**
 * Draws a map into an element: an optional subject pin, price-labelled sale markers and an optional area outline.
 * Returns the map. Re-calling on the same element replaces the previous map.
 */
export async function drawMap(el, { style, subject, points = [], geometry, onPointClick } = {}) {
  if (!el) return null;
  const ml = await loadMapLib();
  if (el._map) { el._map.remove(); el._map = null; }
  const centre = subject ? [subject.lng, subject.lat] : points.length ? [points[0].lng, points[0].lat] : [28.19, -25.75];
  const map = new ml.Map({ container: el, style, center: centre, zoom: 14, attributionControl: { compact: true }, cooperativeGestures: true });
  el._map = map;
  map.addControl(new ml.NavigationControl({ showCompass: false }), 'top-right');
  map.on('load', () => {
    const bounds = new ml.LngLatBounds();
    if (geometry) {
      map.addSource('area', { type: 'geojson', data: { type: 'Feature', geometry } });
      map.addLayer({ id: 'area-fill', type: 'fill', source: 'area', paint: { 'fill-color': brand(), 'fill-opacity': 0.08 } });
      map.addLayer({ id: 'area-line', type: 'line', source: 'area', paint: { 'line-color': brand(), 'line-width': 2 } });
      (geometry.type === 'Polygon' ? [geometry.coordinates] : geometry.coordinates).forEach((poly) => poly[0].forEach((c) => bounds.extend(c)));
    }
    points.filter((p) => p.lat != null).forEach((p) => {
      const el2 = document.createElement('button');
      el2.type = 'button';
      el2.style.cssText = 'padding:3px 7px;border-radius:999px;background:#fff;border:2px solid ' + (p.color || 'var(--maroon)') + ';font:700 11px Plus Jakarta Sans,sans-serif;color:' + (p.color || 'var(--maroon)') + ';box-shadow:0 2px 6px rgba(0,0,0,.18);white-space:nowrap;cursor:pointer';
      el2.textContent = p.text || short(p.price);
      const pop = document.createElement('div');
      const t = document.createElement('div'); t.style.cssText = 'font-weight:700'; t.textContent = p.label || '';
      const m = document.createElement('div'); m.style.cssText = 'color:#6b6660;font-size:12px;margin-top:2px'; m.textContent = p.sub || '';
      pop.append(t, m);
      if (p.id) { const a = document.createElement('a'); a.href = './Property.html?id=' + p.id; a.textContent = 'Open →'; a.style.cssText = 'display:inline-block;margin-top:6px;font-weight:700;color:var(--maroon)'; pop.append(a); }
      new ml.Marker({ element: el2 }).setLngLat([p.lng, p.lat]).setPopup(new ml.Popup({ offset: 14 }).setDOMContent(pop)).addTo(map);
      bounds.extend([p.lng, p.lat]);
    });
    if (subject) {
      new ml.Marker({ color: '#1c1a19' }).setLngLat([subject.lng, subject.lat]).addTo(map);
      bounds.extend([subject.lng, subject.lat]);
    }
    if (!bounds.isEmpty()) map.fitBounds(bounds, { padding: 50, maxZoom: 16, duration: 0 });
  });
  return map;
}

/** Inline SVG line chart for quarterly medians: [{period, median, count}]. */
export function trendSvg(trend, { width = 560, height = 180 } = {}) {
  const t = (trend || []).filter((x) => x.median);
  if (t.length < 2) return '';
  const pad = 32;
  const max = Math.max(...t.map((x) => x.median));
  const min = Math.min(...t.map((x) => x.median));
  const span = Math.max(max - min, max * 0.1);
  const lo = min - span * 0.15, hi = max + span * 0.15;
  const xs = (i) => pad + i * ((width - pad * 2) / (t.length - 1));
  const ys = (v) => height - pad + 8 - ((v - lo) / (hi - lo)) * (height - pad * 1.5);
  const pts = t.map((x, i) => xs(i).toFixed(1) + ',' + ys(x.median).toFixed(1)).join(' ');
  const area = pts + ' ' + xs(t.length - 1).toFixed(1) + ',' + (height - pad + 8) + ' ' + pad + ',' + (height - pad + 8);
  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const dots = t.map((x, i) => `<circle cx="${xs(i)}" cy="${ys(x.median)}" r="4" fill="#fff" stroke="${brand()}" stroke-width="2"><title>${esc(x.period)}: ${esc(rand(x.median))} (${x.count} sales)</title></circle>`
    + (i === 0 || i === t.length - 1 || t.length <= 8 ? `<text x="${xs(i)}" y="${height - 4}" font-size="11" text-anchor="middle" fill="#6b6660">${esc(x.period)}</text>` : '')).join('');
  return `<svg viewBox="0 0 ${width} ${height}" width="100%" role="img" aria-label="Median price trend"><defs><linearGradient id="ixg" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="${brand()}" stop-opacity=".22"/><stop offset="1" stop-color="${brand()}" stop-opacity="0"/></linearGradient></defs>`
    + `<polygon points="${area}" fill="url(#ixg)"/><polyline points="${pts}" fill="none" stroke="${brand()}" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>${dots}`
    + `<text x="${xs(t.length - 1)}" y="${ys(t[t.length - 1].median) - 12}" font-size="12" font-weight="700" text-anchor="end" fill="#1c1a19">${esc(short(t[t.length - 1].median))}</text></svg>`;
}

/** Puts trusted, generated SVG into an element after the page renders (the template engine escapes text). */
export function paint(id, html) {
  const el = document.getElementById(id);
  if (el && el._html !== html) { el.innerHTML = html; el._html = html; }
}
