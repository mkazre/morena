<?php

/*
 * Property Insights — South African property data, reports and valuations.
 *
 * Data lives on its own connection so the SaaS can share one insights database between agencies (pooled data).
 * In the single-company CRM it is simply the main database.
 */
return [
    // null = the app's default database connection.
    'connection' => env('INSIGHTS_DB_CONNECTION'),

    // Sent to free public services (OpenStreetMap etc.) as their usage policies require. Generic on purpose.
    'user_agent' => env('INSIGHTS_USER_AGENT', 'PropertyInsights/1.0 (+https://app.mackenziebonds.com)'),

    // Free map style (no key). Swap for a Google / MapTiler style if a key is added.
    'map_style' => env('INSIGHTS_MAP_STYLE', 'https://tiles.openfreemap.org/styles/liberty'),

    // Automated valuation model.
    'avm' => [
        'radius_km' => 2.0,          // first search ring for comparables
        'max_radius_km' => 8.0,      // widened step by step if the area is thin
        'months' => 36,              // how far back sales count
        'min_comps' => 3,
        'max_comps' => 25,
        'annual_growth' => 0.045,    // time-adjusts older sales when the area has too little data for its own index
    ],

    // Owners who have held a property longer than this are flagged "likely to sell" on the prospecting map.
    'likely_to_sell_years' => 7,

    /*
     * Data connectors. "free" ones work immediately; "paid" ones are ready and switch on once an admin pastes the
     * key(s) under Insights → Data Sources. Field names are what the settings form asks for.
     */
    'connectors' => [
        // ---- free ---------------------------------------------------------------------------------------------
        'crm' => ['name' => 'Our own sales & listings', 'tier' => 'free', 'kind' => 'sync',
            'about' => 'Every deal, sold price, registration date, listing and achieved rent in this CRM, kept in sync automatically.'],
        'valuation_roll' => ['name' => 'Municipal valuation rolls', 'tier' => 'free', 'kind' => 'import',
            'about' => 'Import a municipality\'s general or supplementary valuation roll (CSV). Presets for Cape Town, Johannesburg, Tshwane, Ekurhuleni and eThekwini; any other municipality by mapping the columns.'],
        'crime' => ['name' => 'SAPS crime statistics', 'tier' => 'free', 'kind' => 'import',
            'about' => 'Police-station level crime counts per year (SAPS / DataFirst CSV), shown as a safety trend for each area.'],
        'census' => ['name' => 'Census 2022 (Stats SA)', 'tier' => 'free', 'kind' => 'import',
            'about' => 'Population, age profile, households and dwelling types per municipality or ward (CSV).'],
        'schools' => ['name' => 'Schools (DBE masterlist)', 'tier' => 'free', 'kind' => 'import',
            'about' => 'Every public and independent school with location, phase and quintile (Department of Basic Education EMIS CSV).'],
        'boundaries' => ['name' => 'Area boundaries (GeoJSON)', 'tier' => 'free', 'kind' => 'import',
            'about' => 'Suburb, ward or police-precinct outlines (GeoJSON) used for heatmaps and to place properties in areas.'],
        'osm' => ['name' => 'OpenStreetMap', 'tier' => 'free', 'kind' => 'live',
            'about' => 'Address lookup (geocoding) and nearby amenities: shops, hospitals, transport, parks. Results are cached.'],
        'sarb' => ['name' => 'SA Reserve Bank rates', 'tier' => 'free', 'kind' => 'live',
            'about' => 'Prime and repo rate, fetched daily for bond and affordability figures.'],

        // ---- paid (ready — paste keys to switch on) ---------------------------------------------------------------
        'loom' => ['name' => 'LOOM Property Insights', 'tier' => 'paid', 'kind' => 'live',
            // LOOM's API Gateway (Azure AD B2B/B2C sign-in). Fill in what LOOM gives you — unused sign-in fields stay blank.
            'fields' => [
                'base_url' => 'API base URL',
                'auth_mode' => 'Sign-in method: key, oauth or password',
                'subscription_key' => 'API / subscription key',
                'client_id' => 'Client ID',
                'client_secret' => 'Client secret',
                'username' => 'LOOM username (email)',
                'password' => 'LOOM password',
                'token_url' => 'Token URL (Azure AD / B2C)',
                'scope' => 'Scope',
                'key_header' => 'Key header name',
                'search_path' => 'Property search path — use {address}, {suburb}, {erf}, {township}, {sg_code}, {scheme}, {unit}',
                'property_path' => 'Property details path — use {id} or {sg_code}',
                'area_path' => 'Area / suburb insights path — use {suburb}, {town}',
                'report_path' => 'Property report path (PDF or link) — use {id} or {sg_code}',
            ],
            'required' => ['base_url', 'auth_mode'],
            'defaults' => ['auth_mode' => 'password', 'key_header' => 'Ocp-Apim-Subscription-Key', 'scope' => 'openid offline_access'],
            'about' => 'Your LOOM account: Deeds Office ownership and transfer history, confirmed sales, valuations and LOOM property reports, anchored to the 21-digit SG code. Uses LOOM’s API Gateway — paste the details from LOOM’s API documentation.'],
        // developers.afrigis.co.za — the three values on the AfriGIS "Trial Key Information" / account page.
        'afrigis' => ['name' => 'AfriGIS (deeds, addresses & area trends)', 'tier' => 'paid', 'kind' => 'live',
            'fields' => ['client_id' => 'Client ID', 'client_secret' => 'Client secret', 'api_key' => 'API key'],
            'required' => ['client_id', 'client_secret', 'api_key'],
            'defaults' => ['token_url' => 'https://auth.afrigis.services/oauth2/token', 'base_url' => 'https://afrigis.services'],
            'cost' => (float) env('AFRIGIS_LOOKUP_COST', 0),
            'about' => 'Deeds Office owners, title deeds, SG codes and the latest transfer for any property; South African address search; yearly Deeds Office sales and bond figures per suburb since 1990; and Surveyor-General diagrams.'],
        'windeed' => ['name' => 'Lexis WinDeed', 'tier' => 'paid', 'kind' => 'live',
            'fields' => ['username' => 'Username', 'password' => 'Password', 'lookup_url' => 'Property lookup URL (from their API docs — use {address}, {erf}, {township}, {sg_code}, {scheme}, {unit})'], 'auth' => 'basic', 'cost' => 16.65,
            'about' => 'Live Deeds Office and WinDeed database searches: owners, title deeds, bonds and transfers.'],
        'lightstone' => ['name' => 'Lightstone', 'tier' => 'paid', 'kind' => 'live',
            'fields' => ['api_key' => 'API key', 'lookup_url' => 'Property lookup URL (from their API docs — use {address}, {erf}, {township}, {sg_code}, {scheme}, {unit})'], 'auth' => 'key',
            'about' => 'Lightstone automated valuations, property toolkit data and Deeds Office transfer tracking.'],
        'searchworks' => ['name' => 'Searchworks', 'tier' => 'paid', 'kind' => 'live',
            'fields' => ['username' => 'Username', 'password' => 'Password', 'lookup_url' => 'Property lookup URL (from their API docs — use {address}, {erf}, {township}, {sg_code}, {scheme}, {unit})'], 'auth' => 'basic',
            'about' => 'Deeds, company (CIPC) and person searches for FICA and ownership checks.'],
        'google' => ['name' => 'Google Maps Platform', 'tier' => 'paid', 'kind' => 'live',
            'fields' => ['api_key' => 'API key'],
            'about' => 'Precise address search, Street View photos of the property and nearby places.'],
        'claude' => ['name' => 'Claude AI (Anthropic)', 'tier' => 'paid', 'kind' => 'live',
            'fields' => ['api_key' => 'API key', 'model' => 'Model'],
            'defaults' => ['model' => 'claude-sonnet-5-5'],
            'about' => 'Plain-language report summaries, and condition & quality scoring from listing photos for sharper valuations.'],
        'tpn' => ['name' => 'TPN Credit Bureau', 'tier' => 'paid', 'kind' => 'live',
            'fields' => ['username' => 'Username', 'password' => 'Password', 'base_url' => 'API base URL'], 'auth' => 'basic',
            'about' => 'Tenant credit and rental-payment history for rental applications.'],
        'portal_feed' => ['name' => 'Property portal feed', 'tier' => 'paid', 'kind' => 'import',
            'fields' => ['feed_url' => 'Feed URL', 'api_key' => 'API key / token'],
            'about' => 'Listing feeds from a property portal partnership (Property24, Private Property) where the portal grants access. No scraping.'],
    ],
];
