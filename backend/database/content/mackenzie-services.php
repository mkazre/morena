<?php

/*
| Mackenzie Bonds: the services clients can apply for, with their intake questions and the documents each needs.
| Installed once on a new system (MackenzieSeeder); after that everything is edited in admin → Services & Intake.
|
| Field: [key, label, type, options, required, extra]   extra: section, help, placeholder, width, show_if, client_types, maps_to
| show_if: [[field, op, value]] — op: is, not, in, filled, gt, lt. All must hold.
| Document: [name, description, category, required, extra]   extra: show_if, client_types, multiple, max_age_days
*/

$yes = ['Yes', 'No'];
$marital = ['Single', 'Married in community of property', 'Married out of community (antenuptial contract)', 'Married with accrual (antenuptial contract)', 'Divorced', 'Widowed', 'Life partner'];
$married = ['Married in community of property', 'Married out of community (antenuptial contract)', 'Married with accrual (antenuptial contract)'];
$anc = ['Married out of community (antenuptial contract)', 'Married with accrual (antenuptial contract)'];
$work = ['Salaried (permanent)', 'Contract / temporary', 'Commission earner', 'Self-employed / business owner', 'Retired / pensioner'];
$payslip = ['Salaried (permanent)', 'Contract / temporary', 'Commission earner'];
$banks = ['Absa', 'FNB', 'Nedbank', 'Standard Bank', 'Investec', 'SA Home Loans', 'No preference'];
$partners = ['estate_agent', 'attorney', 'developer'];

// Who the application is for — partners (estate agents, attorneys, developers) apply for their buyer.
$forClient = [
    ['client_name', "Your client's full name", 'text', null, true, ['section' => 'Your client', 'client_types' => $partners, 'width' => 'half']],
    ['client_email', "Your client's email", 'email', null, true, ['section' => 'Your client', 'client_types' => $partners, 'width' => 'half', 'help' => 'We send your client their own updates and a secure link for their documents.']],
    ['client_phone', "Your client's cell number", 'phone', null, true, ['section' => 'Your client', 'client_types' => $partners, 'width' => 'half']],
];
$applicant = [
    ['consultant', 'Your Mackenzie consultant (if you have one)', 'consultant', null, false, ['section' => 'Applicant details', 'help' => 'Leave blank and we will assign one within 30 minutes on business days.']],
    ['full_name', 'Applicant name & surname', 'text', null, true, ['section' => 'Applicant details', 'width' => 'half']],
    ['id_number', 'SA ID number (or passport number)', 'id_number', null, true, ['section' => 'Applicant details', 'width' => 'half', 'maps_to' => 'applicant_id_number']],
    ['cell', 'Cell number', 'phone', null, true, ['section' => 'Applicant details', 'width' => 'half']],
    ['email', 'Email address', 'email', null, true, ['section' => 'Applicant details', 'width' => 'half']],
    ['citizenship', 'Citizenship', 'radio', ['South African citizen', 'Permanent resident', 'Foreign national'], true, ['section' => 'Applicant details']],
    ['marital_status', 'Marital status', 'select', $marital, true, ['section' => 'Applicant details', 'width' => 'half']],
    ['dependants', 'Number of dependants', 'number', null, false, ['section' => 'Applicant details', 'width' => 'half']],
];
$income = [
    ['employment_type', 'How do you earn your income?', 'radio', $work, true, ['section' => 'Income & expenses']],
    ['employer', 'Employer / business name', 'text', null, false, ['section' => 'Income & expenses', 'width' => 'half', 'show_if' => [['employment_type', 'not', 'Retired / pensioner']]]],
    ['years_employed', 'Years with this employer / in business', 'number', null, false, ['section' => 'Income & expenses', 'width' => 'half', 'show_if' => [['employment_type', 'not', 'Retired / pensioner']]]],
    ['gross_income', 'Gross monthly income (before deductions)', 'money', null, true, ['section' => 'Income & expenses', 'width' => 'half']],
    ['net_income', 'Net monthly income (take-home)', 'money', null, true, ['section' => 'Income & expenses', 'width' => 'half']],
    ['other_income', 'Other monthly income (rental, maintenance, …)', 'money', null, false, ['section' => 'Income & expenses', 'width' => 'half']],
    ['monthly_expenses', 'Monthly living expenses', 'money', null, true, ['section' => 'Income & expenses', 'width' => 'half', 'help' => 'Groceries, transport, school fees, insurance, etc.']],
    ['monthly_debt', 'Monthly debt repayments (cards, loans, car)', 'money', null, true, ['section' => 'Income & expenses', 'width' => 'half']],
    ['joint', 'Are you applying with a spouse or partner?', 'yesno', $yes, true, ['section' => 'Joint applicant']],
    ['joint_name', 'Co-applicant name & surname', 'text', null, true, ['section' => 'Joint applicant', 'width' => 'half', 'show_if' => [['joint', 'is', 'Yes']]]],
    ['joint_id', 'Co-applicant ID number', 'id_number', null, true, ['section' => 'Joint applicant', 'width' => 'half', 'show_if' => [['joint', 'is', 'Yes']]]],
    ['joint_employment', 'Co-applicant income type', 'select', $work, true, ['section' => 'Joint applicant', 'width' => 'half', 'show_if' => [['joint', 'is', 'Yes']]]],
    ['joint_income', 'Co-applicant gross monthly income', 'money', null, true, ['section' => 'Joint applicant', 'width' => 'half', 'show_if' => [['joint', 'is', 'Yes']]]],
];
$property = [
    ['purchase_type', 'What are you financing?', 'radio', ['An existing home', 'A new development', 'Vacant land', 'Building on my plot'], true, ['section' => 'Property & loan']],
    ['property_address', 'Property address', 'text', null, true, ['section' => 'Property & loan', 'maps_to' => 'property_address']],
    ['erf_number', 'ERF number (or unit & scheme name)', 'text', null, false, ['section' => 'Property & loan', 'width' => 'half', 'maps_to' => 'erf_number', 'help' => 'On the offer to purchase or rates account.']],
    ['purchase_price', 'Purchase price', 'money', null, true, ['section' => 'Property & loan', 'width' => 'half', 'maps_to' => 'purchase_price']],
    ['deposit', 'Deposit available', 'money', null, false, ['section' => 'Property & loan', 'width' => 'half', 'maps_to' => 'deposit_amount']],
    ['loan_amount', 'Loan amount requested', 'money', null, true, ['section' => 'Property & loan', 'width' => 'half', 'maps_to' => 'loan_amount']],
    ['otp_signed', 'Have you signed an offer to purchase?', 'yesno', $yes, true, ['section' => 'Property & loan']],
    ['otp_bond_date', 'Bond approval due date in the offer', 'date', null, false, ['section' => 'Property & loan', 'width' => 'half', 'show_if' => [['otp_signed', 'is', 'Yes']], 'help' => 'The "subject to bond" deadline — we plan the bank submissions around it.']],
    ['first_home', 'Is this your first home?', 'yesno', $yes, false, ['section' => 'Property & loan', 'width' => 'half']],
    ['estate_agent', 'Estate agent & agency (if any)', 'text', null, false, ['section' => 'Property & loan', 'width' => 'half']],
    ['banks', 'Banks to apply to', 'checkbox', $banks, false, ['section' => 'Banks', 'help' => 'We usually submit to several banks at once and negotiate the best rate for you.']],
    ['current_bank', 'Your main bank today', 'select', array_slice($banks, 0, 6) + [6 => 'Other'], false, ['section' => 'Banks', 'width' => 'half']],
];
$entity = [
    ['entity_name', 'Registered name', 'text', null, true, ['section' => 'Buying entity', 'width' => 'half', 'client_types' => ['company', 'trust']]],
    ['entity_number', 'Registration / trust number', 'text', null, true, ['section' => 'Buying entity', 'width' => 'half', 'client_types' => ['company', 'trust']]],
];

// Documents that depend on the answers above.
$fica = [
    ['Certified copy of ID', 'Smart ID card (both sides) or green ID book, certified within the last 3 months.', 'Identity & FICA', true, ['show_if' => [['citizenship', 'not', 'Foreign national']], 'max_age_days' => 90]],
    ['Passport and valid work or residence permit', 'Certified copies of the passport and the permit.', 'Identity & FICA', true, ['show_if' => [['citizenship', 'is', 'Foreign national']]]],
    ['Proof of residence', 'A utility bill, bank statement or lease not older than 3 months, in your name.', 'Identity & FICA', true, ['max_age_days' => 90]],
    ['Marriage certificate', null, 'Identity & FICA', true, ['show_if' => [['marital_status', 'in', $married]]]],
    ['Antenuptial contract', null, 'Identity & FICA', true, ['show_if' => [['marital_status', 'in', $anc]]]],
    ['Divorce order and settlement agreement', null, 'Identity & FICA', false, ['show_if' => [['marital_status', 'is', 'Divorced']]]],
];
$incomeDocs = [
    ['Latest 3 months payslips', null, 'Income', true, ['show_if' => [['employment_type', 'in', $payslip]], 'multiple' => true, 'max_age_days' => 100]],
    ['Latest 3 months bank statements (salary account)', 'Stamped by the bank or downloaded from internet banking, showing your salary going in.', 'Income', true, ['show_if' => [['employment_type', 'in', ['Salaried (permanent)', 'Contract / temporary']]], 'multiple' => true, 'max_age_days' => 100]],
    ['Latest 6 months bank statements', null, 'Income', true, ['show_if' => [['employment_type', 'in', ['Commission earner', 'Self-employed / business owner']]], 'multiple' => true, 'max_age_days' => 100]],
    ['Employment contract', 'For contract or temporary work, showing the end date.', 'Income', true, ['show_if' => [['employment_type', 'is', 'Contract / temporary']]]],
    ['Latest 2 years annual financial statements', 'Signed by your accountant.', 'Income', true, ['show_if' => [['employment_type', 'is', 'Self-employed / business owner']], 'multiple' => true]],
    ['Latest tax return (ITA34)', null, 'Income', true, ['show_if' => [['employment_type', 'is', 'Self-employed / business owner']]]],
    ["Accountant's letter confirming income", null, 'Income', false, ['show_if' => [['employment_type', 'is', 'Self-employed / business owner']]]],
    ['Proof of pension or annuity income', null, 'Income', true, ['show_if' => [['employment_type', 'is', 'Retired / pensioner']]]],
    ["Co-applicant's ID", null, 'Joint applicant', true, ['show_if' => [['joint', 'is', 'Yes']]]],
    ["Co-applicant's latest 3 months payslips", 'Or 6 months bank statements if self-employed.', 'Joint applicant', true, ['show_if' => [['joint', 'is', 'Yes']], 'multiple' => true]],
];
$propertyDocs = [
    ['Signed offer to purchase', 'All pages, signed by buyer and seller.', 'Property', true, ['show_if' => [['otp_signed', 'is', 'Yes']]]],
    ['Developer sale agreement and plans', null, 'Property', false, ['show_if' => [['purchase_type', 'is', 'A new development']]]],
];
$businessDocs = [
    ['Company registration documents (CIPC CoR 14.3)', null, 'Business', true, ['client_types' => ['company']]],
    ['Resolution authorising the purchase and the bond', null, 'Business', true, ['client_types' => ['company', 'trust']]],
    ["Directors' / members' IDs and proof of residence", null, 'Business', true, ['client_types' => ['company'], 'multiple' => true]],
    ['Latest 2 years company financial statements', null, 'Business', true, ['client_types' => ['company'], 'multiple' => true]],
    ['Trust deed and amendments', null, 'Business', true, ['client_types' => ['trust']]],
    ['Letters of authority (Master of the High Court)', null, 'Business', true, ['client_types' => ['trust']]],
    ["Trustees' IDs and proof of residence", null, 'Business', true, ['client_types' => ['trust'], 'multiple' => true]],
];

return [
    'settings' => [
        'company_name' => 'Mackenzie Bonds', 'system_name' => 'Mackenzie Bonds CRM',
        'company_website' => 'https://mackenziebonds.com', 'company_phone' => '+27 65 971 7034', 'company_email' => 'lesedil@mackenziebonds.com',
        'company_address' => '385 Poinsettia Street, Sinoville, Pretoria, 0001',
        'compliance_line' => 'MORCSA-accredited · NCA & POPIA aligned', 'office_hours' => 'Mon–Fri, 08:00–17:00',
        'support_whatsapp' => '+27 65 971 7034',
        'portal_welcome' => 'Your partner in property finance. Apply once — we submit to South Africa\'s major banks, negotiate your rate and keep you updated until the keys are in your hand.',
        'modules_off' => ['listings', 'rentals', 'inspections', 'insights'],
    ],

    'client_types' => [
        ['individual', 'Individual', 'Buying or refinancing a home in your own name.', 'user', false, false],
        ['couple', 'Couple / joint applicants', 'Applying together with a spouse or partner.', 'team', false, false],
        ['estate_agent', 'Estate agent / agency', 'Refer your buyers and track their bond applications.', 'listings', true, true],
        ['company', 'Company (Pty) Ltd / CC', 'Buying property in a company name.', 'building', true, false],
        ['trust', 'Trust', 'Buying property in a family or business trust.', 'shield', true, false],
        ['developer', 'Property developer', 'Finance for buyers in your development.', 'building', true, true],
        ['attorney', 'Conveyancing attorney', 'Track registrations and refer clients.', 'contracts', true, true],
    ],

    'banks' => [['Absa', '#dc0032'], ['FNB', '#009999'], ['Nedbank', '#006341'], ['Standard Bank', '#0033a1'], ['Investec', '#003a5d'], ['SA Home Loans', '#e35205'], ['Capitec', '#00447c']],

    'services' => [
        [
            'name' => 'Pre-approval', 'slug' => 'pre-approval', 'icon' => 'calculator', 'turnaround' => 'Within 48 hours', 'goes_to_banks' => false, 'needs_credit_consent' => true,
            'summary' => 'Find out what you can afford before you make an offer — free.',
            'description' => 'We check your income, expenses and credit profile and give you a pre-approval certificate you can show sellers and estate agents. It costs you nothing and does not commit you to anything.',
            'fields' => array_merge($forClient, $applicant, $income, [
                ['price_range', 'Price of the home you have in mind', 'money', null, false, ['section' => 'What you are looking for', 'width' => 'half']],
                ['area', 'Area(s) you are looking in', 'text', null, false, ['section' => 'What you are looking for', 'width' => 'half']],
            ]),
            'documents' => array_merge(array_slice($fica, 0, 2), array_slice($incomeDocs, 0, 3), [$incomeDocs[3], $incomeDocs[4], $incomeDocs[7], $incomeDocs[8], $incomeDocs[9]]),
        ],
        [
            'name' => 'Bond application', 'slug' => 'bond-application', 'icon' => 'home', 'turnaround' => 'Bank feedback in 3–7 working days', 'needs_credit_consent' => true,
            'summary' => 'A full home-loan application, submitted to several banks at once.',
            'description' => 'We prepare one complete application, submit it to the major banks, negotiate the interest rate and coordinate the attorneys until your bond is registered. Our fee is paid by the bank — there is no cost to you.',
            'fields' => array_merge($forClient, $entity, $applicant, $income, $property),
            'documents' => array_merge($fica, $incomeDocs, $propertyDocs, $businessDocs),
        ],
        [
            'name' => 'Credit check', 'slug' => 'credit-check', 'icon' => 'shield', 'turnaround' => 'Same day', 'goes_to_banks' => false, 'needs_credit_consent' => true,
            'summary' => 'Your credit report and score, explained by a consultant.',
            'description' => 'With your consent we pull your credit report, explain what lenders will see and what to fix before you apply.',
            'fields' => array_merge($forClient, array_slice($applicant, 1, 4), [
                ['concerns', 'Anything you are worried about on your record?', 'textarea', null, false, ['section' => 'About your credit']],
            ]),
            'documents' => [$fica[0]],
        ],
        [
            'name' => 'Switch or refinance my bond', 'slug' => 'switch-bond', 'icon' => 'payments', 'turnaround' => 'Bank feedback in 5–10 working days', 'needs_credit_consent' => true,
            'summary' => 'Move your home loan to a bank that gives you a better rate.',
            'description' => 'We compare offers from the major banks for your existing home and handle the cancellation and new registration with the attorneys.',
            'fields' => array_merge($applicant, $income, [
                ['current_lender', 'Bank that holds your bond today', 'select', array_slice($banks, 0, 6) + [6 => 'Other'], true, ['section' => 'Your current bond', 'width' => 'half']],
                ['outstanding_balance', 'Outstanding balance', 'money', null, true, ['section' => 'Your current bond', 'width' => 'half', 'maps_to' => 'loan_amount']],
                ['current_rate', 'Current interest rate (%)', 'number', null, false, ['section' => 'Your current bond', 'width' => 'half']],
                ['property_value', 'Estimated property value', 'money', null, true, ['section' => 'Your current bond', 'width' => 'half', 'maps_to' => 'purchase_price']],
                ['property_address', 'Property address', 'text', null, true, ['section' => 'Your current bond', 'maps_to' => 'property_address']],
                ['switch_reason', 'Why do you want to switch?', 'checkbox', ['Lower interest rate', 'Lower instalment', 'Access equity', 'Consolidate debt', 'Other'], false, ['section' => 'Your current bond']],
            ]),
            'documents' => array_merge(array_slice($fica, 0, 5), array_slice($incomeDocs, 0, 8), [
                ['Latest home-loan statement', null, 'Property', true, []],
                ['Latest municipal rates account', null, 'Property', false, []],
            ]),
        ],
        [
            'name' => 'Further loan / access equity', 'slug' => 'further-loan', 'icon' => 'wallet', 'turnaround' => 'Within 5 working days', 'needs_credit_consent' => true,
            'summary' => 'Borrow against the value you have built up in your home.',
            'description' => 'Renovations, studies or consolidating expensive debt — we apply for a further loan or re-advance on your existing bond.',
            'fields' => array_merge(array_slice($applicant, 0, 7), array_slice($income, 0, 8), [
                ['current_lender', 'Bank that holds your bond', 'select', array_slice($banks, 0, 6) + [6 => 'Other'], true, ['section' => 'The loan', 'width' => 'half']],
                ['amount_needed', 'Amount you need', 'money', null, true, ['section' => 'The loan', 'width' => 'half', 'maps_to' => 'loan_amount']],
                ['purpose', 'What is it for?', 'select', ['Renovations / extensions', 'Debt consolidation', 'Education', 'Business', 'Other'], true, ['section' => 'The loan']],
                ['property_address', 'Property address', 'text', null, true, ['section' => 'The loan', 'maps_to' => 'property_address']],
            ]),
            'documents' => array_merge(array_slice($fica, 0, 3), array_slice($incomeDocs, 0, 8), [
                ['Latest home-loan statement', null, 'Property', true, []],
                ['Quotes or plans for the work', 'For renovations or extensions.', 'Property', false, ['show_if' => [['purpose', 'is', 'Renovations / extensions']]]],
            ]),
        ],
        [
            'name' => 'Building loan', 'slug' => 'building-loan', 'icon' => 'building', 'turnaround' => 'Within 10 working days', 'needs_credit_consent' => true,
            'summary' => 'Finance to build your home on a plot — paid out as the build progresses.',
            'description' => 'We arrange a plot-and-plan or building loan, check your builder is NHBRC registered and help with the progress payments.',
            'fields' => array_merge(array_slice($applicant, 0, 7), array_slice($income, 0, 8), array_slice($income, 8), [
                ['own_plot', 'Do you already own the plot?', 'yesno', $yes, true, ['section' => 'The build']],
                ['plot_price', 'Price of the plot', 'money', null, true, ['section' => 'The build', 'width' => 'half', 'show_if' => [['own_plot', 'is', 'No']], 'maps_to' => 'purchase_price']],
                ['build_cost', 'Building contract amount', 'money', null, true, ['section' => 'The build', 'width' => 'half', 'maps_to' => 'loan_amount']],
                ['property_address', 'Plot address / ERF', 'text', null, true, ['section' => 'The build', 'maps_to' => 'property_address']],
                ['builder', 'Builder and NHBRC registration number', 'text', null, true, ['section' => 'The build']],
                ['plans_approved', 'Are the building plans approved by the municipality?', 'yesno', $yes, true, ['section' => 'The build']],
            ]),
            'documents' => array_merge(array_slice($fica, 0, 5), array_slice($incomeDocs, 0, 10), [
                ['Approved building plans', null, 'Property', true, ['show_if' => [['plans_approved', 'is', 'Yes']]]],
                ['Signed building contract with specifications', null, 'Property', true, []],
                ['NHBRC enrolment certificate', 'From your builder.', 'Property', true, []],
                ['Title deed of the plot', null, 'Property', false, ['show_if' => [['own_plot', 'is', 'Yes']]]],
                ['Offer to purchase for the plot', null, 'Property', true, ['show_if' => [['own_plot', 'is', 'No']]]],
            ]),
        ],
        [
            'name' => 'First-home subsidy (FLISP)', 'slug' => 'flisp', 'icon' => 'shield', 'turnaround' => 'We guide you step by step', 'client_types' => ['individual', 'couple'],
            'summary' => 'Earn between R3 501 and R22 000 a month? Government may help with your deposit.',
            'description' => 'The First Home Finance subsidy (FLISP) helps first-time buyers with a once-off amount towards the deposit. We check whether you qualify and apply for it together with your bond.',
            'fields' => array_merge(array_slice($applicant, 1, 7), [
                ['household_income', 'Gross household income a month', 'money', null, true, ['section' => 'Qualifying', 'width' => 'half', 'help' => 'Combined income of you and your spouse/partner.']],
                ['owned_before', 'Have you or your spouse owned property before?', 'yesno', $yes, true, ['section' => 'Qualifying', 'width' => 'half']],
                ['had_subsidy', 'Have you received a housing subsidy before?', 'yesno', $yes, true, ['section' => 'Qualifying', 'width' => 'half']],
                ['purchase_price', 'Price of the home', 'money', null, false, ['section' => 'Qualifying', 'width' => 'half', 'maps_to' => 'purchase_price']],
            ]),
            'documents' => array_merge(array_slice($fica, 0, 4), [
                $incomeDocs[0], $incomeDocs[1],
                ['Affidavit: first-time home owner', 'We send you the form to complete and sign at the police station.', 'Identity & FICA', true, []],
            ]),
        ],
        [
            'name' => 'Credit coaching', 'slug' => 'credit-coaching', 'icon' => 'courses', 'turnaround' => 'A consultant calls you', 'goes_to_banks' => false,
            'summary' => 'Not ready yet? We build a plan to get you bond-ready.',
            'description' => 'We look at your credit profile and budget and give you a clear plan — what to pay off, what to avoid and when to apply.',
            'fields' => array_merge(array_slice($applicant, 1, 4), [
                ['goal', 'When would you like to buy?', 'select', ['Within 6 months', 'In 6–12 months', 'In 1–2 years', 'Not sure yet'], true, ['section' => 'Your goal', 'width' => 'half']],
                ['budget', 'Price you are aiming for', 'money', null, false, ['section' => 'Your goal', 'width' => 'half']],
                ['concerns', 'What is holding you back today?', 'textarea', null, false, ['section' => 'Your goal']],
            ]),
            'documents' => [],
        ],
    ],

    // Mackenzie's bond process (the CRM process flow), with what the client sees in their tracker.
    'stages' => [
        // [name, colour, client label, client description, client visible, email the client]
        ['New application', '#eddcb0', 'Application received', 'We have your application and a consultant is looking at it.', true, true],
        ['Intake captured', '#e2cb8c', 'Reviewing your details', 'Your consultant is checking your details and may call you.', true, false],
        ['FICA documents requested', '#d9bd6e', 'Documents needed', 'Please upload the documents listed below.', true, true],
        ['FICA verified', '#c9a13b', 'Documents verified', 'Your documents are checked and verified.', true, true],
        ['Submitted to banks', '#a88420', 'Submitted to banks', 'Your application is with the banks.', true, true],
        ['Bank decision', '#9c7a1a', 'Banks are deciding', 'The banks are assessing your application — usually 3 to 7 working days.', true, false],
        ['Loan amount approved', '#86660f', 'Approved', 'Good news — a bank has approved your loan. Your consultant will take you through the offer.', true, true],
        ['Grant accepted', '#6e520c', 'Offer accepted', 'You accepted the bank\'s offer. The attorneys are next.', true, true],
        ['Attorneys instructed', '#5c440a', 'With the attorneys', 'The bond attorneys are preparing the documents. They will contact you to sign.', true, true],
        ['Lodged at the Deeds Office', '#4a3708', 'Lodged at the Deeds Office', 'Your bond is lodged. Registration usually follows in 7 to 10 working days.', true, true],
        ['Registered', '#3a2d08', 'Registered', 'Your bond is registered. Congratulations on your property!', true, true],
    ],
];
