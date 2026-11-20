// Builds Design-Components pages that share the existing sidebar/header chrome.
// usage: node gen-pages.js <publicDir> <specDir>
// spec file "<folder>__<Page>.page" sections:  @@crumb  @@actions  @@body  @@script
const fs = require('fs');
const path = require('path');
const [pub, specDir] = process.argv.slice(2);

const ref = fs.readFileSync(path.join(pub, 'admin/Users.html'), 'utf8');
const aside = ref.slice(ref.indexOf('<aside'), ref.indexOf('</aside>') + '</aside>'.length);
const headerOpen = ref.match(/<header[^>]*>/)[0];

for (const f of fs.readdirSync(specDir).filter((x) => x.endsWith('.page'))) {
  const src = fs.readFileSync(path.join(specDir, f), 'utf8');
  // Sections start with a line "@@name"; an empty section must not swallow the next one.
  const sections = {};
  let cur = null;
  for (const line of src.split(/\r?\n/)) {
    const h = line.match(/^@@(\w+)\s*$/);
    if (h) { cur = h[1]; sections[cur] = []; } else if (cur) sections[cur].push(line);
  }
  const part = (name) => (sections[name] || []).join('\n').trim();
  const [folder, page] = f.replace('.page', '').split('__');
  const crumb = part('crumb').split('/').map((s) => s.trim());
  const crumbHtml = crumb.slice(0, -1).map((c) => c + ' / ').join('') + `<span style="color:#1c1a19;font-weight:700">${crumb[crumb.length - 1]}</span>`;
  const html = `<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/branding/theme.css">
<script src="./support.js"></script>
</head>
<body>
<x-dc>
<helmet>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../assets/ui.css">
  <link rel="manifest" href="/branding/manifest.webmanifest">
  <meta name="theme-color" content="#7a1528">
  <link rel="apple-touch-icon" href="/branding/icon?s=180">
  <link rel="icon" type="image/png" href="/branding/icon?s=192">
  <style>body{margin:0} a{color:var(--maroon);text-decoration:none} a:hover{color:var(--maroon-dark)}</style>
  <script src="../assets/logo-scale.js"></script>
</helmet>
<div style="display:flex;min-height:100vh;font-family:'Plus Jakarta Sans',sans-serif;background:#faf8f6;color:#1c1a19">
  ${aside}
  <div style="flex:1;display:flex;flex-direction:column;min-width:0">
    ${headerOpen}
      <div style="font-size:13px;color:#6b6660;font-weight:500">${crumbHtml}</div>
      <div class="btn-row">${part('actions')}</div>
    </header>
    <main style="flex:1;padding:28px 32px;min-width:0">
${part('body')}
    </main>
  </div>
</div>
</x-dc>
<script type="text/x-dc" data-dc-script>
${part('script')}
</script>
</body>
</html>
`;
  fs.mkdirSync(path.join(pub, folder), { recursive: true });
  fs.writeFileSync(path.join(pub, folder, page + '.html'), html);
  if (!fs.existsSync(path.join(pub, folder, 'support.js'))) fs.copyFileSync(path.join(pub, 'admin/support.js'), path.join(pub, folder, 'support.js'));
  console.log('generated', folder + '/' + page + '.html');
}
