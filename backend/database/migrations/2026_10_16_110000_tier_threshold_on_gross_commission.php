<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agent split tiers qualify on gross commission volume (commission excl. VAT on the agent's closed deals, trailing
 * 12 months) instead of sales volume. Existing sales-volume thresholds are converted at the default commission rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_tiers', fn (Blueprint $t) => $t->renameColumn('min_volume', 'min_gross_commission'));
        $rate = (float) (DB::table('commission_settings')->value('base_rate_percent') ?? 6);
        DB::table('commission_tiers')->whereNotNull('min_gross_commission')->update(['min_gross_commission' => DB::raw('ROUND(min_gross_commission * '.$rate.' / 100, 2)')]);
    }

    public function down(): void
    {
        $rate = (float) (DB::table('commission_settings')->value('base_rate_percent') ?? 6) ?: 6;
        DB::table('commission_tiers')->whereNotNull('min_gross_commission')->update(['min_gross_commission' => DB::raw('ROUND(min_gross_commission * 100 / '.$rate.', 2)')]);
        Schema::table('commission_tiers', fn (Blueprint $t) => $t->renameColumn('min_gross_commission', 'min_volume'));
    }
};
