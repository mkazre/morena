# Website ↔ platform contract

The marketing website (designed in Claude Design) is plain HTML. It lives in `backend/public/site/` and is served on the central domain. `/` serves `site/index.html`. `/pricing` serves `site/pricing.html` and `/features/sales` serves `site/features/sales.html`; a `<base href>` is added so relative links still work.

Add one script to every page, after the design's own `site.js`:

```html
<script src="/site/assets/js/site-api.js" defer></script>
```

It talks to `/api/public/*` on the same domain and needs no other set-up.

## Forms — `<form data-api="…">`

| `data-api` | Sends | What happens |
|---|---|---|
| `signup` | `POST /api/public/signup` | Runs the 3-step wizard (below). Then the "Setting up your workspace" screen polls `GET /api/public/signup/{id}` and opens the new workspace's sign-in page when it is ready. |
| `contact`, `demo`, `newsletter` | `POST /api/public/{kind}` | The message appears in `[data-form-message]`. The request is stored for the sales team in the platform console and emailed to them. |
| `find-workspace`, `forgot-workspace` | `POST /api/public/find-workspace` | Always answers "If that address belongs to a workspace, we have emailed you…". Workspaces are never shown on screen, so no one can check who is a customer. |
| `go-workspace` | `GET /api/public/workspace/{slug}` | Opens `https://{slug}.DOMAIN/auth/Login.html`. |

Each input carries `data-field`. The fields are:
- `company_name`, `slug`, `ppra_number`, `province` (one of the 9 provinces) and `agents`;
- `name`, `email`, `mobile` and `password`;
- `terms` and `popia` (checkboxes);
- `message`, `date` and `time`;
- `plan` (`starter`, `growth` or `pro`) and `billing_cycle` (`monthly` or `annual`; a checkbox counts as annual when ticked).

Optional hidden honeypot: `<input name="website" tabindex="-1" autocomplete="off" hidden>`.

Feedback slots:
- **`[data-error="field"]`**, next to each field: filled with that field's error, and `hidden` is removed. The input also gets `aria-invalid="true"`.
- **`[data-form-message]`**, one per form: gets `data-state="ok"` or `data-state="error"`, with `role="status"` or `role="alert"`.
- **Submit buttons** get `disabled` and `aria-busy="true"` while a request is running.

## Workspace address

- `input[data-slug-check]` (with `data-field="slug"`). It fills itself from `company_name` until someone types in it, and is cleaned to letters, numbers and hyphens.
- `[data-slug-status]` gets `data-state="checking|available|taken|invalid"` and a short text.
- `[data-slug-preview]` shows `yourname.DOMAIN`. To show a domain before the first check, set `data-domain="morenacrm.co.za"` on it.

## Pricing — `[data-plans]`

The container can hold:

- **`<template data-plan-card>`:** one card per public plan. The cards go into `[data-plan-list]` if there is one, otherwise into the container itself.
- **`data-bind` keys:**
  - `name`, `tagline`;
  - `price` (the selected cycle), `price_monthly`, `price_annual`, shown as "R 3 999";
  - `limits.users`, `limits.branches`, `limits.listings`, `limits.storage_gb`, `limits.insight_reports` (`limits.insight_credits` also works), shown as a number or "Unlimited";
  - `modules`, which fills a `<ul>` with one `<li>` per module.
- **`[data-plan-cta]`:** becomes a link to `/site/signup.html?plan=KEY&cycle=CYCLE`. A featured plan's card gets `data-featured="true"`.
- **`<template data-plan-row>`:** the comparison table, one row per limit and per module. The row's `data-bind="label"` is filled with the label. Each plan's cell is added to `[data-plan-cells]`, or to the row itself; inside a `<tr>` the cells are `<td>`s. Rows go into `[data-plan-rows]` if there is one, for example the `<tbody>`.
- **`[data-plans-fallback]`:** the static card shown before the data loads. It is hidden once the plans have loaded.
- **Cycle switch:** either a `<input type="checkbox" data-billing-toggle>` (ticked = annual) or buttons with `data-cycle-option="monthly|annual"`, which get `aria-pressed`. The container gets `data-cycle`.

## Sign-up wizard

`<form data-api="signup">` contains:
- `<section data-step="1|2|3">` blocks;
- buttons `data-next` and `data-back`;
- optional step indicators `[data-step-indicator="1|2|3"]`, which get `data-state="active|done"`;
- a password strength element `[data-password-strength]`, which gets `data-score="0-4"` and a word.

Each step is checked with the browser's own validation (`required`, `type="email"` and so on) before moving on. Server errors jump back to the step that has the field. `?plan=growth&cycle=annual` in the address pre-selects the plan.

The "setting up" screen is `[data-provisioning]`, hidden at first. It contains `[data-provision-step="workspace|books|brand|ready"]` items, which get `data-state="active|done"`.

## Theme

`[data-theme-toggle]` switches `<html data-theme="dark|light">` and remembers the choice on this device.
