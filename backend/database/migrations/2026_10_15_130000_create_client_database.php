<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The company's client database (kept by the office, for repeat business): everyone we've transacted with
 * (buyers and sellers from deals), people who enquired (Property24 and other leads) and contacts added by hand.
 * Grouped as buyers / sellers / investors etc. Used for group emails (new stock, flyers), automatic birthday
 * and property-anniversary messages, and one-tap WhatsApp. POPIA: every marketing email carries an opt-out
 * link; opting out deactivates the client for marketing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('type', ['individual', 'company', 'trust'])->default('individual');
            $table->string('id_number', 30)->nullable()->index(); // ID / passport, or company / trust registration number
            $table->string('phone', 30)->nullable();
            $table->string('phone_digits', 20)->nullable()->index(); // 0821234567 — for matching however the number was typed
            $table->string('email')->nullable()->index();
            $table->string('area')->nullable()->index(); // suburb / town they're in or interested in
            $table->date('date_of_birth')->nullable();
            $table->json('groups')->nullable(); // ["buyer","seller","investor","tenant","landlord","prospect"]
            $table->string('interest', 500)->nullable(); // what they're looking for, for targeted mailings
            $table->string('source', 30)->default('manual'); // deal | lead | property24 | import | manual
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('marketing_consent')->default(false);
            $table->timestamp('consent_recorded_at')->nullable();
            $table->string('consent_source', 60)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('opted_out_at')->nullable();
            $table->string('opt_out_reason', 500)->nullable();
            $table->string('optout_token', 40)->unique();
            $table->unsignedSmallInteger('birthday_greeted_year')->nullable();
            $table->timestamp('last_contacted_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Properties a client bought or sold — from deals, or captured by hand for older sales.
        Schema::create('client_properties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('role', ['buyer', 'seller']);
            $table->string('property');
            $table->date('registered_on')->nullable()->index(); // transfer registration — the anniversary
            $table->unsignedSmallInteger('anniversary_greeted_year')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'deal_id', 'role']);
        });

        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('subject');
            $table->text('body');
            $table->json('audience'); // {groups: [...], area: "", search: ""}
            $table->string('attachment_path')->nullable(); // flyer (PDF / image)
            $table->string('attachment_name')->nullable();
            $table->enum('status', ['draft', 'sending', 'sent'])->default('draft');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email');
            $table->enum('status', ['pending', 'sent', 'failed'])->default('pending')->index();
            $table->string('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unique(['campaign_id', 'client_id']);
        });

        Schema::table('settings', function (Blueprint $table) {
            $table->json('client_messages')->nullable(); // birthday / anniversary templates + on/off
            $table->foreignId('top_agents_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('top_agents_stage_id');
            $table->dropColumn('client_messages');
        });
        Schema::dropIfExists('campaign_recipients');
        Schema::dropIfExists('campaigns');
        Schema::dropIfExists('client_properties');
        Schema::dropIfExists('clients');
    }
};
