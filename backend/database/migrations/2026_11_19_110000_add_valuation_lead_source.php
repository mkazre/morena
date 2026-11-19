<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Leads from the "What's my home worth?" valuation widget (Property Insights) — sellers, so they get their own source. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->enum('source', ['referral', 'website', 'whatsapp', 'walk_in', 'portal', 'business_card', 'valuation'])->change();
        });
    }

    public function down(): void
    {
        DB::table('leads')->where('source', 'valuation')->update(['source' => 'website']);
        Schema::table('leads', function (Blueprint $table) {
            $table->enum('source', ['referral', 'website', 'whatsapp', 'walk_in', 'portal', 'business_card'])->change();
        });
    }
};
