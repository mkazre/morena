<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commission is paid whenever a deal pays out (an advance, or on registration) — not at month end.
 * Each payment to each agent is a commission payslip with tax deducted: either by the SARS tax table
 * (cumulative over the tax year) or at a fixed % (e.g. a SARS tax directive), chosen per agent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->date('date_of_birth')->nullable();
            $table->date('end_date')->nullable(); // last working day once inactive
            $table->string('id_number', 20)->nullable();
            $table->string('tax_number', 20)->nullable();
            $table->string('bank_name', 60)->nullable();
            $table->text('bank_account_number')->nullable(); // encrypted
            $table->string('bank_branch_code', 10)->nullable();
            $table->enum('commission_tax_method', ['table', 'fixed'])->default('table');
            $table->decimal('commission_tax_percent', 5, 2)->nullable();
        });

        Schema::create('commission_payslips', function (Blueprint $table) {
            $table->id();
            $table->string('number', 20)->nullable()->unique(); // CP-00001
            $table->foreignId('commission_id')->constrained()->restrictOnDelete();
            $table->foreignId('deal_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->enum('role', ['agent', 'co_agent', 'referral']);
            $table->enum('kind', ['advance', 'balance', 'full'])->default('full');
            $table->date('paid_on')->index();
            $table->string('tax_year', 20)->nullable();
            $table->decimal('gross', 12, 2);
            $table->enum('tax_method', ['table', 'fixed']);
            $table->decimal('tax_percent', 5, 2)->nullable(); // fixed method
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('other_deductions', 12, 2)->default(0);
            $table->string('other_deductions_note')->nullable();
            $table->decimal('net', 12, 2);
            $table->json('workings')->nullable(); // how the tax was worked out — printed on the payslip
            $table->string('notes')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['staff_id', 'paid_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_payslips');
        Schema::table('staff', fn (Blueprint $t) => $t->dropColumn(['date_of_birth', 'end_date', 'id_number', 'tax_number', 'bank_name',
            'bank_account_number', 'bank_branch_code', 'commission_tax_method', 'commission_tax_percent']));
    }
};
