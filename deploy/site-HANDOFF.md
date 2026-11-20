# Morena CRM Marketing Site — Developer Handoff

Static marketing site for Morena CRM (morenacrm.co.za), 43 HTML files. Open `index.html` to start.

## How this is built (read this first)

Every page is plain HTML, but the body is rendered at runtime by a small client-side
library, `support.js`. Pages contain a custom template format (`<x-dc>`, `{{ value }}`,
`<sc-for>`, `<sc-if>`, `<dc-import>`) that `support.js` parses into React elements and
mounts into the page. `support.js` pulls React 18 and ReactDOM from the unpkg CDN at
load time — so **the site needs an internet connection to render**, and works from any
static file server (it does not need a build step).

- **Shared chrom**e: `SiteHeader.html` and `SiteFooter.html` are not pages — every other
  page pulls them in via `<dc-import name="SiteHeader">` / `<dc-import name="SiteFooter">`.
  `support.js` fetches `SiteHeader.html`/`SiteFooter.html` by name at runtime, so keep
  those two files in the same folder as everything else (don't move them into a subfolder).
- **Per-page logic**: each file ends with a `<script data-dc-script>` block — a small
  `class Component extends DCLogic` that supplies the data behind `{{ }}` / `<sc-for>` in
  that page (e.g. mega-menu nav items, pricing plan arrays, blog post lists). This is
  where hardcoded/mock content lives — see "Mock data to replace" below.
- **Styling**: inline styles only, no CSS files to hunt through. Brand tokens: maroon
  `#7a1528`, ink `#1c1a19`, cream background `#faf8f6`, font Plus Jakarta Sans (loaded
  from Google Fonts per-page).

### Quick local preview
Any static server works, e.g. from this folder:
```
npx serve .
```
Then open `http://localhost:3000/index.html`.

## Recommended integration path

This was built as a design/content prototype, not a production app. Before shipping,
Claude Code should typically:

1. **Port into a real framework** (Next.js/Vite/Astro). The `<x-dc>`/`{{ }}` template
   syntax is this prototype's authoring format only — it is not meant to run in
   production long-term. Each page's template is close to JSX already; each page's
   `<script data-dc-script>` block is close to a component's state/data. Converting
   SiteHeader/SiteFooter into real shared components (layout/header/footer) is the
   highest-value first step since every page already references them as if they were
   components.
2. **Wire up forms**: Sign Up, Sign In, Contact, Book Demo, Forgot Workspace all render
   inputs but don't submit anywhere yet — connect them to real auth/CRM endpoints.
3. **Replace mock data** (see list below) with real API-backed content.
4. **Add SEO infra**: per-page `<title>`/`<meta description>` are already set in each
   file's `<helmet>`, but there's no sitemap.xml, robots.txt, or Open Graph/Twitter
   card images yet.
5. **Routing/hosting**: these are flat files with `.html` extensions in links — decide
   whether to keep extensionless routes (`/pricing` instead of `/Pricing.html`) and set
   up redirects/rewrites accordingly. `404.html` / `500.html` are built as pages but
   aren't wired to a server's error-page config yet.
6. **Accessibility & perf pass**: mega-menu and icons use inline SVG data-URIs via
   CSS mask — fine, but worth auditing keyboard nav on the mega-menu once ported to
   real components.

## Mock data to replace

- `SalesPipeline`/`index.html` hero mockups — illustrative deal/pipeline data, not live.
- `Pricing.html` — plan names/prices/features are hardcoded in its `data-dc-script` block.
- `Blog.html` / `BlogArticle.html` — sample posts only; no CMS connection.
- `PropertyInsights.html` and `DigitalCards.html` — per `github.md`, these are
  forward-looking concepts styled to match the brand; the underlying repo doesn't have
  these modules yet, so content here is speculative, not a spec.

## Page map

**Core marketing (10)**
| File | Purpose |
|---|---|
| `index.html` | Home — hero, pipeline/phone mockups, feature highlights, pricing teaser |
| `Pricing.html` | Plans & feature comparison |
| `PropertyInsights.html` | Property valuation/insights module pitch |
| `SignUp.html` / `SignIn.html` | Auth entry points |
| `Security.html` | Compliance/security posture (POPIA, backups) |
| `WhiteLabel.html` | White-label branding & mobile app pitch |
| `SalesPipeline.html` | Sales & pipeline module page |
| `Features.html` | Overview grid linking to all module pages |

**Module feature pages (8)**
`LeadsClients.html`, `Rentals.html`, `Accounting.html`, `PeopleHR.html`,
`Documents.html`, `Training.html`, `Inspections.html`, `DigitalCards.html`,
`AIAutomation.html`

**Company/resources (8)**
`About.html`, `Contact.html`, `BookDemo.html`, `Partners.html`, `HelpCentre.html`,
`Careers.html`, `SwitchToUs.html`, `Blog.html` (+ `BlogArticle.html` template)

**Legal (5)**
`Terms.html`, `Privacy.html`, `DPA.html`, `AcceptableUse.html`, `CookiePolicy.html`

**Auth/post-purchase (6)**
`ForgotWorkspace.html`, `CheckYourEmail.html`, `EmailVerified.html`,
`PaymentSuccess.html`, `PaymentFailed.html`, `PaymentCancelled.html`,
`BillingReminders.html`

**Errors (2)**
`404.html`, `500.html`

**Shared components (2 — not standalone pages)**
`SiteHeader.html`, `SiteFooter.html`

## Assets
`assets/logo.png` — Morena logo (reference mark). `assets/ui.css` — token reference
copied from the product's own stylesheet (not currently `<link>`ed by any page; colors
were hand-matched into inline styles instead).

## Open items (not yet done)
- Full visual QA pass across all 43 pages
- Dark mode
- Real backend/API wiring for all forms and dynamic lists
