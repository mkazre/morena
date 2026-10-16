<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting is never permanent: every delete (one record, a clean-up, a finance reset) is an archive batch holding an
 * exact copy of every row removed — the record and everything that depended on it — so it can be restored as it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archive_batches', function (Blueprint $table) {
            $table->id();
            $table->string('label');                 // "Deal: 12 Oak Ave" / "Data clean-up" / "Finance reset"
            $table->string('kind', 30)->default('record'); // record | cleanup | finance_reset
            $table->string('type', 40)->nullable();  // deal, invoice, … (for single records)
            $table->text('reason');
            $table->json('summary')->nullable();     // [{table, label, count}]
            $table->unsignedInteger('item_count')->default(0);
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('deleted_by_name')->nullable(); // kept even if that user is later removed
            $table->string('ip', 45)->nullable();
            $table->timestamp('deleted_at')->index();
            $table->timestamp('restored_at')->nullable();
            $table->foreignId('restored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('restored_by_name')->nullable();
        });

        Schema::create('archive_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('archive_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');     // restore in this order (parents first)
            $table->string('table', 64);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->enum('kind', ['row', 'link'])->default('row'); // link = a column another row had pointing here (set to null on delete)
            $table->json('data');                    // the raw row, or {column, value} for links
            $table->index(['archive_batch_id', 'position']);
        });

        Schema::create('deletion_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 120);
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deletion_codes');
        Schema::dropIfExists('archive_items');
        Schema::dropIfExists('archive_batches');
    }
};
