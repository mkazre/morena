<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Separate, independent sets of books: sales (existing records), rentals agency and the rental trust account.
 * Every accounting table gets a book; codes and periods are unique per book.
 */
return new class extends Migration
{
    private const TABLES = ['accounts', 'accounting_settings', 'contacts', 'journal_entries', 'journal_lines', 'invoices', 'bills',
        'payments', 'bank_transactions', 'bank_reconciliations', 'recurring_documents', 'budgets', 'payroll_runs'];

    public function up(): void
    {
        foreach (self::TABLES as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->string('book', 10)->default('sales')->index();
            });
        }
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropUnique(['system_key']);
            $table->unique(['book', 'code']);
            $table->unique(['book', 'system_key']);
        });
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropUnique(['period']);
            $table->unique(['book', 'period']);
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropUnique(['book', 'period']);
            $table->unique('period');
        });
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique(['book', 'code']);
            $table->dropUnique(['book', 'system_key']);
            $table->unique('code');
            $table->unique('system_key');
        });
        foreach (self::TABLES as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropIndex(['book']);
                $table->dropColumn('book');
            });
        }
    }
};
