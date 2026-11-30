<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mackenzie Bonds: bond origination on top of the CRM.
 *  - services (pre-approval, bond application, credit check, …) with their intake form fields and required documents,
 *    each able to depend on an earlier answer or on the kind of client, all editable in admin;
 *  - client types (individual, estate agent, company, trust, …) chosen when a client registers;
 *  - applications made in the client portal, their documents, files and messages;
 *  - banks and each application's submissions to them (offers, approved amounts, declines);
 *  - bond fields on deals, and client-facing names for pipeline stages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $t) {
            $t->json('modules_off')->nullable();          // nav modules switched off (listings, rentals, inspections, insights)
            $t->string('compliance_line')->nullable();    // e.g. "MORCSA-accredited · NCA & POPIA aligned"
            $t->text('portal_welcome')->nullable();       // first words on the client portal
            $t->string('office_hours')->nullable();
        });

        Schema::table('pipeline_stages', function (Blueprint $t) {
            $t->string('client_label')->nullable();       // what the client sees in their tracker
            $t->string('client_description', 500)->nullable();
            $t->boolean('client_visible')->default(true);
            $t->boolean('notify_client')->default(true);   // email the client when an application reaches it
        });

        Schema::create('client_types', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();
            $t->string('name', 80);
            $t->string('description', 255)->nullable();
            $t->string('icon', 40)->nullable();
            $t->boolean('is_business')->default(false);   // asks for a registered name and number
            $t->boolean('is_partner')->default(false);    // applies for others (estate agents, attorneys, developers)
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('slug', 120)->unique();
            $t->string('summary', 255)->nullable();
            $t->text('description')->nullable();
            $t->string('icon', 40)->nullable();
            $t->string('turnaround', 80)->nullable();      // e.g. "Within 48 hours"
            $t->json('client_types')->nullable();          // null = every client type
            $t->boolean('needs_credit_consent')->default(false);
            $t->boolean('goes_to_banks')->default(true);
            $t->boolean('active')->default(true);
            $t->boolean('public')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('service_fields', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->string('section', 80)->nullable();
            $t->string('key', 60);
            $t->string('label', 160);
            $t->string('type', 20)->default('text');      // text, textarea, number, money, date, email, phone, id_number, select, radio, checkbox, yesno, consultant
            $t->json('options')->nullable();
            $t->boolean('required')->default(false);
            $t->string('placeholder', 160)->nullable();
            $t->string('help', 255)->nullable();
            $t->string('width', 10)->default('full');      // full | half
            $t->json('show_if')->nullable();               // [{field, op: is|not|in|gt|lt|filled, value}]
            $t->json('client_types')->nullable();
            $t->string('maps_to', 40)->nullable();         // copied onto the deal (loan_amount, purchase_price, property_address, erf_number, id_number, …)
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
            $t->unique(['service_id', 'key']);
        });

        Schema::create('service_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->string('name', 160);
            $t->string('description', 500)->nullable();
            $t->string('category', 40)->nullable();       // Identity & FICA, Income, Property, Business, Other
            $t->boolean('required')->default(true);
            $t->boolean('multiple')->default(false);
            $t->unsignedSmallInteger('max_age_days')->nullable(); // e.g. 90: "not older than 3 months"
            $t->json('show_if')->nullable();
            $t->json('client_types')->nullable();
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('client_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('client_type', 40);
            $t->string('phone', 30)->nullable();
            $t->string('id_number', 30)->nullable();
            $t->string('organisation', 160)->nullable();   // company, trust, agency or firm name
            $t->string('registration_number', 60)->nullable();
            $t->string('ppra_number', 40)->nullable();      // estate agents
            $t->boolean('email_updates')->default(true);
            $t->boolean('marketing_consent')->default(false);
            $t->timestamp('popia_consent_at')->nullable();
            $t->timestamps();
        });

        Schema::create('banks', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('color', 7)->nullable();
            $t->string('contact_name', 120)->nullable();
            $t->string('contact_email', 160)->nullable();
            $t->string('contact_phone', 30)->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::table('deals', function (Blueprint $t) {
            $t->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('client_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('referrer_user_id')->nullable()->constrained('users')->nullOnDelete(); // estate agent / partner who sent the client
            $t->decimal('loan_amount', 14, 2)->nullable();
            $t->decimal('purchase_price', 14, 2)->nullable();
            $t->decimal('deposit_amount', 14, 2)->nullable();
            $t->decimal('approved_amount', 14, 2)->nullable();
            $t->foreignId('accepted_bank_id')->nullable()->constrained('banks')->nullOnDelete();
            $t->string('property_address')->nullable();
            $t->string('erf_number', 60)->nullable();
            $t->string('applicant_id_number', 30)->nullable();
            $t->string('attorney_name', 160)->nullable();
            $t->string('attorney_contact', 160)->nullable();
        });

        Schema::create('applications', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 20)->nullable()->unique();
            $t->foreignId('service_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('client_type', 40)->nullable();
            $t->string('draft_token', 64)->nullable()->index(); // sha256 of the browser's secret while not signed in (one browser may start several)
            $t->string('status', 20)->default('draft');    // draft, submitted, in_progress, approved, declined, registered, withdrawn
            $t->json('answers')->nullable();
            $t->string('applicant_name', 160)->nullable();
            $t->string('applicant_email', 160)->nullable();
            $t->string('applicant_phone', 30)->nullable();
            $t->json('consents')->nullable();
            $t->foreignId('consultant_id')->nullable()->constrained('staff')->nullOnDelete();
            $t->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'status']);
        });

        Schema::create('application_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_document_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name', 160);
            $t->string('description', 500)->nullable();
            $t->boolean('required')->default(true);
            $t->string('status', 20)->default('outstanding'); // outstanding, uploaded, accepted, rejected, waived
            $t->string('review_note', 500)->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete(); // asked for later by staff
            $t->date('due_on')->nullable();
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('application_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_document_id')->constrained()->cascadeOnDelete();
            $t->string('path');
            $t->string('original_name');
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('application_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->boolean('from_client')->default(false);
            $t->text('body');
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('bank_submissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bank_id')->constrained()->restrictOnDelete();
            $t->string('reference', 60)->nullable();
            $t->string('status', 20)->default('submitted'); // submitted, more_info, approved, declined, accepted, withdrawn
            $t->decimal('amount_requested', 14, 2)->nullable();
            $t->decimal('approved_amount', 14, 2)->nullable();
            $t->decimal('interest_rate', 6, 3)->nullable();  // % a year
            $t->decimal('prime_offset', 6, 3)->nullable();   // e.g. -0.5 = prime less 0.5
            $t->unsignedSmallInteger('term_months')->nullable();
            $t->decimal('monthly_instalment', 12, 2)->nullable();
            $t->text('conditions')->nullable();
            $t->string('decline_reason', 255)->nullable();
            $t->boolean('client_visible')->default(true);
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        \Database\Seeders\MackenzieSeeder::install();
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_submissions');
        Schema::dropIfExists('application_messages');
        Schema::dropIfExists('application_files');
        Schema::dropIfExists('application_documents');
        Schema::dropIfExists('applications');
        Schema::table('deals', function (Blueprint $t) {
            foreach (['service_id', 'client_user_id', 'referrer_user_id', 'accepted_bank_id'] as $fk) {
                $t->dropConstrainedForeignId($fk);
            }
            $t->dropColumn(['loan_amount', 'purchase_price', 'deposit_amount', 'approved_amount', 'property_address', 'erf_number', 'applicant_id_number', 'attorney_name', 'attorney_contact']);
        });
        Schema::dropIfExists('banks');
        Schema::dropIfExists('client_profiles');
        Schema::dropIfExists('service_documents');
        Schema::dropIfExists('service_fields');
        Schema::dropIfExists('services');
        Schema::dropIfExists('client_types');
        Schema::table('pipeline_stages', fn (Blueprint $t) => $t->dropColumn(['client_label', 'client_description', 'client_visible', 'notify_client']));
        Schema::table('settings', fn (Blueprint $t) => $t->dropColumn(['modules_off', 'compliance_line', 'portal_welcome', 'office_hours']));
    }
};
