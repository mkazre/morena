// Mackenzie Bonds — staff screens for bond origination:
//   mountServices(el, app)      Admin → Services & Intake: services, questions, documents, rules; client types; banks
//   mountApplications(el, app)  Client Applications inbox
//   mountDealPanel(el, app, id) The client application and bank submissions on a deal
// Rendered into a placeholder on DC pages; every action is an in-page form or panel.
import { applies } from '../client/intake.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const rand = (v) => (v === null || v === undefined || v === '' ? '—' : 'R ' + Math.round(Number(v)).toLocaleString('en-ZA').replace(/,/g, ' '));
const day = (v) => (v ? new Date(v).toLocaleDateString('en-ZA', { day: 'numeric', month: 'short', year: 'numeric' }) : '');
const when = (v) => (v ? new Date(v).toLocaleString('en-ZA', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '');
const OPS = [{ value: 'is', label: 'is' }, { value: 'not', label: 'is not' }, { value: 'in', label: 'is one of (comma separated)' }, { value: 'filled', label: 'is answered' }, { value: 'empty', label: 'is not answered' }, { value: 'gt', label: 'is more than' }, { value: 'lt', label: 'is less than' }];
const opText = (r) => ({ is: '=', not: '≠', in: 'is one of', filled: 'is answered', empty: 'is blank', gt: '>', lt: '<' }[r.op] || r.op);
const pill = (text, tone = '') => `<span class="badge${tone ? ' b-' + tone : ''}">${esc(text)}</span>`;
const STATUS_TONE = { submitted: 'info', in_progress: 'brand', approved: 'ok', registered: 'ok', completed: 'ok', declined: 'danger', withdrawn: '', draft: '' };
const DOC_TONE = { outstanding: '', uploaded: 'info', accepted: 'ok', rejected: 'danger', waived: '' };
const SUB_TONE = { submitted: 'info', more_info: 'warn', approved: 'ok', accepted: 'ok', declined: 'danger', withdrawn: '' };

/** Asks before something destructive, in the page. */
const sure = (app, title, intro, label = 'Yes') => app.form({ title, intro, fields: [], submitLabel: label, onSubmit: async () => true });

// =====================================================================================================================
// Services & Intake
// =====================================================================================================================
export async function mountServices(el, app) {
  const S = { meta: null, service: null, tab: location.hash === '#banks' ? 'banks' : 'services', preview: { type: '', answers: {} } };
  const isAdmin = (await app.me()).user.role === 'admin';

  async function load(id) {
    S.meta = await app.api('/intake');
    const want = id ?? S.service?.id ?? S.meta.services[0]?.id;
    S.service = want ? await app.api('/intake/services/' + want) : null;
    render();
  }

  const typeOpts = () => S.meta.client_types.map((t) => ({ key: t.key, name: t.name }));
  const ctFields = (selected) => [{ type: 'heading', label: 'Only for these kinds of client (none ticked = everyone)' },
    ...typeOpts().map((t) => ({ name: 'ct_' + t.key, label: t.name, type: 'checkbox', value: (selected || []).includes(t.key), half: true }))];
  const ctValues = (v) => typeOpts().filter((t) => v['ct_' + t.key]).map((t) => t.key);
  const ruleFields = (item, exclude) => {
    const others = S.service.fields.filter((f) => f.key !== exclude);
    const rules = item?.show_if || [];
    const out = [{ type: 'heading', label: 'Only show when… (leave blank to always show)' }];
    [0, 1].forEach((i) => {
      const r = rules[i] || {};
      out.push({ name: 'r' + i + '_field', label: 'Answer to', type: 'select', half: true, value: r.field || '', options: [{ value: '', label: '—' }, ...others.map((f) => ({ value: f.key, label: f.label }))] },
        { name: 'r' + i + '_op', label: 'Condition', type: 'select', half: true, value: r.op || 'is', options: OPS },
        { name: 'r' + i + '_value', label: 'Value', value: Array.isArray(r.value) ? r.value.join(', ') : (r.value ?? ''), hint: i === 0 ? 'Use the choice exactly as written in the question, e.g. "Yes" or "Married in community of property".' : '' });
    });
    return out;
  };
  const ruleValues = (v) => [0, 1].filter((i) => v['r' + i + '_field']).map((i) => {
    const op = v['r' + i + '_op'] || 'is';
    let value = v['r' + i + '_value'];
    if (op === 'in') value = String(value || '').split(',').map((s) => s.trim()).filter(Boolean);
    return { field: v['r' + i + '_field'], op, value: ['filled', 'empty'].includes(op) ? null : value };
  });
  const ruleText = (item) => {
    const bits = (item.show_if || []).map((r) => {
      const f = S.service.fields.find((x) => x.key === r.field);
      return `${esc(f ? f.label : r.field)} ${opText(r)} ${esc(Array.isArray(r.value) ? r.value.join(' / ') : r.value ?? '')}`;
    });
    if (item.client_types && item.client_types.length) bits.push('client: ' + item.client_types.map((k) => esc((S.meta.client_types.find((t) => t.key === k) || {}).name || k)).join(', '));
    return bits.length ? `<div class="muted small" style="margin-top:3px">↳ only when ${bits.join(' and ')}</div>` : '';
  };

  function render() {
    const tabs = `<div class="btn-row" style="margin-bottom:16px">${[['services', 'Services & forms'], ['types', 'Client types'], ['banks', 'Banks']].map(([k, l]) => `<button class="btn ${S.tab === k ? 'btn-primary' : ''}" data-tab="${k}">${l}</button>`).join('')}</div>`;
    if (S.tab === 'types') return (el.innerHTML = tabs + typesHtml());
    if (S.tab === 'banks') return (el.innerHTML = tabs + banksHtml());
    const sv = S.service;
    el.innerHTML = tabs + `<div class="grid" style="grid-template-columns:minmax(0,280px) minmax(0,1fr);align-items:start" id="svc-grid">
      <div class="card" style="padding:12px">
        ${S.meta.services.map((s, i) => `<div data-pick="${s.id}" style="display:flex;justify-content:space-between;gap:8px;align-items:center;padding:9px 10px;border-radius:8px;cursor:pointer;${sv && sv.id === s.id ? 'background:#fbf3e1;font-weight:700;color:var(--maroon)' : ''}">
          <span style="min-width:0">${esc(s.name)}${!s.active ? ' ' + pill('off') : !s.public ? ' ' + pill('staff only') : ''}<div class="muted small" style="font-weight:500">${s.fields_count} questions · ${s.documents_count} documents · ${s.applications_count} applied</div></span>
          ${isAdmin ? `<span style="white-space:nowrap"><a class="link small" data-svmove="${i},-1">▲</a> <a class="link small" data-svmove="${i},1">▼</a></span>` : ''}</div>`).join('')}
        ${isAdmin ? '<button class="btn btn-primary btn-sm" style="width:100%;margin-top:10px" data-act="new-service">+ New service</button>' : ''}
      </div>
      <div>${sv ? serviceHtml(sv) : '<div class="card empty">No services yet.</div>'}</div></div>`;
  }

  function serviceHtml(sv) {
    const sections = [];
    sv.fields.forEach((f) => { const s = f.section || 'Details'; if (!sections.includes(s)) sections.push(s); });
    const types = sv.client_types && sv.client_types.length ? sv.client_types.map((k) => (S.meta.client_types.find((t) => t.key === k) || {}).name || k).join(', ') : 'Everyone';
    const groups = {};
    sv.documents.forEach((d) => { const g = d.category || 'Other'; (groups[g] = groups[g] || []).push(d); });
    return `<div class="card" style="margin-bottom:14px"><div class="card-title"><span>${esc(sv.name)} ${sv.active ? pill('Taking applications', 'ok') : pill('Switched off')} ${sv.public ? '' : pill('Not on the public portal')}</span>
        ${isAdmin ? `<span class="btn-row"><button class="btn btn-sm" data-act="edit-service">Edit</button><button class="btn btn-sm" data-act="copy-service">Duplicate</button><button class="btn btn-sm" style="color:#b42318" data-act="delete-service">Delete</button></span>` : ''}</div>
        <p class="muted small">${esc(sv.summary || '')}</p>
        <div class="small" style="margin-top:8px;line-height:1.9"><span class="muted">For:</span> ${esc(types)} · <span class="muted">Turnaround:</span> ${esc(sv.turnaround || '—')} · <span class="muted">Credit check consent:</span> ${sv.needs_credit_consent ? 'asked' : 'not asked'} · <span class="muted">Goes to banks:</span> ${sv.goes_to_banks ? 'yes' : 'no'} · <a class="link small" href="/client/#/apply/${esc(sv.slug)}" target="_blank" rel="noopener">Open on the portal ↗</a></div></div>
      <div class="card" style="margin-bottom:14px"><div class="card-title"><span>Questions <span class="muted small">(${sv.fields.length})</span></span>${isAdmin ? '<button class="btn btn-sm btn-primary" data-act="new-field">+ Add question</button>' : ''}</div>
        ${sections.map((sec) => `<div style="margin-top:10px"><div class="small strong" style="color:var(--maroon);text-transform:uppercase;letter-spacing:.05em;font-size:11px;margin-bottom:4px">${esc(sec)}</div>
          ${sv.fields.filter((f) => (f.section || 'Details') === sec).map((f) => `<div style="display:flex;gap:10px;justify-content:space-between;align-items:flex-start;padding:8px 0;border-top:1px solid #f1ede9">
            <div style="min-width:0"><span class="strong">${esc(f.label)}</span>${f.required ? ' <span style="color:var(--maroon)">*</span>' : ''} ${pill(S.meta.field_types[f.type] || f.type)}${f.maps_to ? ' ' + pill('→ deal: ' + (S.meta.maps[f.maps_to] || f.maps_to), 'brand') : ''}
              ${f.options && f.options.length && !['yesno'].includes(f.type) ? `<div class="muted small">${esc(f.options.join(' · '))}</div>` : ''}${ruleText(f)}</div>
            ${isAdmin ? `<span style="white-space:nowrap"><a class="link small" data-fmove="${f.id},-1">▲</a> <a class="link small" data-fmove="${f.id},1">▼</a> · <a class="link small" data-fedit="${f.id}">Edit</a> · <a class="link small" style="color:#b42318" data-fdel="${f.id}">Delete</a></span>` : ''}</div>`).join('')}</div>`).join('') || '<p class="muted small">No questions yet.</p>'}</div>
      <div class="card" style="margin-bottom:14px"><div class="card-title"><span>Required documents <span class="muted small">(${sv.documents.length})</span></span>${isAdmin ? '<button class="btn btn-sm btn-primary" data-act="new-doc">+ Add document</button>' : ''}</div>
        ${Object.entries(groups).map(([g, ds]) => `<div style="margin-top:10px"><div class="small strong" style="color:var(--maroon);text-transform:uppercase;letter-spacing:.05em;font-size:11px;margin-bottom:4px">${esc(g)}</div>
          ${ds.map((d) => `<div style="display:flex;gap:10px;justify-content:space-between;align-items:flex-start;padding:8px 0;border-top:1px solid #f1ede9">
            <div style="min-width:0"><span class="strong">${esc(d.name)}</span> ${d.required ? '' : pill('optional')} ${d.multiple ? pill('several files') : ''} ${d.max_age_days ? pill('max ' + d.max_age_days + ' days old') : ''}
              ${d.description ? `<div class="muted small">${esc(d.description)}</div>` : ''}${ruleText(d)}</div>
            ${isAdmin ? `<span style="white-space:nowrap"><a class="link small" data-dmove="${d.id},-1">▲</a> <a class="link small" data-dmove="${d.id},1">▼</a> · <a class="link small" data-dedit="${d.id}">Edit</a> · <a class="link small" style="color:#b42318" data-ddel="${d.id}">Delete</a></span>` : ''}</div>`).join('')}</div>`).join('') || '<p class="muted small">No documents for this service.</p>'}</div>
      ${previewHtml(sv)}`;
  }

  // Live preview: pick a kind of client and a few answers, see exactly what that client would get.
  function previewHtml(sv) {
    const p = S.preview;
    const choiceFields = sv.fields.filter((f) => (f.options || []).length && ['radio', 'select', 'yesno'].includes(f.type) && sv.fields.concat(sv.documents).some((x) => (x.show_if || []).some((r) => r.field === f.key)));
    const fs = sv.fields.filter((f) => applies(f, p.answers, p.type || null));
    const ds = sv.documents.filter((d) => applies(d, p.answers, p.type || null));
    return `<div class="card"><div class="card-title"><span>Preview — what a client sees</span></div>
      <div class="grid grid-2" style="gap:10px"><div><label class="small muted">Kind of client</label><select class="inp" data-pv="type"><option value="">Not chosen</option>${S.meta.client_types.map((t) => `<option value="${esc(t.key)}" ${p.type === t.key ? 'selected' : ''}>${esc(t.name)}</option>`).join('')}</select></div>
      ${choiceFields.map((f) => `<div><label class="small muted">${esc(f.label)}</label><select class="inp" data-pv="${esc(f.key)}"><option value="">—</option>${f.options.map((o) => `<option ${p.answers[f.key] === o ? 'selected' : ''}>${esc(o)}</option>`).join('')}</select></div>`).join('')}</div>
      <div class="grid grid-2" style="margin-top:14px;gap:14px"><div><div class="small strong">${fs.length} questions</div><ol class="small" style="margin:6px 0 0;padding-left:18px;line-height:1.7">${fs.map((f) => `<li>${esc(f.label)}</li>`).join('')}</ol></div>
      <div><div class="small strong">${ds.length} documents</div><ol class="small" style="margin:6px 0 0;padding-left:18px;line-height:1.7">${ds.map((d) => `<li>${esc(d.name)}${d.required ? '' : ' <span class="muted">(optional)</span>'}</li>`).join('')}</ol></div></div></div>`;
  }

  function typesHtml() {
    return `<div class="card flush"><div class="card-title" style="padding:16px 20px 0"><span>Kinds of client <span class="muted small">— chosen when someone registers on the portal</span></span>${isAdmin ? '<button class="btn btn-sm btn-primary" data-act="new-type">+ Add</button>' : ''}</div>
      <div class="tbl-wrap"><table class="tbl"><thead><tr><th style="width:60px"></th><th>Name</th><th>Asks for a registered name</th><th>Applies for others</th><th>Status</th><th></th></tr></thead><tbody>
      ${S.meta.client_types.map((t, i) => `<tr><td>${isAdmin ? `<a class="link small" data-tmove="${i},-1">▲</a> <a class="link small" data-tmove="${i},1">▼</a>` : ''}</td><td><span class="strong">${esc(t.name)}</span><div class="muted small">${esc(t.description || '')}</div></td>
        <td>${t.is_business ? 'Yes' : '—'}</td><td>${t.is_partner ? 'Yes — enters their client\'s details' : '—'}</td><td>${t.active ? pill('Active', 'ok') : pill('Off')}</td>
        <td style="white-space:nowrap">${isAdmin ? `<a class="link small" data-tedit="${t.id}">Edit</a> · <a class="link small" style="color:#b42318" data-tdel="${t.id}">Delete</a>` : ''}</td></tr>`).join('')}</tbody></table></div></div>`;
  }
  function banksHtml() {
    return `<div class="card flush"><div class="card-title" style="padding:16px 20px 0"><span>Banks you submit to</span>${isAdmin ? '<button class="btn btn-sm btn-primary" data-act="new-bank">+ Add bank</button>' : ''}</div>
      <div class="tbl-wrap"><table class="tbl"><thead><tr><th style="width:60px"></th><th>Bank</th><th>Contact</th><th>Status</th><th></th></tr></thead><tbody>
      ${S.meta.banks.map((b, i) => `<tr><td>${isAdmin ? `<a class="link small" data-bmove="${i},-1">▲</a> <a class="link small" data-bmove="${i},1">▼</a>` : ''}</td>
        <td><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:${esc(b.color || '#86660f')};margin-right:8px"></span><span class="strong">${esc(b.name)}</span></td>
        <td class="small">${esc(b.contact_name || '')}${b.contact_email ? ' · ' + esc(b.contact_email) : ''}${b.contact_phone ? ' · ' + esc(b.contact_phone) : ''}</td><td>${b.active ? pill('Active', 'ok') : pill('Off')}</td>
        <td style="white-space:nowrap">${isAdmin ? `<a class="link small" data-bedit="${b.id}">Edit</a> · <a class="link small" style="color:#b42318" data-bdel="${b.id}">Delete</a>` : ''}</td></tr>`).join('')}</tbody></table></div></div>`;
  }

  // ---- editors ----
  async function editService(sv, copy = false) {
    const out = await app.form({ title: copy ? 'Duplicate ' + sv.name : sv ? 'Edit ' + sv.name : 'New service', wide: true,
      intro: copy ? 'A copy with the same questions and documents — then change what is different.' : sv ? '' : 'Start empty, or copy an existing service to start from its form.',
      fields: [{ name: 'name', label: 'Name', value: copy ? sv.name + ' (copy)' : sv?.name, required: true },
        { name: 'summary', label: 'One-line summary (on the service card)', value: sv?.summary },
        { name: 'description', label: 'Description', type: 'textarea', rows: 3, value: sv?.description },
        { name: 'turnaround', label: 'Turnaround (e.g. "Within 48 hours")', value: sv?.turnaround, half: true },
        { name: 'icon', label: 'Icon', type: 'select', half: true, value: sv?.icon || 'home', options: ['home', 'calculator', 'shield', 'payments', 'wallet', 'building', 'courses', 'user', 'file'].map((x) => ({ value: x, label: x })) },
        ...(!sv && !copy ? [{ name: 'copy_from', label: 'Start from', type: 'select', value: '', options: [{ value: '', label: 'An empty form' }, ...S.meta.services.map((s) => ({ value: s.id, label: 'A copy of ' + s.name }))] }] : []),
        { name: 'needs_credit_consent', label: 'Ask for credit check consent', type: 'checkbox', value: sv ? sv.needs_credit_consent : true, half: true },
        { name: 'goes_to_banks', label: 'Goes to banks (offers)', type: 'checkbox', value: sv ? sv.goes_to_banks : true, half: true },
        { name: 'active', label: 'Taking applications', type: 'checkbox', value: sv ? sv.active : true, half: true },
        { name: 'public', label: 'Show on the public portal', type: 'checkbox', value: sv ? sv.public : true, half: true },
        ...ctFields(sv?.client_types)],
      onSubmit: (v) => {
        const body = { name: v.name, summary: v.summary, description: v.description, turnaround: v.turnaround, icon: v.icon, needs_credit_consent: v.needs_credit_consent, goes_to_banks: v.goes_to_banks, active: v.active, public: v.public, client_types: ctValues(v) };
        if (copy) body.copy_from = sv.id; else if (v.copy_from) body.copy_from = v.copy_from;
        return app.api(sv && !copy ? '/intake/services/' + sv.id : '/intake/services', { method: sv && !copy ? 'PUT' : 'POST', body });
      } });
    if (out) { app.toast('Service saved'); load(out.id); }
  }
  async function editField(f) {
    const sv = S.service;
    const sections = [...new Set(sv.fields.map((x) => x.section).filter(Boolean))];
    const out = await app.form({ title: f ? 'Edit question' : 'Add a question', wide: true,
      fields: [{ name: 'label', label: 'Question', value: f?.label, required: true },
        { name: 'type', label: 'Kind of answer', type: 'select', half: true, value: f?.type || 'text', options: Object.entries(S.meta.field_types).map(([value, label]) => ({ value, label })) },
        { name: 'section', label: 'Step / section', half: true, value: f?.section || sections[0] || 'Details', hint: 'Existing: ' + (sections.join(', ') || '—') },
        { name: 'options', label: 'Choices (one per line — for drop-down, buttons and tick lists)', type: 'lines', rows: 4, value: f?.options || [] },
        { name: 'required', label: 'Must be answered', type: 'checkbox', value: f ? f.required : false, half: true },
        { name: 'half', label: 'Half width (two side by side)', type: 'checkbox', value: f ? f.width === 'half' : false, half: true },
        { name: 'help', label: 'Help text under the question', value: f?.help },
        { name: 'placeholder', label: 'Placeholder', value: f?.placeholder, half: true },
        { name: 'maps_to', label: 'Copy the answer onto the deal as', type: 'select', half: true, value: f?.maps_to || '', options: [{ value: '', label: '—' }, ...Object.entries(S.meta.maps).map(([value, label]) => ({ value, label }))] },
        { name: 'key', label: 'Key (used in rules)', value: f?.key, hint: f ? 'Changing it updates the rules that use it.' : 'Leave blank to make one from the question.', half: true },
        ...ruleFields(f, f?.key), ...ctFields(f?.client_types)],
      onSubmit: (v) => app.api(f ? `/intake/services/${sv.id}/fields/${f.id}` : `/intake/services/${sv.id}/fields`, { method: f ? 'PUT' : 'POST',
        body: { label: v.label, type: v.type, section: v.section, options: v.options, required: v.required, width: v.half ? 'half' : 'full', help: v.help, placeholder: v.placeholder, maps_to: v.maps_to, key: v.key, show_if: ruleValues(v), client_types: ctValues(v) } }) });
    if (out) { app.toast('Question saved'); S.service = out; S.meta = await app.api('/intake'); render(); }
  }
  async function editDoc(d) {
    const sv = S.service;
    const out = await app.form({ title: d ? 'Edit document' : 'Add a required document', wide: true,
      fields: [{ name: 'name', label: 'Document', value: d?.name, required: true },
        { name: 'description', label: 'What exactly to send', type: 'textarea', rows: 2, value: d?.description },
        { name: 'category', label: 'Group', type: 'select', half: true, value: d?.category || 'Identity & FICA', options: S.meta.categories.map((c) => ({ value: c, label: c })) },
        { name: 'max_age_days', label: 'Not older than (days)', type: 'number', half: true, value: d?.max_age_days },
        { name: 'required', label: 'Required', type: 'checkbox', value: d ? d.required : true, half: true },
        { name: 'multiple', label: 'Several files allowed', type: 'checkbox', value: d ? d.multiple : false, half: true },
        ...ruleFields(d, null), ...ctFields(d?.client_types)],
      onSubmit: (v) => app.api(d ? `/intake/services/${sv.id}/documents/${d.id}` : `/intake/services/${sv.id}/documents`, { method: d ? 'PUT' : 'POST',
        body: { name: v.name, description: v.description, category: v.category, max_age_days: v.max_age_days, required: v.required, multiple: v.multiple, show_if: ruleValues(v), client_types: ctValues(v) } }) });
    if (out) { app.toast('Document saved'); S.service = out; S.meta = await app.api('/intake'); render(); }
  }
  async function editType(t) {
    const out = await app.form({ title: t ? 'Edit ' + t.name : 'Add a kind of client',
      fields: [{ name: 'name', label: 'Name', value: t?.name, required: true }, { name: 'description', label: 'Short description (shown when registering)', value: t?.description },
        { name: 'is_business', label: 'Asks for a registered name and number', type: 'checkbox', value: t?.is_business },
        { name: 'is_partner', label: 'Applies for other people (enters their client\'s details)', type: 'checkbox', value: t?.is_partner },
        { name: 'active', label: 'Can register as this', type: 'checkbox', value: t ? t.active : true }],
      onSubmit: (v) => app.api(t ? '/intake/client-types/' + t.id : '/intake/client-types', { method: t ? 'PUT' : 'POST', body: v }) });
    if (out) { app.toast('Saved'); S.meta = out; render(); }
  }
  async function editBank(b) {
    const out = await app.form({ title: b ? 'Edit ' + b.name : 'Add a bank',
      fields: [{ name: 'name', label: 'Bank', value: b?.name, required: true }, { name: 'color', label: 'Colour', type: 'color', value: b?.color || '#86660f', half: true },
        { name: 'active', label: 'Active', type: 'checkbox', value: b ? b.active : true, half: true },
        { name: 'contact_name', label: 'Contact person', value: b?.contact_name }, { name: 'contact_email', label: 'Contact email', type: 'email', value: b?.contact_email, half: true },
        { name: 'contact_phone', label: 'Contact phone', value: b?.contact_phone, half: true }],
      onSubmit: (v) => app.api(b ? '/intake/banks/' + b.id : '/intake/banks', { method: b ? 'PUT' : 'POST', body: v }) });
    if (out) { app.toast('Saved'); S.meta = out; render(); }
  }
  async function move(type, list, idx, dir) {
    const ids = list.map((x) => x.id);
    const j = idx + dir;
    if (j < 0 || j >= ids.length) return;
    [ids[idx], ids[j]] = [ids[j], ids[idx]];
    await app.run(() => app.api('/intake/order', { method: 'PUT', body: { type, ids } }));
    await load(S.service?.id);
  }

  el.addEventListener('change', (e) => {
    const k = e.target.dataset.pv;
    if (k === undefined) return;
    if (k === 'type') S.preview.type = e.target.value; else S.preview.answers[k] = e.target.value;
    render();
  });
  el.addEventListener('click', async (e) => {
    const t = e.target.closest('[data-tab],[data-pick],[data-act],[data-fedit],[data-fdel],[data-fmove],[data-dedit],[data-ddel],[data-dmove],[data-svmove],[data-tedit],[data-tdel],[data-tmove],[data-bedit],[data-bdel],[data-bmove]');
    if (!t) return;
    const d = t.dataset, sv = S.service;
    if (d.tab) { S.tab = d.tab; history.replaceState(null, '', d.tab === 'banks' ? '#banks' : location.pathname); return render(); }
    if (d.pick) { S.preview = { type: '', answers: {} }; S.service = await app.api('/intake/services/' + d.pick); return render(); }
    if (d.act === 'new-service') return editService(null);
    if (d.act === 'edit-service') return editService(sv);
    if (d.act === 'copy-service') return editService(sv, true);
    if (d.act === 'delete-service') {
      if (!(await sure(app, 'Delete ' + sv.name + '?', sv.applications_count ? 'Clients have applied for it, so it will be switched off (their applications keep their history).' : 'Its questions and documents are deleted too.', sv.applications_count ? 'Switch off' : 'Delete'))) return;
      const r = await app.run(() => app.api('/intake/services/' + sv.id, { method: 'DELETE' }));
      if (r) { app.toast(r.message || 'Deleted'); S.service = null; load(r.archived ? sv.id : null); }
      return;
    }
    if (d.act === 'new-field') return editField(null);
    if (d.act === 'new-doc') return editDoc(null);
    if (d.act === 'new-type') return editType(null);
    if (d.act === 'new-bank') return editBank(null);
    if (d.fedit) return editField(sv.fields.find((x) => x.id === +d.fedit));
    if (d.dedit) return editDoc(sv.documents.find((x) => x.id === +d.dedit));
    if (d.tedit) return editType(S.meta.client_types.find((x) => x.id === +d.tedit));
    if (d.bedit) return editBank(S.meta.banks.find((x) => x.id === +d.bedit));
    if (d.fdel) {
      const f = sv.fields.find((x) => x.id === +d.fdel);
      if (!(await sure(app, 'Delete the question "' + f.label + '"?', 'Answers already given stay on submitted applications.', 'Delete'))) return;
      const r = await app.run(() => app.api(`/intake/services/${sv.id}/fields/${f.id}`, { method: 'DELETE' }), 'Question deleted');
      if (r) { S.service = r; render(); }
      return;
    }
    if (d.ddel) {
      const x = sv.documents.find((y) => y.id === +d.ddel);
      if (!(await sure(app, 'Delete "' + x.name + '"?', 'Clients who already uploaded it keep their files.', 'Delete'))) return;
      const r = await app.run(() => app.api(`/intake/services/${sv.id}/documents/${x.id}`, { method: 'DELETE' }), 'Document deleted');
      if (r) { S.service = r; render(); }
      return;
    }
    if (d.tdel) { if (await sure(app, 'Delete this kind of client?', 'If clients registered as it, it is switched off instead.', 'Delete')) { const r = await app.run(() => app.api('/intake/client-types/' + d.tdel, { method: 'DELETE' })); if (r) { S.meta = r; render(); } } return; }
    if (d.bdel) { if (await sure(app, 'Delete this bank?', 'If applications went to it, it is switched off instead.', 'Delete')) { const r = await app.run(() => app.api('/intake/banks/' + d.bdel, { method: 'DELETE' })); if (r) { S.meta = r; render(); } } return; }
    const mv = (val) => val.split(',').map(Number);
    if (d.fmove) { const [id, dir] = mv(d.fmove); return move('fields', sv.fields, sv.fields.findIndex((x) => x.id === id), dir); }
    if (d.dmove) { const [id, dir] = mv(d.dmove); return move('documents', sv.documents, sv.documents.findIndex((x) => x.id === id), dir); }
    if (d.svmove) { const [i, dir] = mv(d.svmove); return move('services', S.meta.services, i, dir); }
    if (d.tmove) { const [i, dir] = mv(d.tmove); return move('client_types', S.meta.client_types, i, dir); }
    if (d.bmove) { const [i, dir] = mv(d.bmove); return move('banks', S.meta.banks, i, dir); }
  });
  await load();
}

// =====================================================================================================================
// Client Applications inbox
// =====================================================================================================================
export async function mountApplications(el, app) {
  const S = { rows: [], statuses: {}, status: '', search: '', attention: false, late: {}, links: null };
  const me = (await app.me()).user;
  const boss = ['admin', 'branch_manager'].includes(me.role);
  async function load() {
    const q = new URLSearchParams();
    if (S.status) q.set('status', S.status);
    if (S.search) q.set('search', S.search);
    if (S.attention) q.set('attention', '1');
    const [r, sla] = await Promise.all([app.run(() => app.api('/applications?' + q)), app.api('/sla').catch(() => null)]);
    S.late = {};
    (sla ? sla.breaches : []).forEach((b) => { (S.late[b.application_id] = S.late[b.application_id] || []).push(b); });
    S.unassigned = sla ? sla.totals.unassigned : 0;
    S.mode = sla ? sla.assignment_mode : 'auto';
    if (r) { S.rows = r.data; S.statuses = r.statuses; render(); }
  }
  function render() {
    const counts = { todo: S.rows.reduce((t, r) => t + r.to_check, 0), unread: S.rows.reduce((t, r) => t + r.unread, 0) };
    const overdue = Object.values(S.late).reduce((t, x) => t + x.length, 0);
    el.innerHTML = `<div class="btn-row" style="margin-bottom:14px"><button class="btn btn-primary" data-act="invite">+ Send a client an application link</button><button class="btn" data-act="links">${S.links ? 'Hide' : 'My'} application links</button><a class="btn" href="./Performance.html">Service levels</a></div>
      ${S.links ? linksHtml() : ''}
      <div class="grid grid-4" style="margin-bottom:16px">
        <div class="card"><div class="muted small">Applications</div><div style="font-size:24px;font-weight:800">${S.rows.length}</div><div class="muted small">${S.unassigned ? `<span style="color:#b42318;font-weight:700">${S.unassigned} unassigned</span> · ` : ''}assignment: ${S.mode === 'manual' ? 'manual' : 'round robin'}</div></div>
        <div class="card"><div class="muted small">Documents to check</div><div style="font-size:24px;font-weight:800;color:var(--maroon)">${counts.todo}</div></div>
        <div class="card"><div class="muted small">Unread client messages</div><div style="font-size:24px;font-weight:800">${counts.unread}</div></div>
        <div class="card"><div class="muted small">Overdue (service levels)</div><div style="font-size:24px;font-weight:800;color:${overdue ? '#b42318' : 'inherit'}">${overdue}</div></div></div>
      <div class="toolbar"><input class="inp" style="max-width:300px" placeholder="Search reference, name or email…" value="${esc(S.search)}" data-f="search">
        <select class="sel" data-f="status"><option value="">Every status</option>${Object.entries(S.statuses).filter(([k]) => k !== 'draft').map(([k, l]) => `<option value="${k}" ${S.status === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>
        <label class="small" style="display:flex;gap:6px;align-items:center"><input type="checkbox" data-f="attention" ${S.attention ? 'checked' : ''}> Needs my attention</label></div>
      <div class="card flush"><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Reference</th><th>Applicant</th><th>Service</th><th>Stage</th><th>Consultant</th><th>To do</th><th>Received</th></tr></thead><tbody>
        ${S.rows.length ? S.rows.map((r) => `<tr class="click" data-deal="${r.deal_id || ''}"><td class="strong">${esc(r.reference)}</td>
          <td><span class="strong">${esc(r.applicant)}</span><div class="muted small">${esc(r.client_type || '')}${r.via ? ' · via ' + esc(r.via) : ''}</div></td><td>${esc(r.service)}</td>
          <td>${pill(r.status_label, STATUS_TONE[r.status])}<div class="muted small">${esc(r.stage || '')}</div></td><td class="small">${r.consultant ? esc(r.consultant) : '<span style="color:#b42318;font-weight:700">Unassigned</span>'}${boss ? `<div><a class="link small" data-assign="${r.id}">${r.consultant ? 'Reassign' : 'Assign'}</a></div>` : ''}</td>
          <td style="white-space:nowrap">${r.to_check ? pill(r.to_check + ' to check', 'info') + ' ' : ''}${r.unread ? pill(r.unread + ' new message' + (r.unread === 1 ? '' : 's'), 'warn') + ' ' : ''}${r.outstanding ? `<span class="muted small">${r.outstanding} outstanding</span>` : ''}${(S.late[r.id] || []).map((b) => `<div class="small" style="color:#b42318;font-weight:600">⏱ ${esc(b.what)} · ${b.overdue_hours}h late</div>`).join('')}</td>
          <td class="muted small" style="white-space:nowrap">${day(r.submitted_at)}</td></tr>`).join('') : '<tr><td colspan="7" class="empty">No applications yet. They appear here as soon as a client submits on the portal.</td></tr>'}
      </tbody></table></div></div>`;
  }
  let t;
  el.addEventListener('input', (e) => { if (e.target.dataset.f === 'search') { clearTimeout(t); t = setTimeout(() => { S.search = e.target.value.trim(); load(); }, 300); } });
  el.addEventListener('change', (e) => { const f = e.target.dataset.f; if (f === 'status') { S.status = e.target.value; load(); } if (f === 'attention') { S.attention = e.target.checked; load(); } });
  function linksHtml() {
    return `<div class="card flush" style="margin-bottom:16px"><div class="card-title" style="padding:16px 20px 0"><span>Application links ${boss ? '(everyone)' : '(mine)'}</span></div>
      <div class="tbl-wrap"><table class="tbl"><thead><tr><th>Client</th><th>Service</th><th>Consultant</th><th>Status</th><th></th></tr></thead><tbody>
      ${S.links.data.length ? S.links.data.map((l) => `<tr><td><span class="strong">${esc(l.client_name || '—')}</span><div class="muted small">${esc(l.client_email || '')} ${esc(l.client_phone || '')}</div></td><td>${esc(l.service)}</td><td class="small">${esc(l.consultant || '')}</td>
        <td class="small">${l.application ? pill('Applied · ' + l.application, 'ok') : l.expired ? pill('Expired') : l.opened ? pill('Opened ' + l.opened + '×', 'info') : pill('Not opened yet')}${l.emailed_at ? `<div class="muted small">emailed ${day(l.emailed_at)}</div>` : ''}</td>
        <td style="white-space:nowrap"><a class="link small" data-copy="${esc(l.url)}">Copy link</a>${l.client_phone ? ` · <a class="link small" target="_blank" rel="noopener" href="https://wa.me/${esc(String(l.client_phone).replace(/\D/g, '').replace(/^0/, '27'))}?text=${encodeURIComponent('Here is your personal link to start your ' + l.service + ' application: ' + l.url)}">WhatsApp</a>` : ''}</td></tr>`).join('') : '<tr><td colspan="5" class="empty">No links yet.</td></tr>'}</tbody></table></div></div>`;
  }
  async function copy(text) {
    try { await navigator.clipboard.writeText(text); app.toast('Link copied — paste it into WhatsApp, SMS or email'); } catch (e) { app.toast('Copy this link: ' + text); }
  }
  el.addEventListener('click', async (e) => {
    const t = e.target.closest('[data-act],[data-assign],[data-copy]');
    if (t) {
      e.stopPropagation();
      if (t.dataset.copy) return copy(t.dataset.copy);
      if (t.dataset.act === 'links') { S.links = S.links ? null : await app.api('/invites'); return render(); }
      if (t.dataset.act === 'invite') return invite(app, async (res) => { S.links = await app.api('/invites'); render(); return res; });
      if (t.dataset.assign) { const row = S.rows.find((x) => x.id === +t.dataset.assign); if (await assign(app, row.id, row.consultant)) load(); return; }
    }
    const tr = e.target.closest('tr[data-deal]');
    if (tr && tr.dataset.deal) location.href = '/sales/DealDetail.html?id=' + tr.dataset.deal + '#application';
  });
  await load();
}

/** Give an application to a consultant (or take it away); both are notified. */
export async function assign(app, applicationId, current) {
  const people = (await app.api('/workload/consultants')).data;
  const out = await app.form({ title: current ? 'Reassign this application' : 'Assign this application', intro: current ? 'Now with ' + current + '. Both consultants are notified.' : 'The consultant is notified straight away.',
    fields: [{ name: 'staff_id', label: 'Consultant', type: 'select', required: true, value: '', options: [{ value: '', label: 'Choose…' }, ...people.map((p) => ({ value: p.id, label: p.name + ' — ' + p.open + ' open' + (p.available ? '' : ' (on leave)') }))] },
      { name: 'reason', label: 'Reason (optional, they see it)', value: current ? 'Out of office' : '' }],
    onSubmit: (v) => app.api('/applications/' + applicationId + '/assign', { method: 'POST', body: v }) });
  if (out) app.toast(out.consultant ? 'Now with ' + out.consultant : 'Saved');
  return out;
}

/** A personal application link for one client: emailed by the system and/or copied for WhatsApp. */
export async function invite(app, after) {
  const [{ services }, me] = await Promise.all([app.api('/invites'), app.me()]);
  const boss = ['admin', 'branch_manager'].includes(me.user.role);
  const people = boss ? (await app.api('/workload/consultants')).data : [];
  const res = await app.form({ title: 'Send a client an application link', wide: true,
    intro: 'The client gets a branded email with a button that opens this service. When they submit, the application comes straight to ' + (boss ? 'the consultant you choose' : 'you') + '. You can also copy the link for WhatsApp.',
    fields: [{ name: 'service_id', label: 'Service', type: 'select', required: true, value: services[0] && services[0].id, options: services.map((s) => ({ value: s.id, label: s.name })) },
      ...(boss ? [{ name: 'staff_id', label: 'Comes back to', type: 'select', value: me.user.staff_id || '', options: [{ value: '', label: 'Me' }, ...people.map((p) => ({ value: p.id, label: p.name }))] }] : []),
      { name: 'client_name', label: 'Client name', half: true }, { name: 'client_phone', label: 'Client cell (for WhatsApp)', half: true },
      { name: 'client_email', label: 'Client email', type: 'email' },
      { name: 'note', label: 'Personal note in the email (optional)', type: 'textarea', rows: 2 },
      { name: 'send', label: 'Email the link to the client now', type: 'checkbox', value: true }],
    onSubmit: (v) => app.api('/invites', { method: 'POST', body: { ...v, staff_id: v.staff_id || null } }) });
  if (!res) return null;
  const wa = res.client_phone ? 'https://wa.me/' + String(res.client_phone).replace(/\D/g, '').replace(/^0/, '27') + '?text=' + encodeURIComponent('Hi ' + (res.client_name || '').split(' ')[0] + ', here is your personal link to start your ' + res.service + ' application: ' + res.url) : null;
  await app.form({ title: res.emailed_at ? 'Sent to ' + res.client_email : 'Link ready', intro: 'Copy it into WhatsApp, SMS or your own email. It stays valid for 60 days.',
    fields: [{ name: 'url', label: 'Personal application link', value: res.url }], submitLabel: 'Copy link',
    onSubmit: async () => { try { await navigator.clipboard.writeText(res.url); app.toast('Link copied'); } catch (e) { /* the field can be copied by hand */ } return true; } });
  if (wa) app.toast('WhatsApp it from "My application links"');
  return after ? after(res) : res;
}

// =====================================================================================================================
// On a deal: the client's application and the bank submissions
// =====================================================================================================================
export async function mountDealPanel(el, app, dealId) {
  const S = { app: null, subs: null, late: [] };
  const boss = ['admin', 'branch_manager'].includes((await app.me()).user.role);
  async function load() {
    const [a, s, sla] = await Promise.all([app.api('/deals/' + dealId + '/application').catch(() => null), app.api('/deals/' + dealId + '/submissions').catch(() => null), app.api('/sla').catch(() => null)]);
    S.app = a; S.subs = s; S.late = sla ? sla.breaches.filter((b) => String(b.deal_id) === String(dealId)) : [];
    render();
    if (location.hash === '#application' && !S.scrolled) { S.scrolled = true; el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
  }
  function render() {
    el.innerHTML = (S.app ? appHtml(S.app) : '') + (S.subs ? subsHtml(S.subs) : '');
  }
  function appHtml(a) {
    const todo = a.documents.filter((d) => d.status === 'uploaded').length;
    const c = a.client;
    return `<div class="card" style="margin-bottom:16px" id="application"><div class="card-title"><span>Client application <span class="muted small">${esc(a.reference)} · ${esc(a.service)}</span> ${pill(a.status_label, STATUS_TONE[a.status])}</span>
        <span class="btn-row">${boss ? `<button class="btn btn-sm" data-act="reassign">${a.consultant ? 'Reassign' : 'Assign'}</button>` : ''}<button class="btn btn-sm" data-act="request">Ask for a document</button></span></div>
      <div class="small" style="margin-bottom:8px">Consultant: ${a.consultant ? '<span class="strong">' + esc(a.consultant) + '</span>' : '<span style="color:#b42318;font-weight:700">Unassigned</span>'}${a.invited ? ' · came from their personal link' : ''}</div>
      ${S.late.map((b) => `<div class="small" style="color:#b42318;font-weight:600;margin-bottom:4px">⏱ Overdue: ${esc(b.what)} (${b.overdue_hours}h past the target)</div>`).join('')}
      ${c ? `<div class="small" style="margin-bottom:12px">${c.partner ? `Sent by <span class="strong">${esc(c.organisation || c.name)}</span> (${esc(c.type || '')}) for <span class="strong">${esc(a.answers.find((x) => x.label.startsWith("Your client's full")) ? a.answers.find((x) => x.label.startsWith("Your client's full")).value : 'their client')}</span>` : `<span class="strong">${esc(c.name)}</span> · ${esc(c.type || '')}`} · <a class="link" href="mailto:${esc(c.email)}">${esc(c.email)}</a>${c.phone ? ' · ' + esc(c.phone) : ''}
        <span class="muted"> · consents: ${['popia', 'declaration', 'credit_check'].filter((k) => a.consents && a.consents[k]).map((k) => ({ popia: 'POPIA', declaration: 'declaration', credit_check: 'credit check' }[k])).join(', ') || '—'}${a.consents && a.consents.at ? ' (' + when(a.consents.at) + ')' : ''}</span></div>` : ''}
      <div class="grid grid-2" style="align-items:start;gap:18px">
        <div><div class="small strong" style="margin-bottom:6px">Documents ${todo ? pill(todo + ' to check', 'info') : ''}</div>
          ${a.documents.map((d) => `<div style="padding:9px 0;border-top:1px solid #f1ede9"><div style="display:flex;justify-content:space-between;gap:8px;align-items:flex-start">
              <span class="small"><span class="strong">${esc(d.name)}</span>${d.required ? '' : ' <span class="muted">(optional)</span>'}${d.requested ? ' <span class="muted">· asked for</span>' : ''}</span>${pill(d.status_label, DOC_TONE[d.status])}</div>
            ${d.files.map((f) => `<div class="small" style="margin-top:4px">📎 <a class="link" href="${esc(f.url)}" target="_blank" rel="noopener">${esc(f.name)}</a> <span class="muted">${when(f.at)}</span></div>`).join('')}
            ${d.review_note ? `<div class="small" style="color:#b42318;margin-top:3px">${esc(d.review_note)}</div>` : ''}
            <div class="small" style="margin-top:5px">${d.files.length && d.status !== 'accepted' ? `<a class="link" data-doc="${d.id}" data-st="accepted">Accept</a> · <a class="link" data-doc="${d.id}" data-st="rejected">Ask again</a> · ` : ''}${d.status !== 'waived' && d.status !== 'accepted' ? `<a class="link" data-doc="${d.id}" data-st="waived">Not needed</a>` : `<a class="link" data-doc="${d.id}" data-st="outstanding">Reopen</a>`}${d.requested && !d.files.length ? ` · <a class="link" style="color:#b42318" data-undoc="${d.id}">Remove</a>` : ''}</div></div>`).join('') || '<p class="muted small">No documents for this service.</p>'}</div>
        <div><div class="small strong" style="margin-bottom:6px">Messages with the client</div>
          <div style="max-height:320px;overflow-y:auto;display:grid;gap:8px;padding:2px" id="bp-thread">${a.messages.map((m) => `<div style="max-width:88%;padding:8px 12px;border-radius:12px;font-size:13px;white-space:pre-line;${m.from_client ? 'background:#f4f1ea' : 'margin-left:auto;background:var(--maroon);color:#fff'}">${esc(m.body)}<div style="font-size:11px;opacity:.75;margin-top:3px">${esc(m.from_client ? (c ? c.name : 'Client') : m.name)} · ${when(m.at)}</div></div>`).join('') || '<p class="muted small">No messages yet. The client is emailed when you write.</p>'}</div>
          <form data-form="msg" style="margin-top:8px;display:grid;gap:6px"><textarea class="inp" rows="2" name="body" placeholder="Write to the client…"></textarea><button class="btn btn-sm btn-primary">Send</button></form>
          <details style="margin-top:14px"><summary class="small strong" style="cursor:pointer">Application answers</summary><div class="small" style="margin-top:8px;line-height:1.8">${a.answers.map((x) => `<div><span class="muted">${esc(x.label)}:</span> ${esc(x.value)}</div>`).join('')}</div></details></div></div></div>`;
  }
  function subsHtml(s) {
    const d = s.deal;
    return `<div class="card" style="margin-bottom:16px" id="banks"><div class="card-title"><span>Bank submissions ${d.accepted_bank ? pill('Accepted: ' + d.accepted_bank + ' — ' + rand(d.approved_amount), 'ok') : ''}</span><button class="btn btn-sm btn-primary" data-act="submit">+ Submit to banks</button></div>
      <div class="muted small" style="margin-bottom:8px">Loan requested ${rand(d.loan_amount)}${d.purchase_price ? ' · price ' + rand(d.purchase_price) : ''}. Recording an approval moves the deal to "Loan amount approved"; accepting an offer puts the approved amount on the deal (the value the origination fee is worked out on).</div>
      ${s.data.length ? `<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Bank</th><th>Status</th><th>Requested</th><th>Approved</th><th>Rate</th><th>Term</th><th>Instalment</th><th></th></tr></thead><tbody>
        ${s.data.map((x) => `<tr><td><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:${esc(x.color || '#86660f')};margin-right:6px"></span><span class="strong">${esc(x.bank)}</span><div class="muted small">${esc(x.reference || '')} ${x.submitted_at ? '· sent ' + day(x.submitted_at) : ''}</div></td>
          <td>${pill(x.status_label, SUB_TONE[x.status])}${x.decline_reason ? `<div class="muted small">${esc(x.decline_reason)}</div>` : ''}${x.client_visible ? '' : '<div class="muted small">hidden from client</div>'}</td>
          <td style="white-space:nowrap">${rand(x.amount_requested)}</td><td class="strong" style="white-space:nowrap">${x.approved_amount ? rand(x.approved_amount) : '—'}</td>
          <td>${x.interest_rate !== null ? x.interest_rate.toFixed(2) + '%' : '—'}${x.prime_offset !== null ? `<div class="muted small">prime ${x.prime_offset >= 0 ? '+' : '−'}${Math.abs(x.prime_offset).toFixed(2)}</div>` : ''}</td>
          <td>${x.term_months ? Math.round(x.term_months / 12) + ' yrs' : '—'}</td><td style="white-space:nowrap">${x.monthly_instalment ? rand(x.monthly_instalment) : '—'}</td>
          <td style="white-space:nowrap"><a class="link small" data-sub="${x.id}">Record answer</a>${x.status === 'approved' ? ` · <a class="link small strong" data-accept="${x.id}">Accept this offer</a>` : ''}${x.status !== 'accepted' ? ` · <a class="link small" style="color:#b42318" data-subdel="${x.id}">Remove</a>` : ''}</td></tr>`).join('')}</tbody></table></div>`
      : '<p class="muted small">Not submitted to any bank yet.</p>'}</div>`;
  }
  const refresh = (r) => { if (r && r.reference) S.app = r; render(); };
  el.addEventListener('submit', async (e) => {
    if (e.target.dataset.form !== 'msg') return;
    e.preventDefault();
    const body = e.target.elements.body.value.trim();
    if (!body) return;
    refresh(await app.run(() => app.api('/applications/' + S.app.id + '/messages', { method: 'POST', body: { body } }), 'Sent — the client has been emailed'));
  });
  el.addEventListener('click', async (e) => {
    const t = e.target.closest('[data-act],[data-doc],[data-undoc],[data-sub],[data-accept],[data-subdel]');
    if (!t) return;
    const d = t.dataset;
    if (d.act === 'reassign') { if (await assign(app, S.app.id, S.app.consultant)) load(); return; }
    if (d.act === 'request') {
      const r = await app.form({ title: 'Ask the client for a document', intro: 'They are emailed and see it in their portal.', fields: [{ name: 'name', label: 'Document', required: true }, { name: 'description', label: 'Details (what exactly)', type: 'textarea', rows: 2 }, { name: 'due_on', label: 'Needed by', type: 'date' }],
        onSubmit: (v) => app.api('/applications/' + S.app.id + '/documents', { method: 'POST', body: v }) });
      if (r) { app.toast('Asked — the client has been emailed'); refresh(r); }
      return;
    }
    if (d.doc) {
      const status = d.st;
      let note = null;
      if (status === 'rejected') {
        const r = await app.form({ title: 'Ask for this document again', intro: 'Tell the client what is wrong — they get it by email.', fields: [{ name: 'note', label: 'Reason', required: true, value: 'The copy is unclear — please send a sharper photo or scan.' }],
          onSubmit: (v) => app.api('/applications/documents/' + d.doc, { method: 'PUT', body: { status, note: v.note } }) });
        if (r) { app.toast('The client has been asked again'); refresh(r); }
        return;
      }
      refresh(await app.run(() => app.api('/applications/documents/' + d.doc, { method: 'PUT', body: { status, note } }), status === 'accepted' ? 'Accepted' : 'Saved'));
      return;
    }
    if (d.undoc) { refresh(await app.run(() => app.api('/applications/documents/' + d.undoc, { method: 'DELETE' }), 'Removed')); return; }
    if (d.act === 'submit') {
      const s = S.subs;
      const done = s.data.map((x) => x.bank_id);
      const r = await app.form({ title: 'Submit to banks', intro: 'One line per bank is added; the deal moves to "Submitted to banks".',
        fields: [...s.banks.map((b) => ({ name: 'b_' + b.id, label: b.name + (done.includes(b.id) ? ' (already submitted)' : ''), type: 'checkbox', half: true, value: false })),
          { name: 'amount_requested', label: 'Amount applied for (R)', type: 'number', value: s.deal.loan_amount, half: true }, { name: 'reference', label: 'Our reference', half: true }],
        onSubmit: (v) => {
          const bank_ids = s.banks.filter((b) => v['b_' + b.id]).map((b) => b.id);
          if (!bank_ids.length) throw Object.assign(new Error('Tick at least one bank.'), { errors: {} });
          return app.api('/deals/' + dealId + '/submissions', { method: 'POST', body: { bank_ids, amount_requested: v.amount_requested, reference: v.reference } });
        } });
      if (r) { app.toast('Submitted'); location.reload(); }
      return;
    }
    if (d.sub) {
      const x = S.subs.data.find((y) => y.id === +d.sub);
      const r = await app.form({ title: x.bank + ': record the answer', wide: true,
        fields: [{ name: 'status', label: 'Status', type: 'select', half: true, value: x.status === 'accepted' ? 'approved' : x.status, options: Object.entries(S.subs.statuses).filter(([k]) => k !== 'accepted').map(([value, label]) => ({ value, label })) },
          { name: 'reference', label: 'Bank reference', value: x.reference, half: true },
          { name: 'approved_amount', label: 'Approved amount (R)', type: 'number', value: x.approved_amount, half: true },
          { name: 'interest_rate', label: 'Interest rate (%)', type: 'number', step: '0.01', value: x.interest_rate, half: true },
          { name: 'prime_offset', label: 'Against prime (e.g. -0.5)', type: 'number', step: '0.05', value: x.prime_offset, half: true },
          { name: 'term_months', label: 'Term (months)', type: 'number', value: x.term_months || 240, half: true },
          { name: 'monthly_instalment', label: 'Monthly instalment (R)', type: 'number', value: x.monthly_instalment, half: true },
          { name: 'decline_reason', label: 'Decline reason', value: x.decline_reason, half: true },
          { name: 'conditions', label: 'Conditions of the offer', type: 'textarea', rows: 2, value: x.conditions },
          { name: 'client_visible', label: 'Show this to the client in their portal', type: 'checkbox', value: x.client_visible }],
        onSubmit: (v) => app.api('/submissions/' + x.id, { method: 'PUT', body: v }) });
      if (r) { app.toast('Saved'); location.reload(); }
      return;
    }
    if (d.accept) {
      const x = S.subs.data.find((y) => y.id === +d.accept);
      if (!(await sure(app, 'Accept the ' + x.bank + ' offer?', rand(x.approved_amount) + ' becomes the approved bond on this deal and it moves to "Grant accepted". Any other accepted offer goes back to "approved".', 'Accept offer'))) return;
      if (await app.run(() => app.api('/submissions/' + x.id + '/accept', { method: 'POST' }), 'Offer accepted')) location.reload();
      return;
    }
    if (d.subdel) {
      if (!(await sure(app, 'Remove this submission?', 'Use this for a line added by mistake.', 'Remove'))) return;
      if (await app.run(() => app.api('/submissions/' + d.subdel, { method: 'DELETE' }), 'Removed')) load();
    }
  });
  await load();
}

// =====================================================================================================================
// Service levels: targets, overdue work, consultants' scorecard
// =====================================================================================================================
export async function mountSla(el, app) {
  const isAdmin = (await app.me()).user.role === 'admin';
  let S = null;
  const load = async () => { S = await app.run(() => app.api('/sla')); if (S) render(); };
  const unit = (k) => (k.endsWith('_days') ? 'days' : 'hours');
  function render() {
    const kinds = S.totals.by_kind || {};
    el.innerHTML = `<div class="grid grid-4" style="margin-bottom:16px">
        <div class="card"><div class="muted small">Overdue right now</div><div style="font-size:26px;font-weight:800;color:${S.totals.overdue ? '#b42318' : 'inherit'}">${S.totals.overdue}</div></div>
        <div class="card"><div class="muted small">Unassigned applications</div><div style="font-size:26px;font-weight:800">${S.totals.unassigned}</div></div>
        <div class="card"><div class="muted small">New portal applications go to</div><div style="font-size:15px;font-weight:800;margin-top:6px">${S.assignment_mode === 'manual' ? 'Nobody — admins assign them' : 'The next consultant in turn (round robin)'}</div>${isAdmin ? '<a class="link small" data-act="mode">Change</a>' : ''}</div>
        <div class="card"><div class="muted small">Most common</div><div style="font-size:14px;font-weight:700;margin-top:6px">${Object.keys(kinds).length ? esc((S.labels[Object.entries(kinds).sort((a, b) => b[1] - a[1])[0][0]] || 'Time at a stage')) : 'Nothing overdue'}</div></div></div>
      <div class="card flush" style="margin-bottom:16px"><div class="card-title" style="padding:16px 20px 0"><span>Overdue work</span></div><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Application</th><th>What</th><th>Consultant</th><th class="num">Late by</th></tr></thead><tbody>
        ${S.breaches.length ? S.breaches.map((b) => `<tr class="click" data-deal="${b.deal_id || ''}"><td><span class="strong">${esc(b.reference)}</span><div class="muted small">${esc(b.applicant)}</div></td><td>${esc(b.what)}</td><td class="small">${esc(b.consultant || 'Unassigned')}</td><td class="num" style="color:#b42318;font-weight:700">${b.overdue_hours >= 48 ? Math.round(b.overdue_hours / 24) + ' days' : b.overdue_hours + 'h'}</td></tr>`).join('') : '<tr><td colspan="4" class="empty">Everything is on time.</td></tr>'}</tbody></table></div></div>
      <div class="card flush" style="margin-bottom:16px"><div class="card-title" style="padding:16px 20px 0"><span>Consultants — last 30 days</span></div><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Consultant</th><th class="num">Open</th><th class="num">Overdue</th><th class="num">New</th><th class="num">Avg first response</th><th class="num">Responded on time</th><th class="num">Approved</th><th class="num">Registered</th></tr></thead><tbody>
        ${S.scorecard.map((p) => `<tr><td class="strong">${esc(p.name)}</td><td class="num">${p.open}</td><td class="num" style="${p.overdue ? 'color:#b42318;font-weight:700' : ''}">${p.overdue}</td><td class="num">${p.new_30d}</td><td class="num">${p.avg_first_response_hours === null ? '—' : p.avg_first_response_hours + 'h'}</td><td class="num">${p.on_time_percent === null ? '—' : p.on_time_percent + '%'}</td><td class="num">${p.approved_30d}</td><td class="num">${p.registered_30d}</td></tr>`).join('') || '<tr><td colspan="8" class="empty">No consultants yet.</td></tr>'}</tbody></table></div></div>
      <div class="card"><div class="card-title"><span>Targets</span>${isAdmin ? '<button class="btn btn-sm btn-primary" data-act="targets">Edit targets</button>' : ''}</div>
        <div class="grid grid-2" style="gap:8px 24px">${Object.entries(S.targets).map(([k, v]) => `<div class="small" style="padding:6px 0;border-top:1px solid #f1ede9;display:flex;justify-content:space-between;gap:10px"><span>${esc(S.labels[k] || k)}</span><span class="strong">${v} ${unit(k)}</span></div>`).join('')}
        ${S.stages.filter((s) => s.sla_days).map((s) => `<div class="small" style="padding:6px 0;border-top:1px solid #f1ede9;display:flex;justify-content:space-between;gap:10px"><span>At most at "${esc(s.name)}"</span><span class="strong">${s.sla_days} days</span></div>`).join('')}</div></div>`;
  }
  el.addEventListener('click', async (e) => {
    const t = e.target.closest('[data-act],tr[data-deal]');
    if (!t) return;
    if (t.dataset.deal) { location.href = '/sales/DealDetail.html?id=' + t.dataset.deal + '#application'; return; }
    if (t.dataset.act === 'mode') {
      const r = await app.form({ title: 'Who gets new portal applications?', fields: [{ name: 'assignment_mode', label: 'Assignment', type: 'select', value: S.assignment_mode, options: [{ value: 'auto', label: 'Automatic — round robin among consultants (skipping anyone on leave)' }, { value: 'manual', label: 'Manual — they arrive unassigned and an admin assigns them' }] }],
        onSubmit: (v) => app.api('/sla', { method: 'PUT', body: v }) });
      if (r) { S = r; render(); app.toast('Saved'); }
    }
    if (t.dataset.act === 'targets') {
      const r = await app.form({ title: 'Service level targets', wide: true, intro: 'Work past these targets is flagged on the applications and the consultant (or the admins, for unassigned work) is notified once.',
        fields: [...Object.entries(S.targets).map(([k, v]) => ({ name: 't_' + k, label: (S.labels[k] || k) + ' (' + unit(k) + ')', type: 'number', value: v, half: true })),
          { type: 'heading', label: 'Longest time at a stage (days — blank means no limit)' }, ...S.stages.map((s) => ({ name: 's_' + s.id, label: s.name, type: 'number', value: s.sla_days, half: true }))],
        onSubmit: (v) => {
          const targets = {}, stages = {};
          Object.keys(S.targets).forEach((k) => { if (v['t_' + k]) targets[k] = v['t_' + k]; });
          S.stages.forEach((s) => { stages[s.id] = v['s_' + s.id] || null; });
          return app.api('/sla', { method: 'PUT', body: { targets, stages } });
        } });
      if (r) { S = r; render(); app.toast('Targets saved'); }
    }
  });
  await load();
}
