<?php

namespace Database\Seeders;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingSetting;
use App\Models\Accounting\PayrollTaxTable;
use App\Models\Accounting\TaxRate;
use Illuminate\Database\Seeder;

/**
 * Default chart of accounts for a South African estate agency (VAT vendor). Idempotent — only fills in what's
 * missing, so it is safe on a live system. Admins can add, rename and archive accounts afterwards; accounts with a
 * system_key are used by automatic postings and can be renamed but not archived.
 */
class ChartOfAccountsSeeder extends Seeder
{
    // code, name, type, subtype, system_key
    public const ACCOUNTS = [
        ['1000', 'Business Current Account', 'asset', 'bank', 'bank_main'],
        ['1010', 'Savings / Call Account', 'asset', 'bank', null],
        ['1050', 'Petty Cash', 'asset', 'bank', null],
        ['1100', 'Accounts Receivable (Debtors)', 'asset', 'receivable', 'ar'],
        ['1200', 'Prepayments & Deposits Paid', 'asset', 'current_asset', null],
        ['1300', 'VAT Input', 'asset', 'vat_input', 'vat_input'],
        ['1500', 'Office Equipment', 'asset', 'fixed_asset', null],
        ['1510', 'Computer Equipment', 'asset', 'fixed_asset', null],
        ['1520', 'Furniture & Fittings', 'asset', 'fixed_asset', null],
        ['1530', 'Motor Vehicles', 'asset', 'fixed_asset', null],
        ['1590', 'Accumulated Depreciation', 'asset', 'fixed_asset', null],

        ['2000', 'Accounts Payable (Creditors)', 'liability', 'payable', 'ap'],
        ['2100', 'Agent Commissions Payable', 'liability', 'current_liability', null],
        ['2200', 'VAT Output', 'liability', 'vat_output', 'vat_output'],
        ['2210', 'VAT Payable to SARS', 'liability', 'current_liability', 'vat_payable'],
        ['2300', 'PAYE Payable', 'liability', 'current_liability', 'paye_payable'],
        ['2310', 'UIF Payable', 'liability', 'current_liability', 'uif_payable'],
        ['2320', 'SDL Payable', 'liability', 'current_liability', 'sdl_payable'],
        ['2330', 'Net Salaries Payable', 'liability', 'current_liability', 'salaries_payable'],
        ['2340', 'Provident Fund Payable', 'liability', 'current_liability', null],
        ['2400', 'Accrued Expenses', 'liability', 'current_liability', null],
        ['2500', 'Credit Card', 'liability', 'current_liability', null],
        ['2700', 'Long-term Loan', 'liability', 'long_term_liability', null],
        ['2800', "Directors' Loan Accounts", 'liability', 'long_term_liability', null],

        ['3000', 'Share Capital', 'equity', 'equity', null],
        ['3100', 'Retained Earnings', 'equity', 'retained_earnings', 'retained_earnings'],
        ['3200', 'Dividends Declared', 'equity', 'equity', null],
        ['3900', 'Opening Balance Equity', 'equity', 'equity', 'opening_balance'],

        ['4000', 'Sales Commission Income', 'income', 'revenue', 'commission_income'],
        ['4010', 'Rental Management Fees (PayProp)', 'income', 'revenue', null],
        ['4020', 'Letting Fees', 'income', 'revenue', null],
        ['4030', 'Bond Origination Fees (Mackenzie Bonds)', 'income', 'revenue', null],
        ['4100', 'Referral Fees Received', 'income', 'revenue', null],
        ['4200', 'Interest Received', 'income', 'other_income', null],
        ['4900', 'Sundry Income', 'income', 'other_income', null],

        ['5000', 'Agent Commission Payouts', 'expense', 'cost_of_sales', 'agent_commission'],
        ['5010', 'Referral Fees Paid', 'expense', 'cost_of_sales', null],
        ['6000', 'Advertising & Property Portals', 'expense', 'operating_expense', null],
        ['6010', 'Bank Charges', 'expense', 'operating_expense', 'bank_charges'],
        ['6020', 'Salaries & Wages', 'expense', 'operating_expense', 'salaries'],
        ['6025', 'Employer UIF & SDL', 'expense', 'operating_expense', 'employer_contributions'],
        ['6027', 'Provident Fund Contributions', 'expense', 'operating_expense', null],
        ['6030', 'Rent', 'expense', 'operating_expense', null],
        ['6040', 'Telephone & Internet', 'expense', 'operating_expense', null],
        ['6050', 'Electricity & Water', 'expense', 'operating_expense', null],
        ['6060', 'Fuel & Travel', 'expense', 'operating_expense', null],
        ['6065', 'Accommodation', 'expense', 'operating_expense', null],
        ['6070', 'Insurance', 'expense', 'operating_expense', null],
        ['6080', 'PPRA, FFC & Professional Body Fees', 'expense', 'operating_expense', null],
        ['6085', 'Annual Returns (CIPC)', 'expense', 'operating_expense', null],
        ['6090', 'Accounting, Audit & Legal Fees', 'expense', 'operating_expense', null],
        ['6095', 'Payroll & Accounting Fees', 'expense', 'operating_expense', null],
        ['6100', 'Office Supplies & Stationery', 'expense', 'operating_expense', null],
        ['6110', 'Software & Subscriptions', 'expense', 'operating_expense', null],
        ['6120', 'Repairs & Maintenance', 'expense', 'operating_expense', null],
        ['6130', 'Training & CPD', 'expense', 'operating_expense', null],
        ['6140', 'Depreciation', 'expense', 'operating_expense', null],
        ['6150', 'Entertainment', 'expense', 'operating_expense', null],
        ['6900', 'Sundry Expenses', 'expense', 'operating_expense', null],
        ['7000', 'Interest Paid', 'expense', 'other_expense', null],
        ['8000', 'Income Tax', 'expense', 'other_expense', null],
    ];

    /** The rentals agency's own books: letting and management fees, its own bank, VAT, staff and costs. */
    public const RENTALS_ACCOUNTS = [
        ['1000', 'Rentals Business Account', 'asset', 'bank', 'bank_main'],
        ['1050', 'Petty Cash', 'asset', 'bank', null],
        ['1100', 'Accounts Receivable (Landlords & Tenants)', 'asset', 'receivable', 'ar'],
        ['1150', 'Fees Due from the Trust Account', 'asset', 'current_asset', 'trust_fees_receivable'],
        ['1200', 'Prepayments & Deposits Paid', 'asset', 'current_asset', null],
        ['1300', 'VAT Input', 'asset', 'vat_input', 'vat_input'],
        ['1500', 'Office & Computer Equipment', 'asset', 'fixed_asset', null],
        ['1590', 'Accumulated Depreciation', 'asset', 'fixed_asset', null],

        ['2000', 'Accounts Payable (Creditors)', 'liability', 'payable', 'ap'],
        ['2100', 'Rental Agent Commissions Payable', 'liability', 'current_liability', null],
        ['2200', 'VAT Output', 'liability', 'vat_output', 'vat_output'],
        ['2210', 'VAT Payable to SARS', 'liability', 'current_liability', 'vat_payable'],
        ['2300', 'PAYE Payable', 'liability', 'current_liability', 'paye_payable'],
        ['2310', 'UIF Payable', 'liability', 'current_liability', 'uif_payable'],
        ['2320', 'SDL Payable', 'liability', 'current_liability', 'sdl_payable'],
        ['2330', 'Net Salaries Payable', 'liability', 'current_liability', 'salaries_payable'],
        ['2340', 'Provident Fund Payable', 'liability', 'current_liability', null],
        ['2400', 'Accrued Expenses', 'liability', 'current_liability', null],

        ['3100', 'Retained Earnings', 'equity', 'retained_earnings', 'retained_earnings'],
        ['3900', 'Opening Balance Equity', 'equity', 'equity', 'opening_balance'],

        ['4000', 'Letting Fees (Placement)', 'income', 'revenue', 'commission_income'],
        ['4010', 'Rental Management Fees', 'income', 'revenue', 'management_fees'],
        ['4020', 'Lease Renewal Fees', 'income', 'revenue', null],
        ['4030', 'Admin, Lease & Application Fees', 'income', 'revenue', null],
        ['4040', 'Inspection Fees', 'income', 'revenue', null],
        ['4050', 'Procurement / Maintenance Coordination Fees', 'income', 'revenue', null],
        ['4200', 'Interest Received', 'income', 'other_income', null],
        ['4900', 'Sundry Income', 'income', 'other_income', null],

        ['5000', 'Rental Agent Commission Payouts', 'expense', 'cost_of_sales', 'agent_commission'],
        ['5010', 'Tenant Screening & Credit Checks', 'expense', 'cost_of_sales', null],
        ['6000', 'Advertising & Property Portals', 'expense', 'operating_expense', null],
        ['6010', 'Bank Charges', 'expense', 'operating_expense', 'bank_charges'],
        ['6020', 'Salaries & Wages', 'expense', 'operating_expense', 'salaries'],
        ['6025', 'Employer UIF & SDL', 'expense', 'operating_expense', 'employer_contributions'],
        ['6027', 'Provident Fund Contributions', 'expense', 'operating_expense', null],
        ['6030', 'Rent & Office Costs', 'expense', 'operating_expense', null],
        ['6040', 'Telephone & Internet', 'expense', 'operating_expense', null],
        ['6060', 'Fuel & Travel', 'expense', 'operating_expense', null],
        ['6065', 'Accommodation', 'expense', 'operating_expense', null],
        ['6080', 'PPRA, FFC & Trust Audit Fees', 'expense', 'operating_expense', null],
        ['6085', 'Annual Returns (CIPC)', 'expense', 'operating_expense', null],
        ['6090', 'Accounting & Legal Fees', 'expense', 'operating_expense', null],
        ['6095', 'Payroll & Accounting Fees', 'expense', 'operating_expense', null],
        ['6110', 'Software & Subscriptions', 'expense', 'operating_expense', null],
        ['6900', 'Sundry Expenses', 'expense', 'operating_expense', null],
    ];

    /**
     * The rental trust account (Property Practitioners Act 22 of 2019, s.54): money held for others. Everything in the bank
     * is owed to someone — landlords, tenants (deposits) or the agency (fees not yet transferred) — so the trust bank
     * always equals what is owed. No agency income or expenses live here.
     */
    public const TRUST_ACCOUNTS = [
        ['1000', 'Trust Bank Account', 'asset', 'bank', 'bank_main'],
        ['1010', 'Trust Investment Account (deposits)', 'asset', 'bank', 'trust_investment'],
        ['1100', 'Tenant Rent Receivable', 'asset', 'receivable', 'ar'],
        ['1300', 'VAT Input (pass-through)', 'asset', 'vat_input', 'vat_input'],

        ['2000', 'Contractors & Suppliers Payable', 'liability', 'payable', 'ap'],
        ['2100', 'Held for Landlords', 'liability', 'current_liability', 'landlord_payable'],
        ['2200', 'Tenant Deposits Held', 'liability', 'current_liability', 'tenant_deposits'],
        ['2210', 'Interest on Deposits Due to Tenants', 'liability', 'current_liability', 'deposit_interest'],
        ['2300', 'Fees Due to the Agency', 'liability', 'current_liability', 'agency_fees_due'],
        ['2350', 'VAT on Commercial Rent (pass-through)', 'liability', 'vat_output', 'vat_output'],
        ['2400', 'Unallocated Receipts', 'liability', 'current_liability', 'unallocated'],

        ['3100', 'Retained Earnings (should stay nil)', 'equity', 'retained_earnings', 'retained_earnings'],
        ['3900', 'Opening Balance (take-on)', 'equity', 'equity', 'opening_balance'],
    ];

    /** A new set of books gets its chart, settings and default bank the first time it is used. */
    public static function ensureBook(string $book): void
    {
        \App\Support\Book::run($book, function () use ($book) {
            if (! Account::exists()) {
                self::seedAccounts(['sales' => self::ACCOUNTS, 'rentals' => self::RENTALS_ACCOUNTS, 'trust' => self::TRUST_ACCOUNTS][$book]);
            }
            $settings = AccountingSetting::current();
            if (! $settings->default_bank_account_id) {
                $settings->update(['default_bank_account_id' => Account::where('system_key', 'bank_main')->value('id')]);
            }
        });
    }

    public static function seedAccounts(array $accounts): void
    {
        foreach ($accounts as [$code, $name, $type, $subtype, $key]) {
            $existing = $key ? Account::where('system_key', $key)->first() : null;
            if ($existing || Account::where('code', $code)->exists()) {
                continue;
            }
            Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype, 'system_key' => $key]);
        }
    }

    public function run(): void
    {
        foreach ([['Standard rate (15%)', 'STD', 15, true], ['Zero-rated (0%)', 'ZERO', 0, false], ['Exempt', 'EXEMPT', 0, false], ['No VAT', 'NONE', 0, false]] as [$name, $code, $rate, $default]) {
            TaxRate::firstOrCreate(['code' => $code], ['name' => $name, 'rate' => $rate, 'is_default' => $default]);
        }

        self::seedAccounts(self::ACCOUNTS);
        // Rentals books in use get accounts added to the default chart since (e.g. Accommodation, Provident Fund).
        \App\Support\Book::run('rentals', function () {
            if (Account::exists()) {
                self::seedAccounts(self::RENTALS_ACCOUNTS);
            }
        });

        // SARS 2025/26 tables (1 Mar 2025 – 28 Feb 2026). Add each new year from the Budget tables via Payroll → Tax tables.
        PayrollTaxTable::firstOrCreate(['label' => '2025/26'], [
            'starts_on' => '2025-03-01', 'ends_on' => '2026-02-28',
            'brackets' => [
                ['from' => 0, 'rate' => 18, 'base' => 0], ['from' => 237100, 'rate' => 26, 'base' => 42678],
                ['from' => 370500, 'rate' => 31, 'base' => 77362], ['from' => 512800, 'rate' => 36, 'base' => 121475],
                ['from' => 673000, 'rate' => 39, 'base' => 179147], ['from' => 857900, 'rate' => 41, 'base' => 251258],
                ['from' => 1817000, 'rate' => 45, 'base' => 644489],
            ],
            'rebate_primary' => 17235, 'rebate_secondary' => 9444, 'rebate_tertiary' => 3145,
            'medical_credit_main' => 364, 'medical_credit_additional' => 246,
            'uif_rate' => 1, 'uif_monthly_ceiling' => 17712, 'sdl_rate' => 1, 'sdl_annual_threshold' => 500000,
            'retirement_cap_percent' => 27.5, 'retirement_cap_annual' => 350000,
            'source_note' => 'SARS rates of tax for individuals, 2025/26 tax year. Verify against sars.gov.za before use.',
        ]);

        // SARS 2026/27 tables (1 Mar 2026 – 28 Feb 2027), from sars.gov.za rates of tax for individuals and medical tax credit rates.
        PayrollTaxTable::firstOrCreate(['label' => '2026/27'], [
            'starts_on' => '2026-03-01', 'ends_on' => '2027-02-28',
            'brackets' => [
                ['from' => 0, 'rate' => 18, 'base' => 0], ['from' => 245100, 'rate' => 26, 'base' => 44118],
                ['from' => 383100, 'rate' => 31, 'base' => 79998], ['from' => 530200, 'rate' => 36, 'base' => 125599],
                ['from' => 695800, 'rate' => 39, 'base' => 185215], ['from' => 887000, 'rate' => 41, 'base' => 259783],
                ['from' => 1878600, 'rate' => 45, 'base' => 666339],
            ],
            'rebate_primary' => 17820, 'rebate_secondary' => 9765, 'rebate_tertiary' => 3249,
            'medical_credit_main' => 376, 'medical_credit_additional' => 254,
            'uif_rate' => 1, 'uif_monthly_ceiling' => 17712, 'sdl_rate' => 1, 'sdl_annual_threshold' => 500000,
            'retirement_cap_percent' => 27.5, 'retirement_cap_annual' => 350000,
            'source_note' => 'SARS rates of tax for individuals and medical tax credit rates, 2027 tax year (1 Mar 2026 – 28 Feb 2027), sars.gov.za. UIF ceiling, SDL and retirement cap carried over from 2025/26 — confirm if they change.',
        ]);

        $settings = AccountingSetting::current();
        if (! $settings->default_bank_account_id) {
            $settings->update(['default_bank_account_id' => Account::where('system_key', 'bank_main')->value('id')]);
        }
    }
}
