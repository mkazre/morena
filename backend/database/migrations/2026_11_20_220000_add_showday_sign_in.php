<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Show-day sign-in: each listing gets a private QR link; visitors who sign in become "showday" leads. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->enum('source', ['referral', 'website', 'whatsapp', 'walk_in', 'portal', 'business_card', 'valuation', 'showday'])->change();
        });
        Schema::table('listings', function (Blueprint $table) {
            $table->string('showday_token', 40)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropUnique(['showday_token']);
            $table->dropColumn('showday_token');
        });
        DB::table('leads')->where('source', 'showday')->update(['source' => 'walk_in']);
        Schema::table('leads', function (Blueprint $table) {
            $table->enum('source', ['referral', 'website', 'whatsapp', 'walk_in', 'portal', 'business_card', 'valuation'])->change();
        });
    }
};
