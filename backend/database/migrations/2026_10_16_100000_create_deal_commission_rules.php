<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom commission on one deal that kicks in from a chosen pipeline stage (e.g. the seller renegotiated to a
 * fixed R150 000 at Offer Accepted). The rule for the furthest stage the deal has reached wins; before any rule's
 * stage the deal's normal rate applies. Optional agent split overrides the agent's tier for this deal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deal_commission_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pipeline_stage_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['percent', 'amount']);
            $table->decimal('value', 14, 2); // % of the selling price, or rand amount excl. VAT
            $table->decimal('agent_split_percent', 5, 2)->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['deal_id', 'pipeline_stage_id']);
        });
        Schema::table('commissions', function (Blueprint $table) {
            $table->foreignId('deal_commission_rule_id')->nullable()->after('commission_tier_id')->constrained()->nullOnDelete();
            $table->decimal('agent_split_percent', 5, 2)->nullable()->after('deal_commission_rule_id'); // the split actually used
        });
    }

    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deal_commission_rule_id');
            $table->dropColumn('agent_split_percent');
        });
        Schema::dropIfExists('deal_commission_rules');
    }
};
