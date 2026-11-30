"""Mackenzie Bonds branding for the CRM (the `mackenzie` branch).

Turns Morena's maroon into Mackenzie gold and the Morena names into Mackenzie Bonds, across the pages, styles,
views, PHP and page specs. Run it again after merging updates from `main` (it is safe to run twice):

    python deploy/mackenzie-brand.py

Logo and icon files are separate (backend/public/assets/logo*.png, icons/, favicon.ico) and are not touched here.
"Agent" -> "Consultant" is done in the browser by assets/vocab.js, so code names (agent_id, ...) stay the same.
"""
import os
import re
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
DIRS = ['backend/public', 'backend/resources', 'backend/app', 'backend/config', 'backend/database', 'backend/routes', 'deploy/page-specs', 'deploy/gen-pages.js']
EXTS = ('.html', '.js', '.css', '.php', '.page', '.webmanifest', '.json')
SKIP = ('vendor', 'node_modules', os.path.join('public', 'site'))

# Morena maroon -> Mackenzie gold. Text and buttons use #86660F (5.4:1 on white); #C9A13B is for accents only.
COLOURS = {
    '#7a1528': '#86660f', '#561020': '#6e520c', '#c23552': '#c9a13b', '#e2607e': '#e0b84f', '#fbf6f7': '#fcf8ee',
    '#f3d9de': '#f3e6c4', '#3a1018': '#3a2d08', '#3a1420': '#3a2d08', '#e8c3cc': '#eddcb0', '#dba9b6': '#e2cb8c',
    '#d79aab': '#d9bd6e', '#a3233f': '#a88420', '#b22c47': '#9c7a1a', '#6a1222': '#5c440a', '#3d0b17': '#3a2d08',
    '#f3c4cf': '#f1dfa9', '#f1b6c2': '#ebd28f', '#a3203b': '#9c7a1a', '#4a0d1b': '#4a3708', '#a02a45': '#a88420',
    '#93203a': '#9c7a1a', '#8f1c33': '#9c7a1a', '#fbeef1': '#fbf3e1', '#f6e9ec': '#f8efda',
}
RGB = {(122, 21, 40): (134, 102, 15), (86, 16, 32): (110, 82, 12), (194, 53, 82): (201, 161, 59)}

TEXT = [
    ('Morena Properties', 'Mackenzie Bonds'), ('Morena CRM', 'Mackenzie Bonds CRM'), ('Morena Group', 'Mackenzie Bonds'),
    ('app.morenagroup.co.za', 'app.mackenziebonds.com'), ('app.morenaproperties.co.za', 'app.mackenziebonds.com'),
    ('morenaproperties.co.za', 'mackenziebonds.com'), ('morenagroup.co.za', 'mackenziebonds.com'),
    ('enter the 6-digit code for Morena.', 'enter the 6-digit code for Mackenzie Bonds.'),
    ('"short_name": "Morena"', '"short_name": "Mackenzie"'),
    ('Morena needs a connection', 'Mackenzie Bonds CRM needs a connection'),
    ('Add Morena to your phone calendar', 'Add Mackenzie Bonds to your phone calendar'),
    ('Protect your Morena account', 'Protect your Mackenzie Bonds account'),
    ('Sold by Morena', 'Our closed sales'), ('No closed Morena sales', 'No closed sales'),
    ('No other active Morena listings', 'No other active listings'),
    ('Sign in from the Morena web app', 'Sign in from the web app'),
    ("X-WR-CALNAME:Morena — ", "X-WR-CALNAME:Mackenzie Bonds — "),
    ("Morena's Share", 'Company share'),
    ("? 'Morena app' : 'Browser'", "? 'Mackenzie app' : 'Browser'"),
    ('Mackenzie Bonds Mackenzie Bonds', 'Mackenzie Bonds'),
]


def files():
    for d in DIRS:
        p = os.path.join(ROOT, d)
        if os.path.isfile(p):
            yield p
            continue
        for dirpath, dirs, names in os.walk(p):
            if any(s in dirpath for s in SKIP):
                continue
            for n in names:
                if n.endswith(EXTS):
                    yield os.path.join(dirpath, n)


hexre = re.compile('|'.join(re.escape(k) for k in COLOURS), re.I)
rgbre = re.compile(r'rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)')


def rgb(m):
    t = tuple(map(int, m.groups()))
    if t not in RGB:
        return m.group(0)
    r, g, b = RGB[t]
    return m.group(0).replace(m.group(1), str(r), 1).replace(m.group(2), str(g), 1).replace(m.group(3), str(b), 1) if False else re.sub(
        r'\(\s*\d+\s*,\s*\d+\s*,\s*\d+', '(%d, %d, %d' % (r, g, b), m.group(0), count=1)


changed = 0
for f in files():
    if os.path.abspath(f) == os.path.abspath(__file__):
        continue
    s = open(f, encoding='utf8', newline='').read()
    new = hexre.sub(lambda m: COLOURS[m.group(0).lower()], s)
    new = rgbre.sub(rgb, new)
    for a, b in TEXT:
        new = new.replace(a, b)
    if new != s:
        open(f, 'w', encoding='utf8', newline='').write(new)
        changed += 1
print('branded files changed:', changed)
sys.exit(0)
