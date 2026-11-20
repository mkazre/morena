<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sale progress link for buyers and sellers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $table->string('track_token', 40)->nullable()->unique();
            $table->unsignedInteger('track_views')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $table->dropUnique(['track_token']);
            $table->dropColumn(['track_token', 'track_views']);
        });
    }
};
