#!/usr/bin/env node
/*
 * White-label codemod (saas branch). Swaps the hard-coded Morena brand for per-agency values:
 *   - maroon hex colours → CSS variables (--maroon, --maroon-dark, --maroon-light) that /branding/theme.css overrides;
 *   - rgba(122, 21, 40, a) and maroon tints → color-mix() of the brand colour;
 *   - the logo, icons and manifest → /branding/* routes (each agency's own, Morena's files as the default);
 *   - every page loads /branding/theme.css in its real <head> (render-blocking, so no flash of the wrong colours).
 * Canvas/map colours (Chart.js, MapLibre, SVG attributes) can't use CSS variables: those lines are left alone and
 * read the colour at runtime with brandColor() from app.js.
 *
 *   node deploy/brandify.js backend/public deploy/page-specs deploy/gen-pages.js
 * Safe to run again (already-converted text no longer matches).
 */
const fs = require('fs');
const path = require('path');

const COLORS = [
  [/#7a1528\b/gi, 'var(--maroon)'],
  [/#561020\b/gi, 'var(--maroon-dark)'],
  [/#c23552\b/gi, 'var(--maroon-light)'],
  [/#e2607e\b/gi, 'var(--maroon-light)'],
  [/#fbf6f7\b/gi, 'color-mix(in srgb, var(--maroon) 4%, #fff)'],
  [/#f3d9de\b/gi, 'color-mix(in srgb, var(--maroon) 16%, #fff)'],
  [/#e8c3cc\b/gi, 'color-mix(in srgb, var(--maroon) 25%, #fff)'],
  [/rgba\(\s*122\s*,\s*21\s*,\s*40\s*,\s*(0?\.\d+|1|0)\s*\)/gi, (m, a) => `color-mix(in srgb, var(--maroon) ${Math.round(parseFloat(a) * 100)}%, transparent)`],
];
// Lines where a real colour value is needed (not CSS): left for brandColor().
const SKIP_LINE = /theme-color|backgroundColor|borderColor|PALETTE|paint:|'(line|fill|circle)-color'|strokeStyle|fillStyle|(stroke|fill|stop-color)="#|^\s*--ink:|data-default-color/;

const OTHER = [
  [/src="(\.\.\/|\/)assets\/logo\.png"/g, 'src="/branding/logo"'],
  [/alt="Morena Properties"/g, 'alt="Company logo"'],
  [/href="\/manifest\.webmanifest"/g, 'href="/branding/manifest.webmanifest"'],
  [/href="\/assets\/icons\/apple-touch-icon\.png"/g, 'href="/branding/icon?s=180"'],
  [/href="\/assets\/icons\/icon-192\.png"/g, 'href="/branding/icon?s=192"'],
];
const THEME_LINK = '<link rel="stylesheet" href="/branding/theme.css">';

function convert(text, file) {
  let changed = text.split('\n').map((line) => {
    if (SKIP_LINE.test(line)) return line;
    for (const [re, to] of COLORS) line = line.replace(re, to);
    return line;
  }).join('\n');
  for (const [re, to] of OTHER) changed = changed.replace(re, to);
  // Theme stylesheet in the real <head> of every page (the generator's template too).
  if (/\.(html|js)$/.test(file) && !changed.includes(THEME_LINK)) {
    changed = changed.replace(/(<meta name="viewport"[^>]*>)/, `$1\n${THEME_LINK}`);
  }
  return changed;
}

function walk(p, out = []) {
  const st = fs.statSync(p);
  if (st.isDirectory()) {
    for (const f of fs.readdirSync(p)) {
      if (f === 'storage' || f === 'node_modules' || f === 'vendor') continue;
      walk(path.join(p, f), out);
    }
  } else if (/\.(html|page|css|js)$/.test(p) && !/support\.js$|sw\.js$|icons\.js$|image-slot\.js$/.test(p)) {
    out.push(p);
  }
  return out;
}

let n = 0;
for (const target of process.argv.slice(2)) {
  for (const file of walk(target)) {
    let text = fs.readFileSync(file, 'utf8');
    // ui.css keeps the default values in :root (theme.css overrides them).
    if (file.endsWith('ui.css')) {
      const end = text.indexOf('}');
      text = text.slice(0, end + 1) + convert(text.slice(end + 1), file);
    } else {
      text = convert(text, file);
    }
    if (text !== fs.readFileSync(file, 'utf8')) {
      fs.writeFileSync(file, text);
      n++;
      console.log('branded', path.relative(process.cwd(), file));
    }
  }
}
console.log(n + ' files changed');
