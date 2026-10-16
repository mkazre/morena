<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Templates are grouped: Sales, Rentals, HR and Policies (each its own menu item; policies show under Policies & procedures). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_templates', fn (Blueprint $t) => $t->enum('group', ['sales', 'rentals', 'hr', 'policies'])->default('sales')->index()->after('name'));
        // Best guess for existing templates from what they're "used for" / called — editable afterwards.
        foreach (DB::table('document_templates')->get(['id', 'name', 'used_for']) as $t) {
            $text = mb_strtolower($t->name.' '.$t->used_for);
            $group = match (true) {
                (bool) preg_match('/polic|procedure|code of conduct|popia|paia|manual/', $text) => 'policies',
                (bool) preg_match('/\bhr\b|staff|employ|leave|contract of employment|onboard|disciplin|payroll/', $text) => 'hr',
                (bool) preg_match('/rent|lease|tenant|landlord|letting|inspection|deposit/', $text) => 'rentals',
                default => 'sales',
            };
            DB::table('document_templates')->where('id', $t->id)->update(['group' => $group]);
        }
    }

    public function down(): void
    {
        Schema::table('document_templates', function (Blueprint $t) {
            $t->dropIndex(['group']);
            $t->dropColumn('group');
        });
    }
};
