<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Webhooks: the agency's own systems are told when leads, deals and listings change (signed with a secret). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('url', 500);
            $table->json('events');
            $table->text('secret');                       // encrypted
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('failures')->default(0);
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhooks');
    }
};
