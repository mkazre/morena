// Rentals pipeline dialogs, shared by the board, the list and the rental page. Rentals never mix with sales deals.
import { api, form, me, money, options } from './app.js';

export const STATUS = {
  open: { label: 'In pipeline', cls: 'badge b-info' }, active: { label: 'Lease active', cls: 'badge b-ok' },
  ended: { label: 'Ended', cls: 'badge' }, lost: { label: 'Lost', cls: 'badge b-danger' },
};

/** New / edit rental. Returns the saved rental (detail payload) or null. */
export async function rentalForm(r) {
  const { user } = await me();
  const canAssign = user.role !== 'agent';
  const [agents, stages] = await Promise.all([canAssign ? options('agents') : [], r ? [] : api('/rentals/stages').then((x) => x.data)]);
  const d = r?.detail || {};
  const none = [{ value: '', label: '—' }];
  return form({
    title: r ? 'Edit rental ' + r.reference : 'New rental', submitLabel: r ? 'Save' : 'Create rental', wide: true,
    fields: [
      { type: 'heading', label: 'Property' },
      { name: 'property_address', label: 'Property address', required: true, value: d.property_address, half: true },
      { name: 'unit', label: 'Unit / flat (optional)', value: d.unit, half: true },
      { name: 'property_type', label: 'Type', type: 'select', value: d.property_type || 'residential', half: true,
        options: [{ value: 'residential', label: 'Residential' }, { value: 'commercial', label: 'Commercial' }] },
      ...(canAssign ? [{ name: 'agent_id', label: 'Rental agent', type: 'select', options: [...none, ...agents], value: d.agent_id ?? '', half: true }] : []),
      ...(r ? [] : [{ name: 'rental_stage_id', label: 'Start at stage', type: 'select', half: true, options: stages.map((s) => ({ value: s.id, label: s.name })), value: stages[0]?.id }]),

      { type: 'heading', label: 'Landlord' },
      { name: 'landlord_name', label: 'Landlord name', value: d.landlord_name, half: true },
      { name: 'landlord_phone', label: 'Contact number', value: d.landlord_phone, half: true },
      { name: 'landlord_email', label: 'Email', type: 'email', value: d.landlord_email, half: true },
      { name: 'landlord_id_number', label: 'ID / registration number', value: d.landlord_id_number, half: true },
      { name: 'landlord_bank_details', label: 'Bank details for payouts', value: d.landlord_bank_details, hint: 'Bank, account number, branch code' },

      { type: 'heading', label: 'Tenant' },
      { name: 'tenant_name', label: 'Tenant name', value: d.tenant_name, half: true },
      { name: 'tenant_phone', label: 'Contact number', value: d.tenant_phone, half: true },
      { name: 'tenant_email', label: 'Email', type: 'email', value: d.tenant_email, half: true },
      { name: 'tenant_id_number', label: 'ID number', value: d.tenant_id_number, half: true },

      { type: 'heading', label: 'Lease & fees' },
      { name: 'mandate_type', label: 'Mandate', type: 'select', value: d.mandate_type || 'managed', half: true,
        options: [{ value: 'managed', label: 'Full management (we collect rent monthly)' }, { value: 'letting_only', label: 'Letting only (placement)' }] },
      { name: 'monthly_rent', label: 'Monthly rent (R)', type: 'number', step: '0.01', value: d.monthly_rent ?? '', half: true },
      { name: 'deposit', label: 'Deposit (R)', type: 'number', step: '0.01', value: d.deposit ?? '', half: true },
      { name: 'rent_due_day', label: 'Rent due on day', type: 'number', value: d.rent_due_day ?? 1, half: true },
      { name: 'lease_start', label: 'Lease start', type: 'date', value: d.lease_start, half: true },
      { name: 'lease_end', label: 'Lease end', type: 'date', value: d.lease_end, half: true },
      { name: 'escalation_percent', label: 'Yearly escalation (%)', type: 'number', step: '0.01', value: d.escalation_percent ?? '', half: true },
      { name: 'management_fee_percent', label: 'Management fee (% of rent, excl. VAT)', type: 'number', step: '0.01', value: d.management_fee_percent ?? 8, half: true },
      { name: 'letting_fee_type', label: 'Letting fee basis', type: 'select', value: d.letting_fee_type || 'percent', half: true,
        options: [{ value: 'percent', label: '% of total lease value' }, { value: 'months', label: "Months' rent" }, { value: 'amount', label: 'Fixed amount (R)' }] },
      { name: 'letting_fee_value', label: 'Letting fee value', type: 'number', step: '0.01', value: d.letting_fee_value ?? 8, half: true, hint: 'e.g. 8 (%), 1 (month), or 5000 (R) — excl. VAT' },
      { name: 'fees_vatable', label: 'Add VAT to our fees', type: 'checkbox', value: d.fees_vatable ?? true },
      { name: 'notes', label: 'Notes', type: 'textarea', rows: 2, value: d.notes },
    ],
    onSubmit: (v) => {
      ['monthly_rent', 'deposit', 'management_fee_percent', 'letting_fee_value'].forEach((k) => { if (v[k] === '' || v[k] == null) v[k] = 0; });
      ['escalation_percent', 'agent_id', 'lease_start', 'lease_end'].forEach((k) => { if (v[k] === '') v[k] = null; });
      return api(r ? '/rentals/' + r.id : '/rentals', { method: r ? 'PUT' : 'POST', body: v });
    },
  });
}

export const fmtRent = (n) => (n ? 'R' + money(n) + ' pm' : '—');
