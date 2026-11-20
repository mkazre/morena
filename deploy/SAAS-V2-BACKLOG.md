# SaaS version 2: feature backlog

These features come after the SaaS launch. Version 1 already has 7 of the 30 planned features:
- push notifications;
- the AI assistant;
- lead routing;
- show-day QR sign-in;
- API keys and webhooks;
- the POPIA centre;
- the sale progress tracker.

## Need an outside account or contract first

| Feature | What's needed first |
|---|---|
| WhatsApp Business two-way inbox | A WhatsApp Business API provider (Meta Cloud API, 360dialog, Clickatell…) |
| Unified inbox (email, WhatsApp, SMS per lead or client) | The WhatsApp provider above, an SMS provider and mailbox (IMAP) access |
| Listing feeds to Property24 and Private Property | A partner feed agreement and their feed specs (no scraping) |
| Online FICA / KYC identity checks | A verification provider (e.g. VerifyID, Searchworks, XDS) |
| TPN tenant screening | A TPN account (the connector slot already exists in Insights → Data Sources) |
| Google / Outlook two-way calendar sync | A Google Cloud OAuth app and an Azure app registration (an iCal feed already exists) |
| Click-to-call and call logging | A VoIP provider (e.g. Switch Telecom, Telviva) |
| Single sign-on (Google and Microsoft 365) | The same OAuth apps as calendar sync |

## Can be built without outside accounts

| Feature | Notes |
|---|---|
| E-signatures for OTPs, mandates and leases | In-house: signing link, drawn or typed signature (the SignaturePad already exists), audit trail with IP and time, a sealed PDF stored in Documents |
| Seller weekly activity reports | A weekly email per active mandate: card views, enquiries, viewings, show-day sign-ins and price feedback |
| Buyer and seller portal | Extends the sale progress tracker: documents to upload or sign, offer status, conveyancer updates |
| Custom fields and custom pipelines per agency | Extra fields on leads, deals and listings; several pipelines (e.g. commercial) |
| Marketing journeys (drip sequences) | Email and WhatsApp steps triggered by lead stage or events, with POPIA consent checks |
| Workflow builder ("if this, then that") | Triggers from the webhook events; actions are task, notify, email or field update |
| Report builder and scheduled email reports | Pick a dataset, filters and columns; save; email weekly or monthly as PDF or Excel |
| Data import wizard from other CRMs and portals | Column-mapping screens with saved presets (lead and client CSV imports already exist) |
| Rent collection through PayFast and debit orders | A tenant payment link per invoice; posting into the trust books |
| Maintenance requests | Tenant logs a request with photos → contractor quotes → approval → job card → landlord recharge |
| Automated arrears letters and letters of demand | From the rentals book: reminder, final notice, letter of demand (templates + PDF + email) |
| Deposit interest and statements | Interest on trust deposits at the bank rate; yearly and closing statements |
| Gamification | Badges, streaks and leaderboards on top of Top Agents and targets |
| Agency website and listings site builder | A themed public site per agency at `slug.domain/site`, with listings, agents, cards and the valuation widget |
| Multi-language (English, Afrikaans, isiZulu) | A string catalogue for the UI and emails |
| In-app help centre, guided tours and support chat | Help articles, first-run tours per page, a chat widget to platform support |

## Smaller follow-ups found while building version 1

- **Mobile AI drafts:** the AI assistant on the lead, deal and listing screens of the mobile app (the web app has it on deals; listings and leads are API-ready).
- **POPIA phone matching:** withdrawing consent by phone only matches exact phone formats. Use the same last-9-digits match as the "What do we hold?" search.
- **Branded app pipeline in the console:** a status page per agency (build, review, live).
