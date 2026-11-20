<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform console and public site: our own staff, sign-in sessions on the central domain, the workspace directory
 * (which agencies an email address belongs to — hashed), sales enquiries, and one-time support sign-ins.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $s = Schema::connection('central');
        $s->create('platform_users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role', 20)->default('support'); // owner, support, finance
            $t->text('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->rememberToken();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });
        $s->create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
        $s->create('workspace_users', function (Blueprint $t) {
            $t->id();
            $t->char('email_hash', 64)->index();
            $t->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->unique(['email_hash', 'tenant_id']);
        });
        $s->create('platform_leads', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20);            // contact, demo, newsletter
            $t->string('name')->nullable();
            $t->string('email');
            $t->string('phone', 40)->nullable();
            $t->string('company')->nullable();
            $t->text('message')->nullable();
            $t->json('data')->nullable();
            $t->string('status', 20)->default('new');
            $t->timestamps();
        });
        $s->create('impersonations', function (Blueprint $t) {
            $t->id();
            $t->char('token_hash', 64)->unique();
            $t->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('platform_user_id')->constrained('platform_users')->cascadeOnDelete();
            $t->string('reason')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['impersonations', 'platform_leads', 'workspace_users', 'sessions', 'platform_users'] as $t) {
            Schema::connection('central')->dropIfExists($t);
        }
    }
};
