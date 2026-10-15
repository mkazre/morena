<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-deal commission rate (5–7.5% of the price, agreed per deal), buyer/seller identity
 * (ID number, or registration number for a company / trust), and the conveyancing parties.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $table->decimal('commission_rate_percent', 5, 2)->nullable()->after('sale_value');
            foreach (['buyer', 'seller'] as $p) {
                $table->enum($p.'_type', ['individual', 'company', 'trust'])->default('individual')->after($p.'_name');
                $table->string($p.'_id_number', 30)->nullable()->index()->after($p.'_type'); // ID / passport, or CIPC / trust (IT) number
                $table->string($p.'_phone', 30)->nullable()->after($p.'_id_number');
                $table->string($p.'_email')->nullable()->after($p.'_phone');
            }
            foreach (['transfer', 'bond'] as $a) {
                $table->string($a.'_attorney_firm')->nullable();
                $table->string($a.'_attorney_contact')->nullable();
                $table->string($a.'_attorney_phone', 30)->nullable();
                $table->string($a.'_attorney_email')->nullable();
            }
            $table->date('registration_date')->nullable()->index(); // deeds office registration — the purchase anniversary
        });

        // Existing deals keep the rate they were calculated with.
        $rate = DB::table('commission_settings')->value('base_rate_percent') ?? 6;
        DB::table('deals')->whereNull('commission_rate_percent')->update(['commission_rate_percent' => $rate]);
        DB::table('deals')->where('status', 'closed')->whereNull('registration_date')->update(['registration_date' => DB::raw('DATE(closed_at)')]);
    }

    public function down(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $cols = ['commission_rate_percent', 'registration_date'];
            foreach (['buyer', 'seller'] as $p) {
                array_push($cols, $p.'_type', $p.'_id_number', $p.'_phone', $p.'_email');
            }
            foreach (['transfer', 'bond'] as $a) {
                array_push($cols, $a.'_attorney_firm', $a.'_attorney_contact', $a.'_attorney_phone', $a.'_attorney_email');
            }
            $table->dropIndex(['buyer_id_number']);
            $table->dropIndex(['seller_id_number']);
            $table->dropIndex(['registration_date']);
            $table->dropColumn($cols);
        });
    }
};
