<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** White-label: each agency's own colour, logo and app icon (empty = the defaults). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('brand_color', 7)->nullable()->after('system_name');
            $table->string('logo_path')->nullable()->after('brand_color');
            $table->string('icon_path')->nullable()->after('logo_path');
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn(['brand_color', 'logo_path', 'icon_path']);
        });
    }
};
