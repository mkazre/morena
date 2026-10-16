<?php

use App\Models\RentalStage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rentals pipeline — its own stages, rentals (enquiry → lease → move-out), stage dates and notes — never mixed with
 * sales deals. Rent, deposits and landlord payouts run through the trust account books (rental_charges links them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_stages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedSmallInteger('position');
            $table->string('color_hex', 7)->default('#2f6f4f');
            // What reaching the stage does: nothing, the lease goes live (rent billing starts), or the rental ends.
            $table->enum('effect', ['none', 'active', 'ended'])->default('none');
            $table->timestamps();
        });

        Schema::create('rental_stage_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_stage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_template_id')->constrained()->cascadeOnDelete();
            $table->unique(['rental_stage_id', 'document_template_id'], 'rental_stage_docs_unique');
        });

        Schema::create('rentals', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->nullable()->unique();
            $table->foreignId('listing_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignId('rental_stage_id')->constrained()->restrictOnDelete();
            $table->enum('status', ['open', 'active', 'ended', 'lost'])->default('open');
            $table->string('lost_reason')->nullable();
            $table->string('property_address');
            $table->string('unit', 60)->nullable();
            $table->enum('property_type', ['residential', 'commercial'])->default('residential');

            $table->string('landlord_name')->nullable();
            $table->string('landlord_phone', 40)->nullable();
            $table->string('landlord_email')->nullable();
            $table->string('landlord_id_number', 30)->nullable();
            $table->string('landlord_bank_details')->nullable();
            $table->string('tenant_name')->nullable();
            $table->string('tenant_phone', 40)->nullable();
            $table->string('tenant_email')->nullable();
            $table->string('tenant_id_number', 30)->nullable();

            $table->enum('mandate_type', ['managed', 'letting_only'])->default('managed');
            $table->decimal('monthly_rent', 12, 2)->default(0);
            $table->decimal('deposit', 12, 2)->default(0);
            $table->unsignedTinyInteger('rent_due_day')->default(1);
            $table->date('lease_start')->nullable();
            $table->date('lease_end')->nullable();
            $table->decimal('escalation_percent', 5, 2)->nullable();
            // Letting (placement) fee: % of the total lease value, a number of months' rent, or a fixed amount — excl. VAT.
            $table->enum('letting_fee_type', ['percent', 'months', 'amount'])->default('percent');
            $table->decimal('letting_fee_value', 12, 2)->default(0);
            $table->decimal('management_fee_percent', 5, 2)->default(0); // of rent collected, excl. VAT
            $table->boolean('fees_vatable')->default(true);
            $table->boolean('letting_fee_charged')->default(false);

            // Parties in the books: tenant + landlord in the trust account, landlord as a customer of the agency.
            $table->foreignId('tenant_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('landlord_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('agency_contact_id')->nullable()->constrained('contacts')->nullOnDelete();

            $table->text('notes')->nullable();
            $table->timestamp('stage_entered_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('rental_stage_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rental_stage_id')->constrained()->cascadeOnDelete();
            $table->timestamp('entered_at');
            $table->timestamp('exited_at')->nullable();
        });

        Schema::create('rental_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('type', ['note', 'system'])->default('note');
            $table->text('body');
            $table->timestamp('created_at');
        });

        // Every amount the trust account charges or pays for a rental (rent per period, deposit, fees, payouts, refunds).
        Schema::create('rental_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['rent', 'deposit', 'management_fee', 'letting_fee', 'landlord_payout', 'deposit_refund', 'deposit_interest']);
            $table->string('period', 7)->nullable(); // YYYY-MM for rent
            $table->decimal('amount', 12, 2);
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('fee_taken')->default(false); // rent: management fee already deducted
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['rental_id', 'kind', 'period']);
        });

        // A document line can name its own party (e.g. a tenant's rent invoice crediting the landlord's trust balance).
        foreach (['invoice_lines', 'bill_lines'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            });
        }

        RentalStage::seedDefaults();
    }

    public function down(): void
    {
        foreach (['invoice_lines', 'bill_lines'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropConstrainedForeignId('contact_id');
            });
        }
        foreach (['rental_charges', 'rental_activity', 'rental_stage_history', 'rentals', 'rental_stage_documents', 'rental_stages'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
