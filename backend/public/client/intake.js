// The intake rules in the browser — the same as App\Services\Intake on the server (which has the final say):
// which questions and documents apply, given the answers so far and the kind of client.

export function holds(rule, answers) {
  const field = rule.field ?? rule[0], op = rule.op ?? rule[1] ?? 'is', value = rule.value ?? rule[2];
  const have = answers[field];
  const list = Array.isArray(have) ? have.map(String) : null;
  switch (op) {
    case 'is': return list ? list.includes(String(value)) : String(have ?? '') === String(value);
    case 'not': return list ? !list.includes(String(value)) : String(have ?? '') !== String(value);
    case 'in': { const vs = (Array.isArray(value) ? value : [value]).map(String); return list ? list.some((x) => vs.includes(x)) : vs.includes(String(have ?? '')); }
    case 'filled': return have !== undefined && have !== null && have !== '' && !(Array.isArray(have) && !have.length);
    case 'empty': return have === undefined || have === null || have === '' || (Array.isArray(have) && !have.length);
    case 'gt': return have !== '' && have !== undefined && Number(have) > Number(value);
    case 'lt': return have !== '' && have !== undefined && Number(have) < Number(value);
    default: return true;
  }
}

export function applies(item, answers, clientType) {
  const types = item.client_types;
  if (types && types.length && (!clientType || !types.includes(clientType))) return false;
  return (item.show_if || []).every((r) => holds(r, answers));
}

export const fields = (service, answers, type) => service.fields.filter((f) => applies(f, answers, type));
export const documents = (service, answers, type) => service.documents.filter((d) => applies(d, answers, type));

/** SA ID check digit (Luhn); anything that isn't 13 digits (a passport) passes. */
export function saIdOk(v) {
  const id = String(v || '').replace(/\s/g, '');
  if (!/^\d{13}$/.test(id)) return true;
  let sum = 0;
  [...id].reverse().forEach((c, i) => { let d = +c; if (i % 2) { d *= 2; if (d > 9) d -= 9; } sum += d; });
  return sum % 10 === 0;
}

/** Problems with one answer ('' when fine). */
export function check(f, v) {
  const empty = v === undefined || v === null || v === '' || (Array.isArray(v) && !v.length);
  if (empty) return f.required && f.type !== 'consultant' ? 'Please answer this question.' : '';
  const s = String(v).trim();
  switch (f.type) {
    case 'money': case 'number': return isNaN(Number(s.replace(/[\s,]/g, ''))) ? 'Enter a number.' : '';
    case 'email': return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s) ? '' : 'Enter a valid email address.';
    case 'phone': return s.replace(/\D/g, '').length >= 9 ? '' : 'Enter a valid phone number.';
    case 'id_number': return s.length < 6 || s.length > 20 ? 'Enter an ID or passport number.' : saIdOk(s) ? '' : 'That ID number does not look right — please check it.';
    default: return '';
  }
}
