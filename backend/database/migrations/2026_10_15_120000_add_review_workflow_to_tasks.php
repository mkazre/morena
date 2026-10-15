<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tasks given to someone else: the person does the work and replies ("submitted"), the person who
 * gave the task reviews it and closes it — or sends it back. Every step is kept on the task's thread.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->enum('status', ['open', 'submitted', 'closed'])->default('open')->index()->after('priority');
            $table->timestamp('submitted_at')->nullable()->after('status');
            $table->foreignId('closed_by')->nullable()->after('completed_at')->constrained('users')->nullOnDelete();
        });
        DB::table('tasks')->whereNotNull('completed_at')->update(['status' => 'closed']);

        Schema::create('task_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('kind', ['comment', 'submitted', 'sent_back', 'closed', 'reopened']);
            $table->text('body')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_updates');
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'submitted_at']);
        });
    }
};
