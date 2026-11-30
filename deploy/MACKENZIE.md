# Mackenzie Bonds CRM — the `mackenzie` branch

The Morena CRM, branded for **Mackenzie Bonds** (bond originator), with a **client portal**, at
**https://app.mackenziebonds.com** on Mackenzie's own cPanel account.

| Address | What it is |
|---|---|
| `https://app.mackenziebonds.com/` | Opens the **client portal** (`/client/`): services, apply (no account needed to start), sign in / register, track applications |
| `https://app.mackenziebonds.com/auth/Login.html` | **Staff** sign-in (consultants, managers, admin) |

## What is different from `main`

- **Branding** — name, logo (`deploy/mackenzie-logo-source.png`), icons, gold colours on white. Done by
  `python deploy/mackenzie-brand.py` (safe to re-run). "Agent" reads **consultant** in the pages (`public/assets/vocab.js`).
- **Modules** switched off by default: Listings, Rentals & trust accounting, Inspections, Property Insights
  (Admin → Settings → Modules switches them back on).
- **Pipeline** = the Mackenzie process flow: New application → Intake captured → FICA documents requested → FICA verified →
  Submitted to banks → Bank decision → **Loan amount approved** → Grant accepted → Attorneys instructed → Lodged → Registered.
  Each stage has a client-facing name and can email the client (Pipeline Settings → *Edit what clients see*).
- **Services & Intake** (Bond Origination → Services & Intake): services, their questions and required documents, each able
  to depend on an earlier answer or the kind of client; live preview. Clients' kinds and the banks are edited there too.
- **Client Applications** inbox, and on every deal: the client's application (documents to accept / ask again, messages)
  and **bank submissions** (submit to several banks, record answers, accept an offer → approved amount and bank on the deal).
- **Origination fee**: commission defaults to **0.5 % of the approved bond** (Commission Settings) — change it to your
  actual fee agreements.
- New tables: `services`, `service_fields`, `service_documents`, `client_types`, `client_profiles`, `applications`,
  `application_documents`, `application_files`, `application_messages`, `banks`, `bank_submissions` (one migration:
  `2026_11_30_100000_create_bond_origination.php`, which also installs the starting services, client types and banks).

## Updating from `main` later

```
git checkout mackenzie && git merge main
python deploy/mackenzie-brand.py          # re-brand anything new from main
cd backend && php artisan test
```

## First install on the new cPanel account

1. **Subdomain** `app.mackenziebonds.com` → document root `app.mackenziebonds.com/public` (cPanel → Domains). Run **AutoSSL**.
2. **PHP 8.2+** (MultiPHP Manager) with `upload_max_filesize` and `post_max_size` at least **20M** (clients upload 15 MB files).
3. **MySQL**: create a database and user, give the user ALL PRIVILEGES.
4. **Mailbox** e.g. `noreply@mackenziebonds.com` (clients get their codes and updates from it).
5. Upload the release zip into a folder **next to** `public_html`, e.g. `/home/USER/mackenzie-crm`, extract, and point the
   subdomain's document root at `/home/USER/mackenzie-crm/public`.
6. Create `.env` in `mackenzie-crm` (permissions `600`) from `deploy/mackenzie.env.example`, filling in the database,
   mail password; leave `APP_KEY` blank and create it with a one-off cron: `php artisan key:generate --force`.
7. Run the installer once with a cron job (then delete the cron):
   ```
   cd /home/USER/mackenzie-crm && /opt/cpanel/ea-php82/root/usr/bin/php artisan morena:deploy --admin-email=lesedil@mackenziebonds.com --admin-name="Lesedi Legong" >> storage/logs/deploy.log 2>&1
   ```
   The admin receives an email to set a password.
8. Keep **one** permanent cron, once per minute (daily alerts, digests, mailings and the draft clean-up):
   ```
   cd /home/USER/mackenzie-crm && /opt/cpanel/ea-php82/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
   ```
9. Sign in at `/auth/Login.html`, then: Users & Roles → add consultants (role **agent** = consultant);
   Settings → company details and modules; Services & Intake → check every service; Commission Settings → origination fee.

Updating: upload the new zip, extract over the old files, run the step-7 cron once (without `--admin-*`), delete it.
`.env` and `storage/` are never in the zip.

## Security notes

- Client accounts are confined to the portal API (`App\Http\Middleware\PortalClientsOnly`) — they can never reach staff data.
- Applications started without an account are tied to a random key in that browser only, and deleted after 14 days if
  never submitted (`bonds:tidy`, daily).
- Client emails are confirmed with a 6-digit code before anything is submitted. Consents (POPIA, declaration, credit check)
  are stored with the time and IP address on each application.
