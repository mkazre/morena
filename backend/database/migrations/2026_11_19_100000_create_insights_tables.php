<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property Insights — South African property data (own and pooled sales, municipal valuation rolls, crime, census,
 * schools, amenities, rates, and deeds data once a paid connector is switched on), plus generated reports.
 * Lives on config('insights.connection') so the SaaS can share it between agencies.
 */
return new class extends Migration
{
    private function schema()
    {
        return Schema::connection(config('insights.connection'));
    }

    public function up(): void
    {
        $s = $this->schema();

        // Suburbs, townships, wards, police precincts, municipalities — with an outline for heatmaps.
        $s->create('ins_areas', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->default('suburb'); // suburb | ward | precinct | municipality | township
            $t->string('name', 160);
            $t->string('code', 60)->nullable();         // ward code, precinct name, municipal code …
            $t->string('town', 120)->nullable();
            $t->string('municipality', 160)->nullable();
            $t->string('province', 40)->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->json('bbox')->nullable();                // [minLng, minLat, maxLng, maxLat]
            $t->longText('geometry')->nullable();        // GeoJSON geometry
            $t->timestamps();
            $t->index(['kind', 'name']);
            $t->index('code');
        });

        // Sectional title schemes and estates.
        $s->create('ins_schemes', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->default('sectional'); // sectional | estate
            $t->string('name', 160);
            $t->string('scheme_number', 40)->nullable();  // SS number / year
            $t->string('suburb', 120)->nullable();
            $t->string('town', 120)->nullable();
            $t->unsignedInteger('units')->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->foreignId('area_id')->nullable();
            $t->timestamps();
            $t->index('name');
        });

        // One row per real property (erf, portion or sectional unit), merged from every source.
        $s->create('ins_properties', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->default('freehold'); // freehold | sectional | estate | farm | vacant
            $t->string('sg_code', 21)->nullable();       // Surveyor-General 21-digit code
            $t->string('erf', 40)->nullable();
            $t->string('portion', 20)->nullable();
            $t->string('township', 120)->nullable();
            $t->foreignId('scheme_id')->nullable();
            $t->string('unit', 20)->nullable();
            $t->string('address')->nullable();
            $t->string('street', 160)->nullable();
            $t->string('street_number', 20)->nullable();
            $t->string('suburb', 120)->nullable();
            $t->string('town', 120)->nullable();
            $t->string('municipality', 160)->nullable();
            $t->string('province', 40)->nullable();
            $t->string('postal_code', 10)->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->string('geo_source', 20)->nullable();    // osm | google | afrigis | roll | manual
            $t->foreignId('area_id')->nullable();
            $t->unsignedInteger('land_m2')->nullable();
            $t->unsignedInteger('floor_m2')->nullable();
            $t->unsignedTinyInteger('beds')->nullable();
            $t->unsignedTinyInteger('baths')->nullable();
            $t->string('property_type', 30)->nullable(); // house | sectional_title | townhouse | vacant_land | commercial
            $t->decimal('municipal_value', 14, 2)->nullable();
            $t->unsignedSmallInteger('municipal_roll_year')->nullable();
            $t->string('municipal_category', 60)->nullable();
            $t->date('last_sale_date')->nullable();
            $t->decimal('last_sale_price', 14, 2)->nullable();
            $t->string('owner_type', 20)->nullable();    // natural | company | trust | state (never names unless licensed)
            $t->json('sources')->nullable();             // {"crm": [listing ids], "roll": "CPT-GV2025", "afrigis": "…"}
            $t->timestamps();
            $t->index(['suburb', 'property_type']);
            $t->index(['lat', 'lng']);
            $t->index('erf');
            $t->index('sg_code');
            $t->index('area_id');
            $t->index('scheme_id');
        });

        // Sales / transfers. "crm" = our own registered deals; "pool" = shared by other agencies; deeds sources once licensed.
        $s->create('ins_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('property_id');
            $t->date('sale_date');                       // registration date when known, else deal close date
            $t->date('registration_date')->nullable();
            $t->decimal('price', 14, 2);
            $t->string('buyer_type', 20)->nullable();
            $t->string('seller_type', 20)->nullable();
            $t->decimal('bond_amount', 14, 2)->nullable();
            $t->string('bond_bank', 60)->nullable();
            $t->string('source', 20);                    // crm | pool | afrigis | windeed | lightstone | import
            $t->string('source_ref', 80)->nullable();
            $t->string('agency_key', 40)->nullable();    // which agency sold it (pooled data; shown only to that agency)
            $t->unsignedTinyInteger('confidence')->default(80);
            $t->timestamps();
            $t->index(['property_id', 'sale_date']);
            $t->index('sale_date');
            $t->unique(['source', 'source_ref']);
        });

        // Listings seen in the market (own + pooled + portal feeds) — asking prices, reductions and days on market.
        $s->create('ins_listings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('property_id');
            $t->string('listing_type', 10)->default('sale'); // sale | rental
            $t->decimal('asking_price', 14, 2);
            $t->decimal('first_price', 14, 2)->nullable();
            $t->unsignedSmallInteger('price_changes')->default(0);
            $t->date('listed_on')->nullable();
            $t->date('closed_on')->nullable();
            $t->string('status', 20)->default('active');  // active | under_offer | sold | let | withdrawn
            $t->decimal('achieved_price', 14, 2)->nullable();
            $t->unsignedTinyInteger('beds')->nullable();
            $t->unsignedTinyInteger('baths')->nullable();
            $t->string('property_type', 30)->nullable();
            $t->string('photo_url')->nullable();
            $t->string('source', 20);
            $t->string('source_ref', 80)->nullable();
            $t->string('agency_key', 40)->nullable();
            $t->timestamps();
            $t->index(['property_id', 'status']);
            $t->index(['listing_type', 'status', 'listed_on']);
            $t->unique(['source', 'source_ref']);
        });

        // Municipal valuation roll entries (several rolls per property over time).
        $s->create('ins_valuations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('property_id');
            $t->string('municipality', 160);
            $t->unsignedSmallInteger('roll_year');
            $t->string('roll_name', 60)->nullable();      // e.g. GV2025, SV3
            $t->decimal('market_value', 14, 2);
            $t->string('category', 60)->nullable();
            $t->unsignedInteger('extent_m2')->nullable();
            $t->string('import_ref', 40)->nullable();
            $t->timestamps();
            $t->index(['property_id', 'roll_year']);
        });

        $s->create('ins_crime', function (Blueprint $t) {
            $t->id();
            $t->string('precinct', 120);
            $t->string('province', 40)->nullable();
            $t->string('category', 160);
            $t->string('period', 12);                     // financial year e.g. 2024/2025
            $t->unsignedSmallInteger('year');             // year the period ends
            $t->unsignedInteger('count');
            $t->timestamps();
            $t->unique(['precinct', 'category', 'period']);
            $t->index(['precinct', 'year']);
        });

        $s->create('ins_census', function (Blueprint $t) {
            $t->id();
            $t->string('level', 20);                      // municipality | ward | district | main_place
            $t->string('code', 40);
            $t->string('name', 160);
            $t->unsignedSmallInteger('year')->default(2022);
            $t->json('data');                              // population, households, age bands, dwelling types …
            $t->timestamps();
            $t->unique(['level', 'code', 'year']);
            $t->index('name');
        });

        $s->create('ins_schools', function (Blueprint $t) {
            $t->id();
            $t->string('emis', 20)->unique();
            $t->string('name', 200);
            $t->string('sector', 20)->nullable();         // public | independent
            $t->string('phase', 40)->nullable();          // primary | secondary | combined …
            $t->unsignedTinyInteger('quintile')->nullable();
            $t->boolean('no_fee')->nullable();
            $t->unsignedInteger('learners')->nullable();
            $t->string('suburb', 120)->nullable();
            $t->string('town', 120)->nullable();
            $t->string('province', 40)->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->timestamps();
            $t->index(['lat', 'lng']);
        });

        $s->create('ins_amenities', function (Blueprint $t) {
            $t->id();
            $t->string('osm_id', 30)->unique();
            $t->string('category', 30);                   // shop | health | school | transport | park | food | fuel | security
            $t->string('subtype', 60)->nullable();
            $t->string('name', 200)->nullable();
            $t->decimal('lat', 10, 7);
            $t->decimal('lng', 10, 7);
            $t->timestamps();
            $t->index(['lat', 'lng']);
        });

        // Areas already fetched from OpenStreetMap (so we don't ask twice).
        $s->create('ins_geo_cache', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20);                       // geocode | amenities
            $t->string('key', 191)->unique();
            $t->json('result')->nullable();
            $t->timestamp('fetched_at');
        });

        $s->create('ins_rates', function (Blueprint $t) {
            $t->id();
            $t->date('effective_on');
            $t->decimal('prime', 5, 2);
            $t->decimal('repo', 5, 2)->nullable();
            $t->string('source', 20)->default('sarb');
            $t->timestamps();
            $t->unique('effective_on');
        });

        // Connector settings (keys encrypted) and status.
        $s->create('ins_connectors', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();
            $t->boolean('enabled')->default(false);
            $t->text('credentials')->nullable();          // encrypted JSON
            $t->timestamp('last_sync_at')->nullable();
            $t->string('last_status', 20)->nullable();    // ok | error
            $t->string('last_message', 500)->nullable();
            $t->unsignedInteger('records')->default(0);
            $t->timestamps();
        });

        // Every import (file or sync) with its outcome.
        $s->create('ins_imports', function (Blueprint $t) {
            $t->id();
            $t->string('connector', 40);
            $t->string('label', 200);
            $t->string('preset', 60)->nullable();
            $t->string('status', 20)->default('done');    // done | failed
            $t->unsignedInteger('rows')->default(0);
            $t->unsignedInteger('created')->default(0);
            $t->unsignedInteger('updated')->default(0);
            $t->unsignedInteger('skipped')->default(0);
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
        });

        // Paid lookups (audit + credit metering).
        $s->create('ins_lookups', function (Blueprint $t) {
            $t->id();
            $t->string('connector', 40);
            $t->string('query', 255);
            $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status', 20);
            $t->decimal('cost', 10, 2)->default(0);
            $t->timestamp('created_at');
        });

        // Generated reports — shareable branded links with open tracking.
        $s->create('ins_reports', function (Blueprint $t) {
            $t->id();
            $t->string('type', 20);                       // property | area | scheme | market | valuation
            $t->string('title', 200);
            $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('area_id')->nullable();
            $t->unsignedBigInteger('scheme_id')->nullable();
            $t->json('params')->nullable();
            $t->json('snapshot');                          // the figures at the time (reports don't change after sharing)
            $t->text('agent_note')->nullable();
            $t->string('token', 40)->unique();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->unsignedInteger('views')->default(0);
            $t->timestamp('last_viewed_at')->nullable();
            $t->timestamps();
            $t->index(['type', 'created_at']);
        });

        // Farming areas agents watch (weekly "what changed" email).
        $s->create('ins_watches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('name', 120);
            $t->longText('geometry')->nullable();          // drawn polygon (GeoJSON)
            $t->json('suburbs')->nullable();
            $t->boolean('email_weekly')->default(true);
            $t->timestamp('last_sent_at')->nullable();
            $t->timestamps();
            $t->index('user_id');
        });

        // Listing location and size details — feed the insights engine.
        Schema::table('listings', function (Blueprint $t) {
            $t->string('address')->nullable()->after('title');
            $t->string('erf', 40)->nullable()->after('suburb');
            $t->string('scheme', 160)->nullable()->after('erf');
            $t->string('unit', 20)->nullable()->after('scheme');
            $t->string('town', 120)->nullable()->after('unit');
            $t->decimal('lat', 10, 7)->nullable()->after('town');
            $t->decimal('lng', 10, 7)->nullable()->after('lat');
            $t->unsignedInteger('floor_m2')->nullable()->after('baths');
            $t->unsignedInteger('land_m2')->nullable()->after('floor_m2');
            $t->unsignedBigInteger('insight_property_id')->nullable()->after('land_m2');
        });
        Schema::table('rentals', function (Blueprint $t) {
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->unsignedBigInteger('insight_property_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rentals', fn (Blueprint $t) => $t->dropColumn(['lat', 'lng', 'insight_property_id']));
        Schema::table('listings', fn (Blueprint $t) => $t->dropColumn(['address', 'erf', 'scheme', 'unit', 'town', 'lat', 'lng', 'floor_m2', 'land_m2', 'insight_property_id']));
        foreach (['ins_watches', 'ins_reports', 'ins_lookups', 'ins_imports', 'ins_connectors', 'ins_rates', 'ins_geo_cache', 'ins_amenities', 'ins_schools',
            'ins_census', 'ins_crime', 'ins_valuations', 'ins_listings', 'ins_transfers', 'ins_properties', 'ins_schemes', 'ins_areas'] as $table) {
            $this->schema()->dropIfExists($table);
        }
    }
};
