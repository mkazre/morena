// Mackenzie Bonds wording: staff who sell are "consultants", not "agents". The code keeps its names (agent_id,
// the agent role, …); this swaps the words people read — page text, placeholders, titles and labels — as pages draw.
// "Estate agent(s)" means a real estate agent (a referral partner), so it is left alone.
const WORDS = [
  [/(?<![Ee]state )\bAGENTS\b/g, 'CONSULTANTS'], [/(?<![Ee]state )\bAGENT\b/g, 'CONSULTANT'],
  [/(?<![Ee]state )\bAgents\b/g, 'Consultants'], [/(?<![Ee]state )\bAgent\b/g, 'Consultant'],
  [/(?<![Ee]state )\bagents\b/g, 'consultants'], [/(?<![Ee]state )\bagent\b/g, 'consultant'],
  [/\bagent's\b/g, "consultant's"], [/\bAgent's\b/g, "Consultant's"],
];
const ATTRS = ['placeholder', 'title', 'aria-label', 'alt'];
const SKIP = new Set(['SCRIPT', 'STYLE', 'TEXTAREA', 'CODE', 'PRE']);

export function word(s) {
  if (!s || !/agent/i.test(s)) return s;
  let out = s;
  for (const [re, to] of WORDS) out = out.replace(re, to);
  return out;
}

function fixNode(n) {
  if (n.nodeType === 3) {
    const p = n.parentNode;
    if (p && !SKIP.has(p.nodeName) && !(p.isContentEditable)) {
      const v = word(n.nodeValue);
      if (v !== n.nodeValue) n.nodeValue = v;
    }
    return;
  }
  if (n.nodeType !== 1 || SKIP.has(n.nodeName) || n.isContentEditable) return;
  for (const a of ATTRS) {
    const v = n.getAttribute(a);
    if (v && /agent/i.test(v)) n.setAttribute(a, word(v));
  }
  if (n.nodeName === 'OPTION' || n.nodeName === 'BUTTON') { /* text children handled below */ }
  const walker = document.createTreeWalker(n, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
  let x = walker.nextNode();
  while (x) {
    if (x.nodeType === 3) fixNode(x);
    else if (!SKIP.has(x.nodeName)) for (const a of ATTRS) { const v = x.getAttribute(a); if (v && /agent/i.test(v)) x.setAttribute(a, word(v)); }
    x = walker.nextNode();
  }
}

let started = false;
export function start() {
  if (started || typeof document === 'undefined') return;
  started = true;
  if (document.title) document.title = word(document.title);
  const run = () => fixNode(document.body);
  if (document.body) run(); else document.addEventListener('DOMContentLoaded', run);
  new MutationObserver((list) => {
    for (const m of list) {
      if (m.type === 'characterData') fixNode(m.target);
      else if (m.type === 'attributes') fixNode(m.target);
      else m.addedNodes.forEach(fixNode);
    }
  }).observe(document.documentElement, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ATTRS });
}
start();
