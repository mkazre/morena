<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Platform billing: the card token on each agency, tax invoices, and every PayFast payment. */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $t) {
            $t->text('payfast_token')->nullable();                 // encrypted
            $t->string('card_hint', 60)->nullable();
            $t->timestamp('current_period_end')->nullable();
            $t->timestamp('next_billing_at')->nullable();
            $t->timestamp('past_due_since')->nullable();
            $t->timestamp('cancel_at_period_end')->nullable();
            $t->unsignedInteger('credit_cents')->default(0);
            $t->string('vat_number', 30)->nullable();
            $t->string('billing_address')->nullable();
        });

        Schema::connection('central')->create('platform_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique();
            $t->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $t->string('description');
            $t->json('lines');
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->unsignedInteger('total_cents');                    // incl. VAT
            $t->unsignedInteger('vat_cents');
            $t->string('status', 12)->default('open');             // open, paid, void
            $t->timestamp('due_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });

        Schema::connection('central')->create('platform_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('invoice_id')->nullable()->constrained('platform_invoices')->nullOnDelete();
            $t->string('reference', 40)->unique();                 // our m_payment_id
            $t->string('method', 12);                              // checkout | card
            $t->string('pf_payment_id', 40)->nullable();
            $t->unsignedInteger('amount_cents');
            $t->string('status', 12)->default('pending');          // pending, complete, failed, cancelled
            $t->string('message')->nullable();
            $t->json('raw')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('platform_payments');
        Schema::connection('central')->dropIfExists('platform_invoices');
        Schema::connection('central')->table('tenants', function (Blueprint $t) {
            $t->dropColumn(['payfast_token', 'card_hint', 'current_period_end', 'next_billing_at', 'past_due_since', 'cancel_at_period_end', 'credit_cents', 'vat_number', 'billing_address']);
        });
    }
};
