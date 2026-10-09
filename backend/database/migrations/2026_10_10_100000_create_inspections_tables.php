<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property Condition Report & Defect Inspection (Addendum Annexure A): incoming and outgoing inspections,
 * their rooms/items (JSON, from config/inspections.php), photos/videos and signatures.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inspections', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            $table->enum('type', ['incoming', 'outgoing']);
            $table->enum('status', ['draft', 'completed'])->default('draft');
            $table->foreignId('agent_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('listing_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('incoming_id')->nullable()->constrained('inspections')->nullOnDelete(); // outgoing → its incoming
            $table->date('inspection_date')->nullable();
            $table->string('inspection_time', 5)->nullable();
            $table->string('tenant_name')->nullable();
            $table->string('tenant2_name')->nullable();
            $table->string('telephone', 30)->nullable();
            $table->string('cellphone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('property_address')->nullable();
            $table->string('landlord_agent_name')->nullable();
            $table->date('lease_start')->nullable();
            $table->date('lease_end')->nullable();
            $table->json('rooms')->nullable();          // [{key, type, name, items: [{key, label, condition, rating, notes, cost}]}]
            $table->json('meters')->nullable();         // {electricity, water, gas}
            $table->unsignedSmallInteger('keys_count')->nullable();
            $table->unsignedSmallInteger('remotes_count')->nullable();
            $table->text('keys_notes')->nullable();
            $table->text('comments')->nullable();
            $table->boolean('ack_house_rules')->default(false);
            $table->boolean('ack_pet_vaccinations')->default(false);
            $table->boolean('has_pets')->default(false);
            $table->json('signatures')->nullable();     // {agent: {path, name, at, ip}, tenant1: …, tenant2: …}
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'type']);
        });

        Schema::create('inspection_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inspection_id')->constrained()->cascadeOnDelete();
            $table->string('room_key', 40)->nullable();   // null = general (e.g. keys, meters)
            $table->string('item_key', 60)->nullable();
            $table->string('kind', 10);                   // photo | video
            $table->string('path');
            $table->string('mime_type', 80);
            $table->unsignedBigInteger('size_bytes');
            $table->string('caption')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['inspection_id', 'room_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inspection_media');
        Schema::dropIfExists('inspections');
    }
};
