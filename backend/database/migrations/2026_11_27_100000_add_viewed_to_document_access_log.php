<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Records hub: reading a file in the page (instead of downloading it) is logged as "viewed" (POPIA access log). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_access_log', function (Blueprint $table) {
            $table->enum('action', ['uploaded', 'new_version', 'downloaded', 'renamed', 'moved', 'tagged', 'restored', 'viewed'])->change();
        });
    }

    public function down(): void
    {
        DB::table('document_access_log')->where('action', 'viewed')->update(['action' => 'downloaded']);
        Schema::table('document_access_log', function (Blueprint $table) {
            $table->enum('action', ['uploaded', 'new_version', 'downloaded', 'renamed', 'moved', 'tagged', 'restored'])->change();
        });
    }
};
