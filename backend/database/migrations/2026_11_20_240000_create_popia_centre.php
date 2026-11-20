<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** POPIA centre: Information Officer, data-subject requests (30-day clock) and the breach register. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('information_officer_name')->nullable();
            $table->string('information_officer_email')->nullable();
            $table->string('information_officer_phone', 30)->nullable();
            $table->date('information_officer_registered_on')->nullable(); // registered with the Information Regulator
        });
        Schema::create('popia_requests', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);                 // access, correction, deletion, objection, withdraw_consent
            $table->string('requester_name');
            $table->string('email')->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('details')->nullable();
            $table->date('received_on');
            $table->date('due_on');                     // 30 days to answer
            $table->string('status', 20)->default('open'); // open, in_progress, done, declined
            $table->text('outcome')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('popia_breaches', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('severity', 10)->default('medium'); // low, medium, high
            $table->unsignedInteger('people_affected')->nullable();
            $table->timestamp('discovered_at');
            $table->timestamp('contained_at')->nullable();
            $table->timestamp('regulator_notified_at')->nullable();
            $table->timestamp('subjects_notified_at')->nullable();
            $table->text('actions')->nullable();
            $table->string('status', 20)->default('open');     // open, closed
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('popia_breaches');
        Schema::dropIfExists('popia_requests');
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn(['information_officer_name', 'information_officer_email', 'information_officer_phone', 'information_officer_registered_on']);
        });
    }
};
