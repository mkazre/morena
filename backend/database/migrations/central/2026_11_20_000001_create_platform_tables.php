<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Central (platform) database: the agencies and their life events, plus the job queue shared by all agencies
 * (each job carries its agency's id). Run with: php artisan crm:deploy  (or migrate --database=central --path=database/migrations/central)
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('tenants', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('slug', 40)->unique();            // {slug}.morenacrm.co.za
            $t->string('name');
            $t->string('status', 20)->default('provisioning'); // provisioning, trialing, active, past_due, suspended, locked, cancelled, failed
            $t->string('database', 64)->unique();
            $t->string('email')->nullable();              // billing / owner contact
            $t->string('ppra_number', 40)->nullable();
            $t->string('province', 40)->nullable();
            $t->json('data')->nullable();
            $t->timestamp('trial_ends_at')->nullable();
            $t->timestamp('provisioned_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::connection('central')->create('tenant_events', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('type', 60);
            $t->string('message')->nullable();
            $t->json('data')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['tenant_id', 'created_at']);
        });

        // Shared queue (DB_QUEUE_CONNECTION=central): workers start with no agency selected.
        Schema::connection('central')->create('jobs', function (Blueprint $t) {
            $t->id();
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        Schema::connection('central')->create('failed_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
        Schema::connection('central')->create('cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration')->index();
        });
        Schema::connection('central')->create('cache_locks', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration')->index();
        });
    }

    public function down(): void
    {
        foreach (['cache_locks', 'cache', 'failed_jobs', 'jobs', 'tenant_events', 'tenants'] as $t) {
            Schema::connection('central')->dropIfExists($t);
        }
    }
};
