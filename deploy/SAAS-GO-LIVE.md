# SaaS go-live guide (saas branch)

Follow this once, in order, on the **new** cPanel account. Morena's own system (`main` branch on `app.morenagroup.co.za`) is not touched.

## 1. Domain and DNS

1. Register the domain (planned: `morenacrm.co.za`). Point its nameservers at the new cPanel server, so cPanel manages the DNS. AutoSSL can then issue the wildcard certificate.
2. In cPanel's **Zone Editor**, add an `A` record for `*` (wildcard) pointing to the server's IP. The bare domain and `www` already point there.
3. In **Domains**, add `*.morenacrm.co.za` as a subdomain whose document root is the **same folder** as the main domain: `…/crm/public`.
4. Under **SSL/TLS Status**, run AutoSSL and make sure `morenacrm.co.za`, `www.` and `*.morenacrm.co.za` are covered. If AutoSSL can't issue the wildcard, buy a wildcard certificate and install it under **SSL/TLS → Manage SSL**.

## 2. Databases

1. In **MySQL Databases**, create the **central** database, e.g. `cpuser_crm_central`.
2. Create one database user and give it ALL PRIVILEGES on the central database.
3. Under **Security → Manage API Tokens**, create a token, e.g. "crm-platform". The platform uses it to create a separate database for each agency and give that user access.

## 3. Files and `.env`

Upload the release zip (built from the `saas` branch with `.\deploy\build-release.ps1`) and extract it. Copy `.env.example` to `.env`, then set:

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://morenacrm.co.za
PLATFORM_ENABLED=true
PLATFORM_PRODUCT_NAME="Morena CRM"
CENTRAL_DOMAIN=morenacrm.co.za
SESSION_DOMAIN=                       # leave EMPTY: each agency keeps its own cookie
SANCTUM_STATEFUL_DOMAINS=*.morenacrm.co.za

DB_CONNECTION=mysql
DB_DATABASE=cpuser_crm_central        # same as the central database
DB_USERNAME=cpuser_crm
DB_PASSWORD=…
CENTRAL_DB_DATABASE=cpuser_crm_central
CENTRAL_DB_USERNAME=cpuser_crm
CENTRAL_DB_PASSWORD=…
DB_QUEUE_CONNECTION=central

TENANT_DB_DRIVER=cpanel
TENANT_DB_PREFIX=cpuser_
TENANT_DB_USERNAME=cpuser_crm
CPANEL_HOST=https://SERVER-HOSTNAME:2083
CPANEL_USER=cpuser
CPANEL_API_TOKEN=…

FILESYSTEM_DISK=bunny                 # the NEW Bunny account's storage zone (files go to tenants/{id}/)
BUNNY_STORAGE_ZONE=…
BUNNY_STORAGE_PASSWORD=…
BUNNY_STORAGE_REGION=jh
BACKUP_DRIVER=bunny                   # a SECOND zone, only for database backups
BACKUP_BUNNY_ZONE=…
BACKUP_BUNNY_PASSWORD=…

PAYFAST_MERCHANT_ID=…
PAYFAST_MERCHANT_KEY=…
PAYFAST_PASSPHRASE=…                  # set the same passphrase in PayFast → Settings → Developer settings
PAYFAST_SANDBOX=true                  # first test in sandbox; change to false to go live
PLATFORM_LEGAL_NAME="…(Pty) Ltd"
PLATFORM_VAT_NUMBER=…
PLATFORM_BILLING_EMAIL=billing@morenacrm.co.za

MAIL_MAILER=smtp
…                                     # a real mailbox, e.g. noreply@morenacrm.co.za
```

Run `php artisan key:generate` once. In this repository, never commit `.env` or any key.

## 4. First deploy (temporary cron, like Morena's)

```
cd /home/cpuser/crm && /opt/cpanel/ea-php83/root/usr/bin/php artisan crm:deploy && php artisan plans:seed && php artisan platform:user you@yourdomain "Your Name" --role=owner
```

The last command prints a **temporary password**. Sign in at `https://morenacrm.co.za/console/`, scan the two-factor QR code with an authenticator app, and the console opens.

Then add the **permanent** cron (every minute):

```
* * * * * cd /home/cpuser/crm && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

The cron runs the following:

| Job | When |
|---|---|
| The job queue | Every minute |
| Unfinished sign-ups, resumed | Every 5 minutes |
| Storage usage | 01:30 |
| Agency backups (30 days kept) | 03:00 |
| Billing | 08:00 |
| Each agency's own daily jobs (reminders, digests, mailings, insights) | As before |

## 5. Check everything

```
php artisan platform:doctor
```

Fix every **FAIL**. Each WARN line says what it means.

## 6. Test with PayFast sandbox

1. On the website, sign up a test agency. Its workspace should open by itself.
2. In the console, open the agency and use **New invoice** for a small amount (or create the agency with **New agency** and a 0-day trial, then run `php artisan billing:run`).
3. On the agency's Billing page, press **Pay**. Use the PayFast sandbox card details from PayFast's docs.
4. Confirm the invoice shows **Paid** and the card shows **Saved**.
5. Test a failed charge: save a sandbox card that declines, make another invoice in the console and press **Charge the saved card**. Check that a "Payment failed" email arrives and that after 7 days the workspace is read-only. Pay again and confirm it opens at once.
6. Set `PAYFAST_SANDBOX=false`, then run `php artisan optimize`. You're live.

## The console (`/console/`)

| Section | What it does |
|---|---|
| Dashboard | Revenue, agencies, trials ending, what needs attention |
| All agencies / New agency | Every agency with its package, usage, invoices, people, notes, backups and history; create one by hand, with its own price if agreed |
| Invoices, Payments, Collections, Packages | Create, send, charge, mark paid or void invoices; chase overdue ones; edit packages and prices (the website follows) |
| Sales leads, Messages | Website enquiries on a board; announcements inside workspaces and emails to agencies |
| Blog, Help centre, Careers, Status page | Everything on those website pages: write, schedule, publish, reorder and delete; pictures; job applications; incidents and maintenance |
| System, Activity log, Team, Settings | Health, jobs and backups; everything our people did; our people and their roles (owner, support, finance, sales, website); product name, support details, sign-ups on/off, trial and overdue rules, invoice details |

Settings saved in the console win over `.env`. Keys and passwords stay in `.env`.

## 7. Website

The designed marketing site is already in `public/site/` and connected; `deploy/site-contract.md` explains how. Sign-ups are fully automatic: website form → workspace created → free trial → PayFast invoice when the trial ends. Plan prices, limits and modules on the website come live from Console → Packages, so edit them there, not in the pages.

## 8. Mobile apps

- **Shared app:** run `APP_VARIANT=platform eas build --profile platform`. It needs its own EAS project; set `PLATFORM_EAS_PROJECT_ID` and the store listings.
- **Branded app (add-on):** follow `mobile/tenants/README.md`, or run the **Branded app** GitHub Action.
- **Same-day fixes without a store release:** `eas update --branch production`.

## 9. Routine

- **Each release:** upload, extract, then run the `crm:deploy` cron once. It updates the central database and then every agency's database.
- **Restore an agency:** download its `.sql.gz` from the backups zone at `tenants/{id}/backups/`, create an empty database, and import the file into it.
- **An agency leaves:** cancel it in the console. Its backups and files stay for 30 days, so a copy of its data can be given. After that, delete its database in cPanel and its `tenants/{id}/` folder in both Bunny zones.
- **Move to a VPS later:** set `TENANT_DB_DRIVER=mysql`, give the database user CREATE/DROP rights, and copy the databases across. No code changes are needed.
