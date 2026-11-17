<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Digital business cards: one public card per staff member at /card/{slug} (photo, contact buttons, save-to-phone
 * vCard, QR code, live listings, testimonials, and an enquiry form that lands in the Leads engine). Visits and taps
 * are counted per card per day for the agent's stats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->unique()->constrained('staff')->cascadeOnDelete();
            $table->string('slug', 80)->unique();
            $table->boolean('published')->default(true);
            $table->string('job_title', 120)->nullable();
            $table->string('headline', 160)->nullable();
            $table->text('bio')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('cover_path')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('office_phone', 30)->nullable();
            $table->string('website')->nullable();
            $table->json('socials')->nullable();
            $table->string('ppra_number', 40)->nullable();
            $table->json('languages')->nullable();
            $table->json('areas')->nullable();
            $table->json('specialities')->nullable();
            $table->json('testimonials')->nullable();
            $table->string('video_url')->nullable();
            $table->string('theme', 20)->default('classic');
            $table->string('accent', 7)->nullable();
            $table->boolean('show_listings')->default(true);
            $table->string('whatsapp_greeting', 200)->nullable();
            $table->timestamps();
        });

        Schema::create('agent_card_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_card_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('event', 20); // view, save, call, whatsapp, email, share, website, social, listing, lead
            $table->unsignedInteger('count')->default(0);
            $table->unique(['agent_card_id', 'day', 'event']);
        });

        Schema::table('settings', function (Blueprint $table) {
            $table->string('company_website')->nullable();
            $table->string('company_phone', 30)->nullable();
            $table->string('company_email')->nullable();
            $table->string('company_address')->nullable();
        });

        // Leads that come in through a business card get their own source.
        Schema::table('leads', function (Blueprint $table) {
            $table->enum('source', ['referral', 'website', 'whatsapp', 'walk_in', 'portal', 'business_card'])->change();
            $table->text('enquiry')->nullable(); // the customer's full message (interest_description is a short summary)
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('enquiry');
        });
        \Illuminate\Support\Facades\DB::table('leads')->where('source', 'business_card')->update(['source' => 'website']);
        Schema::table('leads', function (Blueprint $table) {
            $table->enum('source', ['referral', 'website', 'whatsapp', 'walk_in', 'portal'])->change();
        });
        Schema::table('settings', fn (Blueprint $t) => $t->dropColumn(['company_website', 'company_phone', 'company_email', 'company_address']));
        Schema::dropIfExists('agent_card_stats');
        Schema::dropIfExists('agent_cards');
    }
};
