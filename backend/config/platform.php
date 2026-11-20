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
        'token' => env('CPANEL_API_TOKEN'),    // cPanel → Security → Manage API Tokens
    ],

    // Each agency's files go in tenants/{id}/ on the platform's own Bunny storage zone (or local disk).
    'files_folder' => 'tenants/{id}',

    // Admin to create in a new workspace when none is given.
    'trial_days' => (int) env('PLATFORM_TRIAL_DAYS', 14),
];
