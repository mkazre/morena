# Website ↔ platform (how the marketing site is connected)

The marketing site is the Claude Design export in `backend/public/site/`. It uses the same `<x-dc>` / `support.js` page format as the CRM. It is served on the central domain at clean addresses: `/` → `index.html`, `/pricing` → `Pricing.html`, `/property-insights` → `PropertyInsights.html`, `/sign-up` → `SignUp.html`, and so on. Case and hyphens are ignored, and a `<base href="/site/">` keeps the relative links, `support.js` and the `SiteHeader`/`SiteFooter` imports working.

Every page loads `site-platform.js` straight after `support.js`. It provides `window.MCRM`:

| Helper | Use |
|---|---|
| `MCRM.api(path, {method, body})` | Calls `/api/public/*` and throws an error carrying `.errors` (validation) and `.status` |
| `MCRM.plans()` | Public plans, add-on prices, modules and trial days (cached per page) |
| `MCRM.R(n)` | Formats an amount as "R3 999" |
| `MCRM.slugify(v)` | "Rivonia Properties" → `rivonia-properties` |
| `MCRM.param(k)` | Reads a query-string value |
| `MCRM.annualSaving(plans)` | The percentage saved on annual billing |

## What each page does

| Page | What it does |
|---|---|
| `index.html` | Its pricing teaser shows live plan prices. |
| `Pricing.html` | Plans, the comparison table and add-ons all come live from the platform. Prices and limits are edited in Console → Packages. Enterprise is a fixed "Talk to sales" card. Plan buttons link to `SignUp.html?plan=KEY&cycle=monthly\|annual`. |
| `SignUp.html` | The 3-step wizard. It checks the workspace address live, validates on the page and on the server (server errors jump back to the step concerned), then `POST /api/public/signup`. A live progress screen polls `GET /api/public/signup/{id}` and then opens the new workspace's sign-in page. There is a hidden honeypot field. |
| `SignIn.html` | Searching by email sends the link by email (workspaces are never listed on screen). "Enter it directly" opens `https://{slug}.DOMAIN/auth/Login.html`. `?address` opens the address step. |
| `Contact.html`, `BookDemo.html`, `ForgotWorkspace.html` | Plain forms handled by `site-platform.js` (see below). |

**Plain forms:** `<form data-api="contact|demo|newsletter|forgot-workspace|find-workspace">` with `[data-field]` inputs, `[data-error="field"]` slots and one `[data-form-message]`. `site-platform.js` handles them through a single submit listener on the document, so they work however late the page renders. A form with `data-handled-by-page` is left to its own page script.

## Content managed in the console (Website)

| Page | Reads from | Managed in |
|---|---|---|
| `Blog.html`, `BlogArticle.html` (`/blog/{slug}`, feed at `/blog/feed`) | `api/public/site/blog` | Console → Blog |
| `HelpCentre.html`, `HelpArticle.html` (`/help-centre/{slug}`) | `api/public/site/help` | Console → Help centre |
| `Careers.html`, `Job.html` (`/careers/{slug}`, with the application form) | `api/public/site/careers` | Console → Careers |
| `Status.html` (`/status`) | `api/public/site/status` | Console → Status page |

- The first posts, articles and vacancies are in `database/content/`; the migration installs them once. After that the database is what counts.
- `SiteController::content()` adds the title, description, link-preview picture, structured data and a no-script copy to each post, article and vacancy, and sends old addresses on to new ones.
- What is written is cleaned on the server (`app/Platform/Site/Html.php`) before it is kept; pages show it with `MCRM.fill()`.
- `?preview=1` shows something unpublished, only to people signed in to the console.
- Job applications and CVs are private, shown only to the owner and website roles, and deleted after 12 months by `site:tidy` (daily).

## Pricing model

There is one price per plan, per agency, and prices include VAT. This was decided on 20 Nov 2026 and is what PayFast charges. Do not reintroduce "per agent" or "excl. VAT" wording.

## Adding or changing pages

Keep `support.js`, `SiteHeader.html` and `SiteFooter.html` in the same folder. Add `<script src="./site-platform.js"></script>` after `support.js` on any new page. Add a page to `SiteController::NOT_LISTED` if it should stay out of the sitemap.

## Phones and tablets

- Every page links `site.css` in its `<head>` (before `support.js`). It holds the header menu, the footer and everything that changes with the screen size.
- New pages: use the classes listed at the top of `site.css` (`s-split`, `s-cards`, `s-btns`, `s-btn`, `s-panel`, `s-two`, `s-tabs`) and no fixed widths over 320px.
- Bump `site.css?v=2` (and `site-platform.js?v=2`) in the pages when the stylesheet changes, so browsers fetch the new one.
