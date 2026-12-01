<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mackenzie Bonds: how portal applications reach a consultant (manual or round robin), personal application links a
 * consultant sends a client, and service levels (targets and when work is overdue).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $t) {
            $t->string('assignment_mode', 10)->default('auto'); // auto (round robin) | manual (unassigned until an admin picks)
            $t->unsignedBigInteger('assignment_last_staff_id')->nullable();
            $t->json('sla')->nullable();
        });
        Schema::table('pipeline_stages', function (Blueprint $t) {
            $t->unsignedSmallInteger('sla_days')->nullable(); // longest an application should stay at this stage
        });
        Schema::create('application_invites', function (Blueprint $t) {
            $t->id();
            $t->string('token', 64)->unique();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->foreignId('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('client_name', 160)->nullable();
            $t->string('client_email', 160)->nullable();
            $t->string('client_phone', 30)->nullable();
            $t->text('note')->nullable();
            $t->unsignedInteger('opened')->default(0);
            $t->timestamp('emailed_at')->nullable();
            $t->timestamp('used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::table('applications', function (Blueprint $t) {
            $t->foreignId('invite_id')->nullable()->constrained('application_invites')->nullOnDelete();
            $t->timestamp('assigned_at')->nullable();
            $t->timestamp('first_response_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $t) {
            $t->dropConstrainedForeignId('invite_id');
            $t->dropColumn(['assigned_at', 'first_response_at']);
        });
        Schema::dropIfExists('application_invites');
        Schema::table('pipeline_stages', fn (Blueprint $t) => $t->dropColumn('sla_days'));
        Schema::table('settings', fn (Blueprint $t) => $t->dropColumn(['assignment_mode', 'assignment_last_staff_id', 'sla']));
    }
};
