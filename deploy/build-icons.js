// Fetches Lucide icons (ISC licence) and writes public/assets/icons.js + an icon CSS block.
// usage: node build-icons.js <publicDir>
const fs = require('fs');
const path = require('path');
const pub = process.argv[2];
const V = '0.460.0';
// our name → lucide name
const ICONS = {
  dashboard: 'layout-dashboard', analytics: 'chart-column', pipeline: 'kanban', deals: 'briefcase', leads: 'user-plus',
  listings: 'house', commissions: 'coins', settings: 'settings', staff: 'users', contracts: 'file-pen-line',
  leave: 'calendar-days', onboarding: 'user-check', records: 'folder-tree', library: 'library', templates: 'file-text',
  link: 'link', shield: 'shield-check', courses: 'graduation-cap', certifications: 'award', 'user-cog': 'user-cog',
  audit: 'history', finance: 'landmark', 'invoice-out': 'file-output', 'invoice-in': 'file-input', payments: 'arrow-left-right',
  bank: 'building-2', journal: 'book-open', accounts: 'list-tree', contacts: 'contact', payroll: 'banknote',
  reports: 'file-chart-column', recurring: 'repeat', sliders: 'sliders-horizontal', tasks: 'square-check-big', calendar: 'calendar',
  calculator: 'calculator', lock: 'lock', target: 'target', wallet: 'wallet', documents: 'files', profile: 'circle-user',
  team: 'users-round', 'calendar-check': 'calendar-check', home: 'house', search: 'search', bell: 'bell', plus: 'plus',
  inbox: 'inbox', hand: 'hand', paperclip: 'paperclip', mail: 'mail', phone: 'smartphone', download: 'download',
  csv: 'file-text', excel: 'file-spreadsheet', pdf: 'file-type', printer: 'printer', whatsapp: 'message-circle', x: 'x',
  menu: 'menu', check: 'check', 'chevron-right': 'chevron-right', 'chevron-down': 'chevron-down', grip: 'grip-vertical',
  clock: 'clock', 'trend-up': 'trending-up', 'trend-down': 'trending-down', image: 'image', palette: 'palette',
  upload: 'upload', trash: 'trash-2', eye: 'eye', refresh: 'refresh-cw', square: 'square', circle: 'circle',
  'circle-dot': 'circle-dot', 'pie-chart': 'chart-pie', 'line-chart': 'chart-line', receipt: 'receipt', tag: 'tag',
  inspection: 'clipboard-check', camera: 'camera', video: 'video', pen: 'pen-line', 'arrow-left': 'arrow-left', 'arrow-right': 'arrow-right',
  'check-circle': 'circle-check', alert: 'triangle-alert', meter: 'gauge', key: 'key-round', 'plus-circle': 'circle-plus',
  card: 'id-card', share: 'share-2', qr: 'qr-code', external: 'external-link', copy: 'copy', star: 'star',
  insights: 'map-pinned', map: 'map', building: 'building', sparkles: 'sparkles', database: 'database', 'map-pin': 'map-pin',
};

(async () => {
  const out = {};
  for (const [ours, lucide] of Object.entries(ICONS)) {
    const res = await fetch(`https://cdn.jsdelivr.net/npm/lucide-static@${V}/icons/${lucide}.svg`);
    if (!res.ok) throw new Error(lucide + ' ' + res.status);
    const svg = await res.text();
    out[ours] = svg.slice(svg.indexOf('>', svg.indexOf('<svg')) + 1, svg.lastIndexOf('</svg>')).replace(/\s*\n\s*/g, '').trim();
    process.stdout.write('.');
  }
  const wrap = (inner) => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${inner}</svg>`;
  const js = `// Icon set: Lucide ${V} (ISC licence, https://lucide.dev), generated — edit build-icons.js, not this file.
// icon('bell')            → inline <svg> string (inherits the text colour)
// iconMask('bell')        → CSS url(...) for mask-image (used by the sidebar so templates need no raw HTML)
export const ICONS = ${JSON.stringify(out, null, 0).replace(/","/g, '",\n  "')};

export function icon(name, size = 18, extra = '') {
  const inner = ICONS[name] || ICONS.square;
  return '<svg xmlns="http://www.w3.org/2000/svg" width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" ' + extra + '>' + inner + '</svg>';
}

export function iconMask(name) {
  return 'url("data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="black" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + (ICONS[name] || ICONS.square) + '</svg>') + '")';
}
`;
  fs.writeFileSync(path.join(pub, 'assets/icons.js'), js);

  let css = `
/* ============================================================================================
   Icons (Lucide, ISC). <span class="i i-bell"></span> — sized by font-size, coloured by \`color\` (generated)
   ============================================================================================ */
.i { display: inline-block; width: 1.15em; height: 1.15em; vertical-align: -0.2em; flex-shrink: 0; background-color: currentColor;
  -webkit-mask: var(--i) center / contain no-repeat; mask: var(--i) center / contain no-repeat; }
.i-brand { color: var(--maroon); }
`;
  for (const [name, inner] of Object.entries(out)) {
    const svg = wrap(inner).replace('stroke="currentColor"', 'stroke="black"');
    css += `.i-${name} { --i: url("data:image/svg+xml,${encodeURIComponent(svg).replace(/'/g, '%27').replace(/\(/g, '%28').replace(/\)/g, '%29')}"); }\n`;
  }
  // Own file (ui.css starts with @import url('icons.css')), so regenerating icons never touches other styles.
  fs.writeFileSync(path.join(pub, 'assets/icons.css'), css.replace(/^\n/, ''));
  console.log('\n' + Object.keys(out).length + ' icons written');
})().catch((e) => { console.error(e); process.exit(1); });
