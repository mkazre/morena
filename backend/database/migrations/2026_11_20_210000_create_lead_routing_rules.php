<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lead routing: who gets a new, unassigned lead (by source and area; round robin or one person). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_routing_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->unsignedSmallInteger('priority')->default(10);   // lower runs first
            $table->json('sources')->nullable();                       // null = any source
            $table->json('areas')->nullable();                         // suburbs / words in the enquiry; null = anywhere
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->json('agent_ids');                                 // staff ids, in turn order
            $table->unsignedInteger('turn')->default(0);               // round robin position
            $table->boolean('active')->default(true);
            $table->unsignedInteger('assigned_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_routing_rules');
    }
};
