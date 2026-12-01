// Single source of truth for sidebar nav per role. Each page's logic class
// does: import('./shell/nav-config.js') (relative path adjusted per folder depth)
// and exposes { navSections, roleLabel } to the template.
import { iconMask } from '../assets/icons.js';

// Sidebar icons (Lucide line icons, tinted with the brand colours) by nav key.
export const NAV_ICONS = {
  dashboard: 'dashboard', analytics: 'analytics', pipeline: 'pipeline', deals: 'deals', leads: 'leads', listings: 'listings',
  commissions: 'commissions', clients: 'contacts', 'top-agents': 'trend-up', 'pipeline-settings': 'settings', 'commission-settings': 'sliders', targets: 'target',
  staff: 'staff', contracts: 'contracts', leave: 'leave', onboarding: 'onboarding', records: 'records', 'doc-library': 'library',
  'doc-templates': 'templates', 'doc-templates-sales': 'templates', 'doc-templates-rentals': 'templates', 'doc-templates-hr': 'templates', 'doc-templates-policies': 'library', 'upload-links': 'link', retention: 'shield', courses: 'courses', certifications: 'certifications',
  users: 'user-cog', audit: 'audit', archive: 'trash', settings: 'settings', tasks: 'tasks', calendar: 'calendar', payslips: 'receipt', policies: 'library', tools: 'calculator', security: 'lock',
  'fin-dashboard': 'finance', 'fin-invoices': 'invoice-out', 'fin-bills': 'invoice-in', 'fin-payments': 'payments', 'fin-banking': 'bank',
  'fin-journals': 'journal', 'fin-accounts': 'accounts', 'fin-contacts': 'contacts', 'fin-payroll': 'payroll', 'fin-reports': 'reports',
  'fin-planning': 'recurring', 'fin-settings': 'sliders', commission: 'wallet', documents: 'documents', training: 'courses',
  'rentals-board': 'pipeline', rentals: 'listings', 'rental-stages': 'settings', 'trust-overview': 'shield',
  applications: 'inbox', sla: 'clock', services: 'templates', banks: 'bank', 'portal-link': 'link',
  insights: 'insights', 'insights-reports': 'reports', 'insights-sources': 'database', profile: 'profile', 'staff-docs': 'documents', 'staff-file': 'documents', team: 'team', 'leave-approvals': 'calendar-check', inspections: 'inspection', card: 'card', cards: 'card',
};

// Accounting module — shared by admins and the "finance" role.
const FINANCE_SECTION = { title: 'Sales Accounting', items: [
  { key: 'fin-dashboard', label: 'Finance Overview', href: '../finance/Dashboard.html' },
  { key: 'fin-invoices', label: 'Invoices', href: '../finance/Invoices.html' },
  { key: 'fin-bills', label: 'Bills', href: '../finance/Bills.html' },
  { key: 'fin-payments', label: 'Payments & Expenses', href: '../finance/Payments.html' },
  { key: 'fin-banking', label: 'Banking', href: '../finance/Banking.html' },
  { key: 'fin-journals', label: 'Journals', href: '../finance/Journals.html' },
  { key: 'fin-accounts', label: 'Chart of Accounts', href: '../finance/Accounts.html' },
  { key: 'fin-contacts', label: 'Customers & Suppliers', href: '../finance/Contacts.html' },
  { key: 'fin-payroll', label: 'Payroll', href: '../finance/Payroll.html' },
  { key: 'fin-reports', label: 'Financial Reports', href: '../finance/Reports.html' },
  { key: 'fin-planning', label: 'Budgets & Recurring', href: '../finance/Planning.html' },
  { key: 'fin-settings', label: 'Finance Settings', href: '../finance/Settings.html' },
]};

// The same accounting engine, run on separate and independent sets of books (?book=… → X-Book). Records never mix.
const bookItems = (book, prefix, skip) => FINANCE_SECTION.items.filter((i) => !skip.includes(i.key))
  .map((i) => ({ ...i, key: prefix + i.key, href: i.href + '?book=' + book }));
const RENTALS_SECTION = { title: 'Rentals', items: [
  { key: 'rentals-board', label: 'Rentals Pipeline', href: '../rentals/Board.html' },
  { key: 'rentals', label: 'All Rentals & Leases', href: '../rentals/Rentals.html' },
  { key: 'rental-stages', label: 'Rentals Pipeline Settings', href: '../rentals/Stages.html' },
]};
const RENTAL_BOOKS_SECTION = { title: 'Rentals Accounting', items: bookItems('rentals', 'r', ['fin-payroll']) };
const TRUST_SECTION = { title: 'Trust Account', items: [
  { key: 'trust-overview', label: 'Trust Overview', href: '../rentals/Trust.html' },
  ...bookItems('trust', 't', ['fin-dashboard', 'fin-payroll', 'fin-planning']).map((i) => i.key === 'tfin-contacts' ? { ...i, label: 'Tenants & Landlords' } : i.key === 'tfin-payments' ? { ...i, label: 'Receipts & Payments' } : i),
]};

const INSIGHTS_SECTION = { title: 'Property Insights', items: [
  { key: 'insights', label: 'Explore & Map', href: '../insights/Explore.html' },
  { key: 'insights-reports', label: 'My Reports', href: '../insights/Reports.html' },
]};

// Every staff role gets the same personal workspace.
const WORK_SECTION = { title: 'Workspace', items: [
  { key: 'card', label: 'My Business Card', href: '../work/Card.html' },
  { key: 'staff-file', label: 'My Staff File', href: '../work/StaffFile.html' },
  { key: 'tasks', label: 'Tasks', href: '../work/Tasks.html' },
  { key: 'calendar', label: 'Calendar', href: '../work/Calendar.html' },
  { key: 'payslips', label: 'My Payslips & Statements', href: '../work/Payslips.html' },
  { key: 'policies', label: 'Policies & Templates', href: '../work/Policies.html' },
  { key: 'tools', label: 'Calculators & CMA', href: '../work/Tools.html' },
  { key: 'security', label: 'Account Security', href: '../work/Security.html' },
]};

export function getNavForRole(role) {
  const sections = {
    admin: [
      { title: 'Overview', items: [
        { key: 'dashboard', label: 'Dashboard', href: '../admin/Dashboard.html' },
        { key: 'analytics', label: 'Analytics', href: '../admin/Analytics.html' },
      ]},
      WORK_SECTION,
      { title: 'Bond Origination', items: [
        { key: 'applications', label: 'Client Applications', href: '../sales/Applications.html' },
        { key: 'sla', label: 'Service Levels', href: '../sales/Performance.html' },
        { key: 'pipeline', label: 'Pipeline Board', href: '../sales/Pipeline.html' },
        { key: 'deals', label: 'All Deals', href: '../sales/Deals.html' },
        { key: 'leads', label: 'Leads', href: '../sales/Leads.html' },
        { key: 'clients', label: 'Client Database', href: '../sales/Clients.html' },
        { key: 'listings', label: 'Listings', href: '../sales/Listings.html' },
        { key: 'inspections', label: 'Inspections', href: '../inspections/Inspections.html' },
        { key: 'commissions', label: 'Commissions', href: '../sales/Commissions.html' },
        { key: 'top-agents', label: 'Top Agents', href: '../sales/TopAgents.html' },
        { key: 'targets', label: 'Targets', href: '../sales/Targets.html' },
        { key: 'cards', label: 'Agent Business Cards', href: '../sales/Cards.html' },
        { key: 'pipeline-settings', label: 'Pipeline Settings', href: '../sales/PipelineSettings.html' },
        { key: 'services', label: 'Services & Intake', href: '../sales/Services.html' },
        { key: 'banks', label: 'Banks & Client Types', href: '../sales/Services.html#banks' },
        { key: 'commission-settings', label: 'Commission Settings', href: '../sales/CommissionSettings.html' },
      ]},
      { ...INSIGHTS_SECTION, items: [...INSIGHTS_SECTION.items, { key: 'insights-sources', label: 'Data Sources', href: '../insights/Sources.html' }] },
      { title: 'People', items: [
        { key: 'staff', label: 'Staff Directory', href: '../hr/StaffDirectory.html' },
        { key: 'contracts', label: 'Contracts', href: '../hr/Contracts.html' },
        { key: 'staff-docs', label: 'Staff Documents', href: '../hr/StaffDocuments.html' },
        { key: 'leave', label: 'Leave Management', href: '../hr/Leave.html' },
        { key: 'onboarding', label: 'Onboarding', href: '../hr/Onboarding.html' },
      ]},
      { title: 'Documents', items: [
        { key: 'records', label: 'Records Hub', href: '../docs/Records.html' },
        { key: 'doc-library', label: 'By Category', href: '../docs/Library.html' },
        { key: 'doc-templates-sales', label: 'Sales Templates', href: '../docs/Templates.html?group=sales' },
        { key: 'doc-templates-rentals', label: 'Rental Templates', href: '../docs/Templates.html?group=rentals' },
        { key: 'doc-templates-hr', label: 'HR Templates', href: '../docs/Templates.html?group=hr' },
        { key: 'doc-templates-policies', label: 'Policies', href: '../docs/Templates.html?group=policies' },
        { key: 'upload-links', label: 'Client Upload Links', href: '../docs/UploadLinks.html' },
        { key: 'retention', label: 'Retention & Compliance', href: '../docs/Retention.html' },
      ]},
      { title: 'Training', items: [
        { key: 'courses', label: 'Courses', href: '../training/Courses.html' },
        { key: 'certifications', label: 'Certifications', href: '../training/Certifications.html' },
      ]},
      RENTALS_SECTION,
      FINANCE_SECTION,
      RENTAL_BOOKS_SECTION,
      TRUST_SECTION,
      { title: 'System', items: [
        { key: 'users', label: 'Users & Roles', href: '../admin/Users.html' },
        { key: 'audit', label: 'Audit Log', href: '../admin/Audit.html' },
        { key: 'archive', label: 'Archive & Clean-up', href: '../admin/Archive.html' },
        { key: 'settings', label: 'Settings', href: '../admin/Settings.html' },
      ]},
    ],
    finance: [{ ...FINANCE_SECTION, items: [...FINANCE_SECTION.items, { key: 'commissions', label: 'Commission Payouts', href: '../sales/Commissions.html' }] }, RENTAL_BOOKS_SECTION, TRUST_SECTION, { title: 'Records', items: [{ key: 'records', label: 'Records Hub', href: '../docs/Records.html' }] }, WORK_SECTION],
    agent: [
      { title: 'My Workspace', items: [
        { key: 'dashboard', label: 'My Dashboard', href: '../portal/Dashboard.html' },
        { key: 'applications', label: 'My Client Applications', href: '../sales/Applications.html' },
        { key: 'sla', label: 'My Service Levels', href: '../sales/Performance.html' },
        { key: 'deals', label: 'My Deals', href: '../portal/MyDeals.html' },
        { key: 'pipeline', label: 'My Pipeline', href: '../sales/Pipeline.html' },
        { key: 'rentals-board', label: 'My Rentals', href: '../rentals/Board.html' },
        { key: 'leads', label: 'My Leads', href: '../portal/MyLeads.html' },
        { key: 'inspections', label: 'Inspections', href: '../inspections/Inspections.html' },
        { key: 'commission', label: 'My Commission', href: '../portal/MyCommission.html' },
        { key: 'documents', label: 'My Documents', href: '../portal/MyDocuments.html' },
        { key: 'records', label: 'Records Hub', href: '../docs/Records.html' },
        { key: 'upload-links', label: 'Client Upload Links', href: '../portal/MyUploadLinks.html' },
        { key: 'training', label: 'My Training', href: '../portal/MyTraining.html' },
        { key: 'targets', label: 'My Targets', href: '../sales/Targets.html' },
        { key: 'profile', label: 'My Profile', href: '../portal/MyProfile.html' },
      ]},
      INSIGHTS_SECTION,
      WORK_SECTION,
    ],
    manager: [
      { title: 'Branch', items: [
        { key: 'dashboard', label: 'Branch Dashboard', href: '../manager/Dashboard.html' },
        { key: 'team', label: 'Team Performance', href: '../manager/Team.html' },
        { key: 'top-agents', label: 'Top Agents', href: '../sales/TopAgents.html' },
        { key: 'clients', label: 'Client Database', href: '../sales/Clients.html' },
        { key: 'applications', label: 'Client Applications', href: '../sales/Applications.html' },
        { key: 'sla', label: 'Service Levels', href: '../sales/Performance.html' },
        { key: 'pipeline', label: 'Pipeline Board', href: '../sales/Pipeline.html' },
        { key: 'rentals-board', label: 'Rentals Pipeline', href: '../rentals/Board.html' },
        { key: 'inspections', label: 'Inspections', href: '../inspections/Inspections.html' },
        { key: 'leave-approvals', label: 'Leave Approvals', href: '../manager/LeaveApprovals.html' },
        { key: 'targets', label: 'Targets', href: '../sales/Targets.html' },
        { key: 'records', label: 'Records Hub', href: '../docs/Records.html' },
      ]},
      INSIGHTS_SECTION,
      WORK_SECTION,
    ],
    hr: [
      { title: 'HR', items: [
        { key: 'staff', label: 'Staff Directory', href: '../hr/StaffDirectory.html' },
        { key: 'contracts', label: 'Contracts', href: '../hr/Contracts.html' },
        { key: 'staff-docs', label: 'Staff Documents', href: '../hr/StaffDocuments.html' },
        { key: 'leave', label: 'Leave Management', href: '../hr/Leave.html' },
        { key: 'onboarding', label: 'Onboarding', href: '../hr/Onboarding.html' },
        { key: 'records', label: 'Records Hub', href: '../docs/Records.html' },
        { key: 'training', label: 'Training Records', href: '../training/Courses.html' },
      ]},
      WORK_SECTION,
    ],
    landlord: [
      { title: 'My Properties', items: [
        { key: 'dashboard', label: 'Overview', href: '../landlord/Dashboard.html' },
        { key: 'documents', label: 'Documents', href: '../landlord/Documents.html' },
        { key: 'security', label: 'Account Security', href: '../work/Security.html' },
      ]},
    ],
    tenant: [
      { title: 'My Tenancy', items: [
        { key: 'dashboard', label: 'Overview', href: '../tenant/Dashboard.html' },
        { key: 'documents', label: 'Documents', href: '../tenant/Documents.html' },
        { key: 'security', label: 'Account Security', href: '../work/Security.html' },
      ]},
    ],
  };
  return sections[role] || sections.admin;
}

// Returns ready-to-render nav sections with per-item inline style objects baked in
// (active state depends on activeKey, which is only known at page-render time).
// Mackenzie Bonds: modules an admin switched off in Settings disappear from every menu.
const MODULE_KEYS = {
  listings: (k) => k === 'listings',
  rentals: (k) => /^rental|^rentals|^trust-|^[rt]fin-|doc-templates-rentals/.test(k),
  inspections: (k) => k === 'inspections',
  insights: (k) => /^insights/.test(k),
};

export function decorateNav(role, activeKey, modulesOff = []) {
  const hidden = (k) => modulesOff.some((m) => MODULE_KEYS[m] && MODULE_KEYS[m](k));
  const sections = getNavForRole(role)
    .map((s) => ({ ...s, items: s.items.filter((i) => !hidden(i.key)) }))
    .filter((s) => s.items.length);
  return sections.map(section => ({
    title: section.title,
    items: section.items.map(item => {
      const active = item.key === activeKey;
      const mask = iconMask(NAV_ICONS[item.key] || NAV_ICONS[item.key.replace(/^[rt](?=fin-)/, '')] || 'square') + ' center / contain no-repeat';
      return {
        ...item,
        // drawn by iconStyle's mask, so no emoji/glyph text
        rowStyle: {
          display: 'flex', alignItems: 'center', gap: 10, padding: '9px 10px',
          borderRadius: 8, textDecoration: 'none', fontSize: 14,
          marginBottom: 2,
          // white sidebar: brand-coloured links, the open page tinted with a bar on its left
          background: active ? 'color-mix(in srgb, var(--maroon) 9%, #fff)' : 'transparent',
          color: active ? 'var(--maroon)' : '#3d3835',
          fontWeight: active ? 700 : 500,
          boxShadow: active ? 'inset 3px 0 0 var(--maroon)' : 'none',
        },
        iconStyle: { width: 18, height: 18, flexShrink: 0, display: 'inline-block', backgroundColor: active ? 'var(--maroon)' : 'color-mix(in srgb, var(--maroon) 72%, #fff)',
          WebkitMask: mask, mask },
      };
    }),
  }));
}

export const roleLabels = {
  admin: 'Administrator', agent: 'Sales Agent', manager: 'Branch Manager',
  hr: 'HR Staff', finance: 'Finance', landlord: 'Landlord', tenant: 'Tenant',
};
