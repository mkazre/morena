<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Packages: modules + limits + prices; each agency is on one plan, plus add-ons. */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('plans', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();
            $t->string('name', 80);
            $t->string('tagline')->nullable();
            $t->unsignedInteger('price_monthly')->default(0);   // cents, incl. VAT
            $t->unsignedInteger('price_annual')->default(0);    // cents for 12 months, incl. VAT
            $t->unsignedSmallInteger('trial_days')->default(14);
            $t->json('modules');                                // ["sales","clients",…]
            $t->json('limits');                                 // {"users":5,"branches":1,…}; null value = unlimited
            $t->boolean('is_public')->default(true);
            $t->boolean('is_featured')->default(false);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::connection('central')->table('tenants', function (Blueprint $t) {
            $t->foreignId('plan_id')->nullable()->after('status')->constrained('plans')->nullOnDelete();
            $t->string('billing_cycle', 10)->default('monthly')->after('plan_id'); // monthly | annual
            $t->json('addons')->nullable()->after('billing_cycle');               // {"users":5,"storage_gb":50,"insight_reports":100}
            $t->json('usage')->nullable()->after('addons');                       // last measured: {"storage_bytes":…}
        });
    }

    public function down(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $t) {
            $t->dropConstrainedForeignId('plan_id');
            $t->dropColumn(['billing_cycle', 'addons', 'usage']);
        });
        Schema::connection('central')->dropIfExists('plans');
    }
};
