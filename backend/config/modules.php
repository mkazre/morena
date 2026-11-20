<?php

/*
| SaaS modules. A plan (package) switches modules on; anything not listed under a module is "core" and always on.
|   api  — first part of the API path after /api/v1/ (e.g. "deals", "finance/payroll"); longest match wins.
|   nav  — sidebar keys hidden when the module is off (see public/shell/nav-config.js).
|   book — finance requests in these books (X-Book header) need this module.
*/

return [
    'core' => ['label' => 'Core CRM', 'about' => 'Dashboard, staff, tasks, calendar, notifications, users and settings.', 'always' => true],

    'sales' => ['label' => 'Sales & pipeline', 'about' => 'Pipeline board, deals, leads, listings, commission, targets and top agents.',
        'api' => ['deals', 'leads', 'listings', 'pipeline-stages', 'commissions', 'commission-settings', 'commission-tiers', 'commission-payslips', 'targets', 'top-agents', 'cma', 'tools'],
        'nav' => ['pipeline', 'deals', 'leads', 'listings', 'commissions', 'top-agents', 'targets', 'pipeline-settings', 'commission-settings', 'commission', 'tools']],

    'clients' => ['label' => 'Client database', 'about' => 'Every buyer, seller and landlord, birthdays, anniversaries and mailings.',
        'api' => ['clients'], 'nav' => ['clients']],

    'rentals' => ['label' => 'Rentals', 'about' => 'Rentals pipeline, leases and the rental agency books.',
        'api' => ['rentals'], 'nav' => ['rentals-board', 'rentals', 'rental-stages'], 'book' => ['rentals'], 'nav_prefix' => ['rfin-']],

    'trust' => ['label' => 'Trust accounting', 'about' => 'Trust account books, deposits and landlord payouts.',
        'api' => ['trust'], 'nav' => ['trust-overview'], 'book' => ['trust'], 'nav_prefix' => ['tfin-']],

    'accounting' => ['label' => 'Accounting', 'about' => 'Invoices, bills, banking, journals and reports.',
        'api' => ['finance'], 'nav_prefix' => ['fin-', 'rfin-', 'tfin-'], 'nav_except' => ['fin-payroll']],

    'payroll' => ['label' => 'Payroll', 'about' => 'Payroll runs and payslips.',
        'api' => ['finance/payroll', 'payslips', 'my-payslips'], 'nav' => ['fin-payroll', 'payslips']],

    'hr' => ['label' => 'People & HR', 'about' => 'Contracts, required staff documents, leave and onboarding.',
        'api' => ['contracts', 'leave-requests', 'leave-balances', 'onboarding', 'onboarding-tasks', 'staff-document-types', 'staff-documents', 'my-staff-documents'],
        'nav' => ['contracts', 'staff-docs', 'leave', 'onboarding', 'leave-approvals', 'staff-file']],

    'documents' => ['label' => 'Documents & records', 'about' => 'Records hub, templates, client upload links and retention.',
        'api' => ['records', 'document-templates', 'upload-links', 'retention'],
        'nav' => ['records', 'doc-library', 'doc-templates-sales', 'doc-templates-rentals', 'doc-templates-hr', 'doc-templates-policies', 'upload-links', 'retention', 'policies']],

    'training' => ['label' => 'Training', 'about' => 'Courses, lessons, certificates and CPD.',
        'api' => ['courses', 'lessons', 'certificates', 'certifications'], 'nav' => ['courses', 'certifications', 'training']],

    'inspections' => ['label' => 'Inspections', 'about' => 'Incoming and outgoing inspections with photos and video.',
        'api' => ['inspections'], 'nav' => ['inspections']],

    'cards' => ['label' => 'Digital business cards', 'about' => 'A card for every agent with QR code, listings and enquiry form.',
        'api' => ['cards', 'cards-company'], 'nav' => ['card', 'cards']],

    'insights' => ['label' => 'Property Insights', 'about' => 'Valuations, area and property reports, maps and prospecting.',
        'api' => ['insights'], 'nav' => ['insights', 'insights-reports', 'insights-sources']],

    'mobile' => ['label' => 'Mobile app', 'about' => 'The iOS and Android app in your colours.'],
    'ai' => ['label' => 'AI assistant', 'about' => 'Drafts listings, emails and WhatsApps; summarises deals and leads.', 'api' => ['ai']],
    'automation' => ['label' => 'Automation', 'about' => 'Lead routing rules, journeys and workflows.', 'api' => ['automations'], 'nav' => ['lead-routing']],
    'api' => ['label' => 'Open API & webhooks', 'about' => 'API keys and webhooks for your own systems.', 'api' => ['developer'], 'nav' => ['developers']],
];
