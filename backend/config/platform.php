<?php

/*
| SaaS platform (saas branch). With PLATFORM_ENABLED=false the app runs exactly like the single-company Morena CRM.
|
| With it on, every agency ("tenant") lives at {slug}.CENTRAL_DOMAIN (always a subdomain of OUR domain, covered by a
| wildcard DNS record + wildcard SSL) and has its own database. The bare domain and www serve the marketing site,
| sign-up and the platform console. The platform's own tables (tenants, plans, billing, the shared job queue) live on
| the "central" connection.
*/

return [
    'enabled' => (bool) env('PLATFORM_ENABLED', false),

    'product_name' => env('PLATFORM_PRODUCT_NAME', 'Morena CRM'),

    // e.g. morenacrm.co.za — agencies are {slug}.morenacrm.co.za
    'central_domain' => env('CENTRAL_DOMAIN', 'morenacrm.test'),

    // Links to workspaces: https in production; local testing can use http and a port (e.g. acme.localhost:8100).
    'url_scheme' => env('PLATFORM_URL_SCHEME', 'https'),
    'url_port' => env('PLATFORM_URL_PORT'),

    // Hosts that serve the central site rather than an agency.
    'central_hosts' => array_filter(array_map('trim', explode(',', (string) env('CENTRAL_HOSTS', '')))),

    'reserved_slugs' => ['www', 'app', 'api', 'admin', 'mail', 'smtp', 'imap', 'pop', 'ftp', 'cpanel', 'webmail', 'whm',
        'status', 'help', 'docs', 'cdn', 'static', 'assets', 'billing', 'pay', 'support', 'blog', 'dev', 'staging', 'test',
        'demo', 'platform', 'central', 'root', 'morena'],

    'databases' => [
        // How a new agency database is created: cpanel (UAPI, shared hosting), mysql (CREATE DATABASE, VPS), sqlite (local/tests).
        'driver' => env('TENANT_DB_DRIVER', 'mysql'),
        // cPanel puts the account name in front of every database: "morenau6r4c3_" + "t_acme".
        'prefix' => env('TENANT_DB_PREFIX', ''),
        'name' => 't_{slug}',
        // The database user that is given access to each new database (the same user as the central database).
        'username' => env('TENANT_DB_USERNAME', env('DB_USERNAME')),
        // The connection template switched to each agency's database.
        'template' => env('TENANT_DB_TEMPLATE', env('DB_CONNECTION', 'mysql')),
        'sqlite_path' => env('TENANT_SQLITE_PATH', storage_path('tenants')),
    ],

    'cpanel' => [
        'host' => env('CPANEL_HOST'),          // https://server.example.com:2083
        'user' => env('CPANEL_USER'),          // the cPanel account name
        'token' => env('CPANEL_API_TOKEN'),    // cPanel → Security → Manage API Tokens (if the host offers it)
        'password' => env('CPANEL_PASSWORD'),  // …or the cPanel login password (UAPI Basic auth)
        'auth' => env('CPANEL_AUTH'),          // …or "cli": the server's own uapi program, no password needed
        'uapi_bin' => env('CPANEL_UAPI_BIN', '/usr/bin/uapi'),
    ],

    // Each agency's files go in tenants/{id}/ on the platform's own Bunny storage zone (or local disk).
    'files_folder' => 'tenants/{id}',

    'trial_days' => (int) env('PLATFORM_TRIAL_DAYS', 14),

    // New sign-ups from the website, and how agencies reach us (all can be changed in the console: Settings).
    'signups_open' => (bool) env('PLATFORM_SIGNUPS_OPEN', true),
    'support' => ['email' => env('PLATFORM_SUPPORT_EMAIL', env('PLATFORM_BILLING_EMAIL', 'billing@morenacrm.co.za')), 'phone' => env('PLATFORM_SUPPORT_PHONE'), 'whatsapp' => env('PLATFORM_SUPPORT_WHATSAPP'), 'careers' => env('PLATFORM_CAREERS_EMAIL')],

    // Our own details on tax invoices to agencies.
    'billing' => [
        'legal_name' => env('PLATFORM_LEGAL_NAME', 'Morena CRM (Pty) Ltd'),
        'vat_number' => env('PLATFORM_VAT_NUMBER'),
        'address' => env('PLATFORM_ADDRESS', 'South Africa'),
        'email' => env('PLATFORM_BILLING_EMAIL', 'billing@morenacrm.co.za'),
        'vat_rate' => 15,
        // Missed payments: retry the card on these days after the due date, then pause (read-only), lock, cancel.
        'retry_days' => [1, 3, 5],
        'suspend_after_days' => 7,
        'lock_after_days' => 21,
        'cancel_after_days' => 60,
        'trial_reminder_days' => [4, 1, 0],
    ],

    // PayFast (Settings → Integration in the PayFast dashboard). Recurring billing / tokenization must be enabled.
    'payfast' => [
        'merchant_id' => env('PAYFAST_MERCHANT_ID'),
        'merchant_key' => env('PAYFAST_MERCHANT_KEY'),
        'passphrase' => env('PAYFAST_PASSPHRASE'),
        'sandbox' => (bool) env('PAYFAST_SANDBOX', true),
        // Ask PayFast to confirm every notification (always on in production).
        'validate_itn' => (bool) env('PAYFAST_VALIDATE_ITN', true),
    ],
];
