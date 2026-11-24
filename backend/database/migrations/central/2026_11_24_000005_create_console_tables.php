<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The platform console: settings kept in the database, notes and account managers on agencies, a price of their own for
 * big agencies, announcements shown inside workspaces, email broadcasts, a working sales pipeline, and an audit trail.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $s = Schema::connection('central');
        $s->create('platform_settings', function (Blueprint $t) {
            $t->string('key', 60)->primary();
            $t->json('value')->nullable();
            $t->timestamps();
        });
        $s->table('platform_users', function (Blueprint $t) {
            $t->boolean('is_active')->default(true);
            $t->string('last_login_ip', 45)->nullable();
        });
        $s->table('tenants', function (Blueprint $t) {
            $t->unsignedInteger('custom_price_cents')->nullable();   // per billing period, incl. VAT; null = the package's price
            $t->foreignId('account_manager_id')->nullable();
            $t->json('tags')->nullable();
        });
        $s->create('tenant_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('platform_user_id')->nullable();
            $t->text('body');
            $t->boolean('pinned')->default(false);
            $t->timestamps();
        });
        $s->table('platform_leads', function (Blueprint $t) {
            $t->foreignId('assigned_to')->nullable();
            $t->date('follow_up_on')->nullable();
            $t->unsignedInteger('value_cents')->nullable();          // expected per month
            $t->string('source', 60)->nullable();
            $t->string('lost_reason')->nullable();
            $t->foreignUlid('tenant_id')->nullable();                // the agency it became
        });
        $s->create('platform_lead_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lead_id')->constrained('platform_leads')->cascadeOnDelete();
            $t->foreignId('platform_user_id')->nullable();
            $t->string('kind', 20)->default('note');                 // note, call, email, meeting, system
            $t->text('body');
            $t->timestamps();
        });
        $s->create('platform_announcements', function (Blueprint $t) {
            $t->id();
            $t->string('title', 120);
            $t->text('body')->nullable();
            $t->string('tone', 12)->default('info');                 // info, success, warning
            $t->string('link_url')->nullable();
            $t->string('link_text', 60)->nullable();
            $t->json('audience')->nullable();                        // {"plans":[…],"statuses":[…]}; empty = everyone
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });
        $s->create('platform_broadcasts', function (Blueprint $t) {
            $t->id();
            $t->string('subject', 150);
            $t->text('body');
            $t->string('link_url')->nullable();
            $t->string('link_text', 60)->nullable();
            $t->json('audience')->nullable();
            $t->unsignedInteger('recipients')->default(0);
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });
        $s->create('platform_audit', function (Blueprint $t) {
            $t->id();
            $t->foreignId('platform_user_id')->nullable();
            $t->string('event', 60);
            $t->string('label');
            $t->foreignUlid('tenant_id')->nullable();
            $t->json('data')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('central');
        foreach (['platform_audit', 'platform_broadcasts', 'platform_announcements', 'platform_lead_notes', 'tenant_notes', 'platform_settings'] as $t) {
            $s->dropIfExists($t);
        }
        $s->table('platform_leads', fn (Blueprint $t) => $t->dropColumn(['assigned_to', 'follow_up_on', 'value_cents', 'source', 'lost_reason', 'tenant_id']));
        $s->table('tenants', fn (Blueprint $t) => $t->dropColumn(['custom_price_cents', 'account_manager_id', 'tags']));
        $s->table('platform_users', fn (Blueprint $t) => $t->dropColumn(['is_active', 'last_login_ip']));
    }
};
