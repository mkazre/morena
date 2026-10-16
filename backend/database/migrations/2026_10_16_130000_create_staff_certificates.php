<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Training certificates per person: CPD (with PPRA CPD points, counting towards the yearly target) or non-CPD. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->string('title');
            $table->string('provider')->nullable();
            $table->enum('type', ['cpd', 'non_cpd'])->default('cpd');
            $table->decimal('points', 6, 2)->default(0); // CPD points (0 for non-CPD)
            $table->date('completed_on');
            $table->date('expires_on')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['staff_id', 'completed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_certificates');
    }
};
