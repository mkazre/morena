<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The letting fee is recovered from rent as it comes in (excl. VAT), over one or more landlord payouts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rentals', function (Blueprint $table) {
            $table->decimal('letting_fee_taken', 12, 2)->default(0)->after('letting_fee_charged');
        });
    }

    public function down(): void
    {
        Schema::table('rentals', function (Blueprint $table) {
            $table->dropColumn('letting_fee_taken');
        });
    }
};
